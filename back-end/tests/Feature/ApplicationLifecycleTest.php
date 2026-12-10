<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\AssessmentRound;
use App\Models\DocumentType;
use App\Models\FeePayment;
use App\Models\IntakeRequest;
use App\Models\RateSource;
use App\Models\User;
use App\Services\ArrearsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * One application, start to finish, over HTTP — once from the quick step-1
 * request and once from the full six-step form. Every move is made by the
 * role that owns it, and at each stage the same application number must be
 * visible to every role that has to work on or oversee it.
 */
class ApplicationLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('local');
        $this->seed();
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function district(): int
    {
        return (int) $this->user('do.lhr@etpb.gov.pk')->district_id;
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
            'property_district_id' => $this->district(),
        ], $extra);
    }

    private function fillPropertyAndPossession(User $actor): void
    {
        $this->actingAs($actor)->post(route('apply.property.store'), [
            'property_address'  => 'Shop 3, Anarkali Bazaar, Lahore',
            'district_id'       => $this->district(),
            'latitude'          => '31.5656',
            'longitude'         => '74.3142',
            'total_area_sqft'   => '900',
            'covered_area_sqft' => '600',
        ])->assertSessionHasNoErrors()->assertRedirect(route('apply.possession'));

        $this->actingAs($actor)->post(route('apply.possession.store'), [
            'date_of_possession' => '1990-05-01',
            'possession_nature'  => 'SELF',
            'declaration'        => '1',
        ])->assertSessionHasNoErrors();
    }

    /** Steps 5 and 6 and the submit, by whoever is completing the file. */
    private function depositAndSubmit(Application $app, User $actor): void
    {
        $this->actingAs($actor)->post(route('apply.occupants.store', $app), [
            'has_other_occupants' => 'no',
            'has_court_case'      => 'no',
        ])->assertRedirect(route('apply.fee', $app));

        $this->actingAs($actor)->get(route('apply.fee', $app))->assertOk();
        $this->actingAs($actor)->post(route('fee.store', $app), [
            'instrument_type'   => 'PAY_ORDER',
            'instrument_no'     => 'PO-' . $app->id . '-778',
            'instrument_date'   => now()->toDateString(),
            'amount'            => '5000',
            'bank_name'         => 'National Bank of Pakistan',
            'branch_name'       => 'Mall Road, Lahore',
            'depositor_name'    => 'Rashid Mehmood',
            'depositor_cnic'    => '3520212345671',
            'depositor_contact' => '03001234567',
            'submission_date'   => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->actingAs($actor)->post(route('apply.biometric.store', $app), [
            'thumb' => UploadedFile::fake()->image('thumb.jpg'),
        ])->assertSessionHasNoErrors();

        $this->actingAs($actor)->post(route('apply.submit', $app))->assertRedirect(route('apply.done', $app));
        $this->assertSame('SUBMITTED', $app->fresh()->status);
    }

    /** The same file, by its one number, for everyone who must see it. */
    private function assertVisibleEverywhere(Application $app, string $stage): void
    {
        $no = $app->application_no;

        foreach ([
            'do.lhr@etpb.gov.pk', 'da.lhr@etpb.gov.pk', 'accounts.lhr@etpb.gov.pk', 'admin.lhr@etpb.gov.pk',
            'chairman@etpb.gov.pk', 'secretary@etpb.gov.pk', 'audit@etpb.gov.pk',
        ] as $email) {
            $this->actingAs($this->user($email))->get(route('applications.index', ['q' => $no]))
                ->assertOk()->assertSee($no);
            $this->actingAs($this->user($email))->get(route('applications.show', $app))->assertOk();
            $this->actingAs($this->user($email))->get(route('dashboard'))->assertOk();
        }

        $this->actingAs($this->user('demo.applicant@example.com'))->get(route('apply.mine'))
            ->assertOk()->assertSee($no);
        $this->actingAs($this->user('demo.applicant@example.com'))->get(route('applications.show', $app))
            ->assertOk();

        $this->assertSame($stage, $app->fresh()->status);
    }

    private function move(User $actor, Application $app, string $to): void
    {
        $this->actingAs($actor)->post(route('applications.transition', $app), [
            'to' => $to, 'remarks' => 'Checked and moved on.',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame($to, $app->fresh()->status);
    }

    /** From SUBMITTED to REGULARIZED, each step by the role that owns it. */
    private function processToRegularized(Application $app): void
    {
        $accounts = $this->user('accounts.lhr@etpb.gov.pk');
        $do       = $this->user('do.lhr@etpb.gov.pk');
        $admin    = $this->user('admin.lhr@etpb.gov.pk');
        $no       = $app->application_no;

        $this->assertVisibleEverywhere($app, 'SUBMITTED');

        // Accounts confirms the Rs. 5,000 instrument.
        $this->actingAs($accounts)->get(route('queue.scrutiny'))->assertOk()->assertSee($no);
        $this->move($accounts, $app, 'FEE_VERIFICATION');
        $payment = FeePayment::where('application_id', $app->id)->firstOrFail();
        $this->actingAs($accounts)->post(route('fee.confirm', $payment), [
            'decision' => 'VERIFIED', 'bank_confirmation_ref' => 'NBP-CONF-1',
            'verification_remarks' => 'Confirmed with the issuing branch by phone.',
        ])->assertSessionHasNoErrors();
        $this->assertSame('PAID', $app->fresh()->payment_status);

        // District Officer: scrutiny and site inspection.
        $this->actingAs($do)->get(route('queue.scrutiny'))->assertOk()->assertSee($no);
        $this->move($do, $app, 'SCRUTINY');
        $this->move($do, $app, 'SITE_INSPECTION');
        $this->assertVisibleEverywhere($app, 'SITE_INSPECTION');

        // Rent assessment: round, a recorded rate, the proposal.
        $this->actingAs($do)->post(route('assessment.rounds.store', $app), [
            'base_date' => '2006-07-01', 'effective_from' => '2006-07-01',
            'enhancement_rate' => '8', 'enhancement_method' => 'COMPOUND', 'round_type' => 'INITIAL',
        ])->assertSessionHasNoErrors();
        $round = AssessmentRound::where('application_id', $app->id)->firstOrFail();

        $this->actingAs($do)->post(route('assessment.rates.store', $round), [
            'rate_source_id' => RateSource::where('is_active', true)->value('id'),
            'rate_value' => '2500', 'rate_unit' => 'PER_MONTH_TOTAL',
            'notification_no' => 'DC-LHR/2006/14', 'report_no' => 'VR-2006-31',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->actingAs($do)->post(route('assessment.propose', $round), ['proposed_monthly_rent' => '2500'])
            ->assertSessionMissing('error');
        $this->assertSame('ASSESSMENT_PROPOSED', $app->fresh()->status);
        $this->actingAs($do)->get(route('queue.assessment'))->assertOk()->assertSee($no);

        // Public notice opens the 15-day objection window.
        $this->actingAs($do)->post(route('due-process.notices.store', $app), [
            'notice_type' => 'PUBLIC', 'issued_on' => now()->toDateString(),
            'service_mode' => 'NEWSPAPER', 'newspaper_name' => 'Daily Jang',
            'published_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertVisibleEverywhere($app, 'OBJECTION_WINDOW');

        // The window must actually close before the rent can be fixed.
        $this->actingAs($do)->post(route('assessment.determine', $round), [
            'determined_monthly_rent' => '2500',
            'reasons' => 'Market rent of comparable shops in Anarkali and the DC notified rate were considered.',
        ]);
        $this->assertSame('OBJECTION_WINDOW', $app->fresh()->status);

        $this->travel(16)->days();

        $this->actingAs($do)->post(route('assessment.determine', $round), [
            'determined_monthly_rent' => '2500',
            'reasons' => 'Market rent of comparable shops in Anarkali and the DC notified rate were considered.',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertVisibleEverywhere($app, 'ARREARS_COMPUTED');

        // Accounts posts the arrears receipt.
        $balance = app(ArrearsService::class)->summary($app->id)['balance'];
        $this->assertGreaterThan(0, (float) $balance);
        $this->actingAs($accounts)->get(route('queue.arrears'))->assertOk();
        $this->actingAs($accounts)->post(route('arrears.receipts.store', $app), [
            'amount' => $balance, 'receipt_date' => now()->toDateString(),
            'payment_mode' => 'PAY_ORDER', 'instrument_no' => 'PO-ARR-1', 'bank_name' => 'NBP',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertTrue(app(ArrearsService::class)->clearanceStatus($app->id)['satisfied']);

        // District Officer sends it for approval; the Administrator approves.
        $this->move($do, $app, 'PENDING_ADMIN_APPROVAL');
        $this->actingAs($admin)->get(route('queue.approvals'))->assertOk()->assertSee($no);
        $this->actingAs($admin)->get(route('approvals.show', $app))->assertOk();
        $this->actingAs($admin)->post(route('approvals.store', $app), [
            'action' => 'APPROVE',
            'reasons' => 'Possession before the cut-off is proved, rent is fixed after notice and arrears are cleared.',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertVisibleEverywhere($app, 'APPROVED');

        // Completion: the agreement cannot be executed before the nomination form…
        $agreement = [
            'executed_on' => now()->toDateString(), 'monthly_rent' => '2500',
            'effective_from' => now()->toDateString(),
        ];
        $this->actingAs($do)->post(route('completion.agreement.store', $app), $agreement)->assertSessionHas('error');
        $this->assertSame(0, DB::table('tenancy_agreements')->where('application_id', $app->id)->count());

        // …and goes through once it is on record.
        $this->actingAs($do)->post(route('completion.nominee.store', $app), [
            'nominee_name' => 'Ayesha Rashid', 'relationship' => 'Daughter',
            'form_received_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->actingAs($do)->post(route('completion.agreement.store', $app), $agreement)->assertSessionMissing('error');
        $this->assertSame('AGREEMENT_EXECUTION', $app->fresh()->status);

        $this->actingAs($do)->post(route('completion.order.store', $app), [
            'order_date' => now()->toDateString(),
            'order_text' => 'The possession of Shop 3, Anarkali Bazaar, Lahore is regularized in favour of the applicant at Rs. 2,500 per month.',
        ])->assertSessionMissing('error');
        $this->assertVisibleEverywhere($app, 'REGULARIZED');

        // The record reads end to end, and the reports open on it.
        $trail = DB::table('application_status_history')->where('application_id', $app->id)->pluck('to_status')->all();
        foreach (['DRAFT', 'SUBMITTED', 'FEE_VERIFICATION', 'SCRUTINY', 'SITE_INSPECTION', 'ASSESSMENT_PROPOSED',
            'NOTICE_ISSUED', 'OBJECTION_WINDOW', 'RENT_FIXED', 'ARREARS_COMPUTED', 'PENDING_ADMIN_APPROVAL',
            'APPROVED', 'AGREEMENT_EXECUTION', 'REGULARIZED'] as $state) {
            $this->assertContains($state, $trail, "Missing {$state} in the case history.");
        }
        $this->actingAs($this->user('chairman@etpb.gov.pk'))->get(route('reports.deep', $app))->assertOk();
        $this->actingAs($do)->get(route('completion.index', $app))->assertOk();
    }

    public function test_quick_request_from_step_one_runs_to_regularization(): void
    {
        $applicant = $this->user('demo.applicant@example.com');

        // The applicant sends only step 1.
        $this->actingAs($applicant)->post(route('apply.applicant.store'), $this->particulars(['after' => 'submit']))
            ->assertRedirect();
        $intake = IntakeRequest::where('user_id', $applicant->id)->latest('id')->firstOrFail();

        // The request is the same record on every screen that lists it.
        foreach (['da.lhr@etpb.gov.pk', 'do.lhr@etpb.gov.pk'] as $email) {
            $this->actingAs($this->user($email))->get(route('queue.requests'))->assertOk()->assertSee($intake->reference_no);
            $this->actingAs($this->user($email))->get(route('dashboard'))->assertOk()->assertSee('Rashid Mehmood');
        }
        $this->actingAs($this->user('chairman@etpb.gov.pk'))->get(route('dashboard'))->assertOk()
            ->assertSee('step-1 request(s) awaiting a call');
        $this->actingAs($applicant)->get(route('dashboard'))->assertOk()->assertSee($intake->reference_no);

        // The Dealing Assistant calls, then fills in the rest with the applicant.
        $da = $this->user('da.lhr@etpb.gov.pk');
        $this->actingAs($da)->get(route('apply.requests.resume', $intake))->assertRedirect(route('apply.property'));
        $this->fillPropertyAndPossession($da);

        $intake->refresh();
        $this->assertSame(IntakeRequest::CONVERTED, $intake->status);
        $app = Application::findOrFail($intake->application_id);
        $this->assertSame('DRAFT', $app->status);
        $this->assertSame($applicant->id, (int) $app->applicant->user_id);

        $this->actingAs($applicant)->get(route('apply.requested', $intake))->assertOk()->assertSee($app->application_no);
        $this->actingAs($da)->get(route('applications.show', $app))->assertOk()->assertSee($intake->reference_no);

        $this->depositAndSubmit($app, $da);
        $this->processToRegularized($app);
    }

    public function test_full_six_step_form_runs_to_regularization(): void
    {
        $applicant = $this->user('demo.applicant@example.com');

        $this->actingAs($applicant)->get(route('apply.start'))->assertOk();
        $this->actingAs($applicant)->get(route('apply.applicant'))->assertOk();
        $this->actingAs($applicant)->post(route('apply.applicant.store'), $this->particulars(['after' => 'continue']))
            ->assertRedirect(route('apply.property'));
        $this->assertSame(0, IntakeRequest::count());

        $this->actingAs($applicant)->get(route('apply.property'))->assertOk();
        $this->fillPropertyAndPossession($applicant);
        $app = Application::latest('id')->firstOrFail();
        $this->assertSame($applicant->id, (int) $app->applicant->user_id);

        // Step 4: evidence.
        $this->actingAs($applicant)->get(route('apply.evidence', $app))->assertOk();
        $this->actingAs($applicant)->post(route('documents.store', $app), [
            'document_type_id'  => DocumentType::where('code', 'BILL_ELECTRICITY')->value('id'),
            'file'              => UploadedFile::fake()->image('bill.jpg'),
            'is_certified_copy' => '1',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(1, $app->documents()->count());

        $this->actingAs($applicant)->get(route('apply.occupants', $app))->assertOk();
        $this->depositAndSubmit($app, $applicant);
        $this->processToRegularized($app);
    }
}
