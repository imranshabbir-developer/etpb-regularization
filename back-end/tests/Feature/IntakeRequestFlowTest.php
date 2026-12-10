<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\IntakeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step-1-only requests, role-checked workflow moves and the Chairman's
 * correction of the record — exercised over HTTP against the demo seed.
 */
class IntakeRequestFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function particulars(array $extra = []): array
    {
        return array_merge([
            'full_name'            => 'Rashid Mehmood',
            'parentage_type'       => 'FATHER',
            'parentage_name'       => 'Mehmood Ahmed',
            'cnic'                 => '3520212345671',
            'contact'              => '03001234567',
            'email'                => 'rashid@example.com',
            'postal_address'       => 'House 12, Street 4, Lahore',
            'property_district_id' => $this->lahore(),
        ], $extra);
    }

    /** Seeded ids move between tests, so take the district from its officer. */
    private function lahore(): int
    {
        return (int) $this->user('do.lhr@etpb.gov.pk')->district_id;
    }

    private function sendParticulars(User $applicant): IntakeRequest
    {
        $this->actingAs($applicant)
            ->post(route('apply.applicant.store'), $this->particulars(['after' => 'submit']))
            ->assertRedirect();

        return IntakeRequest::where('user_id', $applicant->id)->latest('id')->firstOrFail();
    }

    public function test_applicant_can_send_only_particulars_and_an_officer_completes_the_application(): void
    {
        $applicant = $this->user('demo.applicant@example.com');
        $intake = $this->sendParticulars($applicant);

        $this->assertSame(IntakeRequest::NEW, $intake->status);
        $this->assertSame($this->lahore(), (int) $intake->district_id);
        $this->assertStringContainsString('/REQ/', $intake->reference_no);

        $this->actingAs($applicant)->get(route('apply.requested', $intake))
            ->assertOk()->assertSee($intake->reference_no);
        $this->actingAs($applicant)->get(route('apply.mine'))
            ->assertOk()->assertSee($intake->reference_no);
        $this->actingAs($applicant)->get(route('dashboard'))->assertOk()->assertSee($intake->reference_no);

        // Both district officers see it in their queue and on their dashboard.
        foreach (['da.lhr@etpb.gov.pk', 'do.lhr@etpb.gov.pk'] as $email) {
            $this->actingAs($this->user($email))->get(route('queue.requests'))
                ->assertOk()->assertSee('Rashid Mehmood');
            $this->actingAs($this->user($email))->get(route('dashboard'))
                ->assertOk()->assertSee('Rashid Mehmood');
        }

        // The District Officer takes the call and fills in the rest.
        $do = $this->user('do.lhr@etpb.gov.pk');
        $this->actingAs($do)->get(route('apply.requests.resume', $intake))
            ->assertRedirect(route('apply.property'));
        $this->assertSame(IntakeRequest::CONTACTED, $intake->fresh()->status);

        $this->actingAs($do)->get(route('apply.property'))->assertOk()->assertSee($intake->reference_no);
        $this->actingAs($do)->post(route('apply.property.store'), [
            'property_address' => 'Shop 3, Anarkali Bazaar, Lahore',
            'district_id'      => $this->lahore(),
            'latitude'         => '31.5656',
            'longitude'        => '74.3142',
            'total_area_sqft'  => '900',
            'covered_area_sqft'=> '600',
        ])->assertRedirect(route('apply.possession'));

        $response = $this->actingAs($do)->post(route('apply.possession.store'), [
            'date_of_possession' => '1990-05-01',
            'possession_nature'  => 'SELF',
            'court_name'         => 'Civil Court Lahore',
            'judgment_gist'      => 'Possession declared lawful.',
            'declaration'        => '1',
        ]);
        $response->assertSessionHasNoErrors();

        $intake->refresh();
        $this->assertSame(IntakeRequest::CONVERTED, $intake->status);
        $application = Application::with(['applicant', 'possession', 'property.currentArea'])->findOrFail($intake->application_id);
        $response->assertRedirect(route('apply.evidence', $application));

        // The file is the applicant's own, built on the particulars they sent.
        $this->assertSame($intake->applicant_id, $application->applicant_id);
        $this->assertSame($applicant->id, (int) $application->applicant->user_id);
        $this->assertSame('Civil Court Lahore', $application->possession->court_name);
        $this->assertEquals(300, (float) $application->property->currentArea->open_area_sqft);

        $this->actingAs($applicant)->get(route('apply.mine'))
            ->assertOk()->assertSee($application->application_no);
        $this->actingAs($applicant)->get(route('applications.show', $application))->assertOk();

        // Recording the deposit and submitting stay with the applicant / DA.
        $this->actingAs($do)->get(route('apply.fee', $application))->assertOk()
            ->assertSee('Only the applicant or the Dealing Assistant can submit the application.');
        $this->actingAs($do)->post(route('apply.submit', $application))->assertForbidden();

        $this->actingAs($this->user('da.lhr@etpb.gov.pk'))->get(route('apply.fee', $application))->assertOk();

        // A completed request cannot be used again.
        $this->actingAs($do)->get(route('apply.requests.resume', $intake))
            ->assertRedirect(route('applications.show', $application));
    }

    public function test_applicant_may_continue_their_own_request(): void
    {
        $applicant = $this->user('demo.applicant@example.com');
        $intake = $this->sendParticulars($applicant);

        $this->actingAs($applicant)->get(route('apply.requests.resume', $intake))
            ->assertRedirect(route('apply.property'));

        // Their own continuation does not mark the call as made.
        $this->assertSame(IntakeRequest::NEW, $intake->fresh()->status);
    }

    public function test_sending_particulars_requires_the_property_district(): void
    {
        $this->actingAs($this->user('demo.applicant@example.com'))
            ->post(route('apply.applicant.store'), $this->particulars(['after' => 'submit', 'property_district_id' => null]))
            ->assertSessionHasErrors('property_district_id');

        $this->assertSame(0, IntakeRequest::count());
    }

    public function test_officer_can_record_the_call_and_close_a_request(): void
    {
        $intake = $this->sendParticulars($this->user('demo.applicant@example.com'));
        $da = $this->user('da.lhr@etpb.gov.pk');

        $this->actingAs($da)->post(route('intake.contacted', $intake), ['officer_remarks' => 'Will visit on Monday.'])
            ->assertRedirect();
        $this->assertSame(IntakeRequest::CONTACTED, $intake->fresh()->status);

        $this->actingAs($da)->post(route('intake.close', $intake), ['closed_reason' => 'x'])
            ->assertSessionHasErrors('closed_reason');
        $this->actingAs($da)->post(route('intake.close', $intake), ['closed_reason' => 'Applicant withdrew on the call.'])
            ->assertRedirect();
        $this->assertSame(IntakeRequest::CLOSED, $intake->fresh()->status);

        $this->actingAs($da)->get(route('queue.requests', ['tab' => 'done']))->assertOk()->assertSee($intake->reference_no);
    }

    public function test_other_applicants_and_roles_cannot_handle_a_request(): void
    {
        $intake = $this->sendParticulars($this->user('demo.applicant@example.com'));

        $this->actingAs($this->user('sohan.lal@example.com'))->get(route('apply.requested', $intake))->assertForbidden();
        $this->actingAs($this->user('sohan.lal@example.com'))->get(route('queue.requests'))->assertForbidden();
        $this->actingAs($this->user('accounts.lhr@etpb.gov.pk'))->post(route('intake.close', $intake), [
            'closed_reason' => 'Not my job at all.',
        ])->assertForbidden();
    }

    public function test_workflow_moves_are_checked_against_the_role(): void
    {
        $app = Application::where('status', 'SCRUTINY')->firstOrFail();

        $this->actingAs($this->user('secretary@etpb.gov.pk'))
            ->post(route('applications.transition', $app), ['to' => 'SITE_INSPECTION'])
            ->assertForbidden();
        $this->actingAs($this->user('accounts.lhr@etpb.gov.pk'))
            ->post(route('applications.transition', $app), ['to' => 'REJECTED_INELIGIBLE', 'remarks' => 'Not eligible.'])
            ->assertForbidden();
        $this->assertSame('SCRUTINY', $app->fresh()->status);

        $this->actingAs($this->user('do.lhr@etpb.gov.pk'))
            ->post(route('applications.transition', $app), ['to' => 'SITE_INSPECTION', 'remarks' => 'Inspect the site.'])
            ->assertRedirect();
        $this->assertSame('SITE_INSPECTION', $app->fresh()->status);
    }

    public function test_only_the_district_officer_side_can_propose_a_remission(): void
    {
        $app = Application::where('status', 'ARREARS_COMPUTED')->firstOrFail();

        $this->actingAs($this->user('accounts.lhr@etpb.gov.pk'))
            ->post(route('arrears.remissions.store', $app), [
                'ground' => 'INCAPABLE', 'remission_type' => 'REMIT_ARREARS',
                'grounds_detail' => 'The occupant is a widow without any income at all.',
            ])->assertForbidden();

        $this->actingAs($this->user('do.lhr@etpb.gov.pk'))->get(route('arrears.index', $app))
            ->assertOk()->assertSee('Propose remission');
        $this->actingAs($this->user('accounts.lhr@etpb.gov.pk'))->get(route('arrears.index', $app))
            ->assertOk()->assertDontSee('Propose remission');
    }

    public function test_chairman_corrects_the_record_with_an_audit_trail(): void
    {
        $app = Application::with(['applicant', 'property', 'possession'])->where('status', 'SCRUTINY')->firstOrFail();

        $this->actingAs($this->user('do.lhr@etpb.gov.pk'))->get(route('corrections.edit', $app))->assertForbidden();

        $chairman = $this->user('chairman@etpb.gov.pk');
        $this->actingAs($chairman)->get(route('applications.show', $app))->assertOk()->assertSee('Correct record');
        $this->actingAs($chairman)->get(route('corrections.edit', $app))->assertOk();

        $pick = fn ($model, array $fields) => collect($fields)->mapWithKeys(fn ($f) => [$f => $model?->{$f}])->all();
        $payload = [
            'applicant' => $pick($app->applicant, ['full_name', 'parentage_type', 'parentage_name', 'cnic', 'contact', 'email', 'postal_address']),
            'property'  => $pick($app->property, ['property_no', 'sub_unit_no', 'property_type', 'usage_type', 'address', 'city',
                'khewat_no', 'khatooni_no', 'khasra_no', 'survey_no', 'number_of_floors']),
        ];
        if ($app->possession) {
            $payload['possession'] = $pick($app->possession, ['possession_description', 'court_name', 'judicial_reference', 'judgment_gist']);
        }

        $this->actingAs($chairman)->put(route('corrections.update', $app), $payload + ['correction_reason' => 'short'])
            ->assertSessionHasErrors('correction_reason');

        $payload['applicant']['contact'] = '03219876543';
        $this->actingAs($chairman)->put(route('corrections.update', $app), $payload + [
            'correction_reason' => 'Mobile number mistyped at intake; confirmed on call.',
        ])->assertRedirect(route('corrections.edit', $app));

        $this->assertSame('03219876543', $app->applicant->fresh()->contact);
        $log = DB::table('audit_logs')->where('event', 'corrected')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame(['contact' => '03219876543'], json_decode($log->new_values, true));

        $this->actingAs($chairman)->get(route('corrections.edit', $app))->assertOk()->assertSee('03219876543');
    }

    public function test_every_role_dashboard_and_case_screens_render(): void
    {
        foreach (User::pluck('email') as $email) {
            $this->actingAs($this->user($email))->get(route('dashboard'))->assertOk();
        }

        $do = $this->user('do.lhr@etpb.gov.pk');
        foreach (Application::pluck('id') as $id) {
            $this->actingAs($do)->get(route('applications.show', $id))->assertOk();
        }

        $app = Application::where('status', 'ASSESSMENT_PROPOSED')->firstOrFail();
        $this->actingAs($do)->get(route('assessment.show', $app))->assertOk()->assertSee('Attach sheet');
        $this->actingAs($this->user('secretary@etpb.gov.pk'))->get(route('applications.show', $app))->assertOk()
            ->assertSee('No action at this stage is assigned to your role.');
    }

    public function test_urdu_screens_render_for_the_new_flow(): void
    {
        $applicant = $this->user('demo.applicant@example.com');
        $intake = $this->sendParticulars($applicant);

        $this->withSession(['locale' => 'ur']);
        app()->setLocale('ur');

        $this->actingAs($applicant)->get(route('apply.requested', $intake))->assertOk()
            ->assertSee('آپ کی تفصیلات بھیج دی گئی ہیں');
        $this->actingAs($this->user('do.lhr@etpb.gov.pk'))->get(route('queue.requests'))->assertOk()
            ->assertSee('کال کی منتظر درخواستیں');
    }
}
