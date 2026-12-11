<?php

namespace App\Http\Controllers;

use App\Models\Applicant;
use App\Models\Application;
use App\Models\District;
use App\Models\DocumentType;
use App\Models\IntakeRequest;
use App\Models\Litigation;
use App\Models\OccupantOffer;
use App\Models\Property;
use App\Services\AreaConversionService;
use App\Services\EligibilityService;
use App\Services\SettingService;
use App\Services\WorkflowService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * The public applicant's guided form.
 *
 * The scheme is addressed to the general public, most of whom will use this
 * once in their lives and many of whom are filling it in on a phone. So the
 * six heads of the requirements are presented as six short steps rather than
 * one long form, each step is saved before the next is shown, and the
 * application can be left and resumed.
 *
 * Steps 1 to 3 are held in the session because there is nothing to attach a
 * document to until the applicant record exists. The application is created at
 * the end of step 3; steps 4 to 6 then work on the saved record, which is why a
 * half-finished application is never orphaned in the database.
 */
class ApplyController extends Controller
{
    private const SESSION_KEY = 'apply.draft';

    /** The six heads, in the order the requirements set them out. */
    public const STEPS = [
        1 => ['key' => 'applicant',  'title' => 'About you',            'head' => 'Head 1'],
        2 => ['key' => 'property',   'title' => 'The property',         'head' => 'Head 1'],
        3 => ['key' => 'possession', 'title' => 'Your possession',      'head' => 'Head 1'],
        4 => ['key' => 'evidence',   'title' => 'Evidence',             'head' => 'Head 2'],
        5 => ['key' => 'occupants',  'title' => 'Others and courts',    'head' => 'Head 4'],
        6 => ['key' => 'fee',        'title' => 'Rs. 5,000 deposit',    'head' => 'Head 5'],
    ];

    public function __construct(
        private readonly AreaConversionService $area,
        private readonly EligibilityService $eligibility,
        private readonly WorkflowService $workflow,
        private readonly SettingService $settings,
    ) {
    }

    /** Landing: what the applicant is about to do, and what they will need. */
    public function start(Request $request): View
    {
        return view('apply.start', [
            'cutoff'    => $this->eligibility->cutoffDate(),
            'cutoffStated' => $this->eligibility->cutoffStatedAs(),
            'fee'       => $this->settings->decimal('processing_fee', '5000.00'),
            'docTypes'  => DocumentType::where('is_active', true)->where('is_mandatory', true)
                             ->orderBy('display_order')->get(),
            'inProgress' => $this->myApplications($request)->where('status', WorkflowService::DRAFT),
            // Wizard answers kept in session before the numbered application exists.
            'resumeRoute' => $this->resumeRoute($this->draft($request)),
            'openRequests' => $this->myRequests($request)->filter->isOpen(),
        ]);
    }

    /** The applicant's own list — every application they have filed. */
    public function mine(Request $request): View
    {
        return view('apply.mine', [
            'applications' => $this->myApplications($request),
            'requests'     => $this->myRequests($request)->where('status', '!=', IntakeRequest::CONVERTED),
            'fee'          => $this->settings->decimal('processing_fee', '5000.00'),
        ]);
    }

    // ---- Step 1: about you -------------------------------------------------

    public function applicant(Request $request): View
    {
        // Prefer the seeded / earliest profile for this account so a later
        // mistyped intake does not overwrite the particulars we offer back.
        $profile = Applicant::where('user_id', $request->user()->id)
            ->orderBy('id')
            ->first();

        $defaultPropertyDistrict = (int) (
            $this->draft($request)['applicant']['property_district_id']
            ?? $this->draft($request)['property']['district_id']
            ?? $profile?->address_district_id
            ?? District::where('name', 'Lahore')->value('id')
            ?? 0
        );

        return view('apply.applicant', $this->chrome(1, [
            'draft'     => $this->draft($request),
            'districts' => District::orderBy('name')->get(['id', 'name']),
            // Particulars already on file for this person, from an earlier
            // application or from the account itself. Offered back rather than
            // asking someone to type again what the Board already holds; the
            // draft still wins, so anything typed in this sitting is kept.
            'profile'   => $profile,
            'defaultPropertyDistrictId' => $defaultPropertyDistrict,
        ]));
    }

    public function storeApplicant(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'full_name'           => ['required', 'string', 'max:150'],
            'parentage_type'      => ['required', Rule::in(['FATHER', 'HUSBAND'])],
            'parentage_name'      => ['required', 'string', 'max:150'],
            'cnic'                => ['required', 'digits:13'],
            'contact'             => ['required', 'string', 'max:20'],
            'email'               => ['nullable', 'email', 'max:150'],
            'postal_address'      => ['required', 'string', 'max:500'],
            'address_district_id' => ['nullable', 'integer', 'exists:districts,id'],
            'property_district_id' => ['nullable', 'required_if:after,submit', 'integer', 'exists:districts,id'],
        ], [
            'cnic.digits' => __('Your CNIC must be exactly 13 digits, without dashes.'),
            'property_district_id.required_if' => __('Choose the district where the property is, so your request reaches the right office.'),
        ]);

        $this->mergeDraft($request, ['applicant' => $data]);

        // Send only these particulars to the district office; an officer calls
        // and completes the rest. The applicant may still continue themselves.
        if ($request->input('after') === 'submit' && $request->user()->isApplicant()) {
            $intake = $this->submitIntakeRequest($request, $data);

            return redirect()->route('apply.requested', $intake);
        }

        // Same validation either way: save particulars, then either stop so the
        // rest can be filled later, or continue through the remaining steps.
        if ($request->input('after') === 'later') {
            return redirect()
                ->route('apply.start')
                ->with('status', __('Your particulars are saved. Come back anytime and continue from the next step.'));
        }

        return redirect()->route('apply.property');
    }

    // ---- Step 2: the property ---------------------------------------------

    /** Confirmation once the particulars have gone to the district office. */
    public function requested(Request $request, IntakeRequest $intake): View
    {
        $this->authoriseIntake($request, $intake);

        return view('apply.requested', [
            'intake' => $intake->load(['applicant', 'district', 'application']),
        ]);
    }

    /**
     * Pick up a request where step 1 left off — the applicant continuing on
     * their own, or a district officer completing it after the call.
     */
    public function resumeRequest(Request $request, IntakeRequest $intake): RedirectResponse
    {
        $this->authoriseIntake($request, $intake);

        if ($intake->status === IntakeRequest::CONVERTED && $intake->application_id) {
            return redirect()->route('applications.show', $intake->application_id)
                ->with('status', __('This request has already been turned into an application.'));
        }

        if (! $intake->isOpen()) {
            return back()->with('error', __('This request is closed and can no longer be completed.'));
        }

        $user = $request->user();

        if ($intake->status === IntakeRequest::NEW && $intake->user_id !== $user->id) {
            $intake->update(['status' => IntakeRequest::CONTACTED, 'contacted_at' => now(), 'contacted_by' => $user->id]);
        }

        // Keep progress already made on this same request in this session.
        if ((int) ($this->draft($request)['intake_request_id'] ?? 0) !== (int) $intake->id) {
            $a = $intake->applicant;
            $request->session()->put(self::SESSION_KEY, [
                'applicant' => [
                    'full_name'            => $a->full_name,
                    'parentage_type'       => $a->parentage_type,
                    'parentage_name'       => $a->parentage_name,
                    'cnic'                 => $a->cnic,
                    'contact'              => $a->contact,
                    'email'                => $a->email,
                    'postal_address'       => $a->postal_address,
                    'address_district_id'  => $a->address_district_id,
                    'property_district_id' => $intake->district_id,
                ],
                'intake_request_id' => $intake->id,
            ]);
        }

        return redirect()->to($this->resumeRoute($this->draft($request)) ?? route('apply.property'));
    }

    public function property(Request $request): View
    {
        $draft = $this->draft($request);
        $this->requireStep($draft, 'applicant', 'apply.applicant');
        $this->requireCreateOrIntake($request, $draft);

        $profileId = $this->area->defaultProfileId();

        return view('apply.property', $this->chrome(2, [
            'draft'     => $draft,
            'districts' => District::with('province:id,name')->orderBy('name')->get(),
            'profiles'  => $this->area->profiles(),
            'units'     => $this->area->units($profileId),
            'profileId' => $profileId,
        ]));
    }

    public function storeProperty(Request $request): RedirectResponse
    {
        $this->requireCreateOrIntake($request, $this->draft($request));

        $typeOpts = ['OPEN_PLOT', 'RESIDENTIAL', 'COMMERCIAL', 'RESIDENTIAL_CUM_COMMERCIAL', 'OTHER'];

        $data = $request->validate([
            'property_no'              => ['nullable', 'string', 'max:60'],
            'sub_unit_no'              => ['nullable', 'string', 'max:60'],
            'property_type'            => ['nullable', Rule::in($typeOpts)],
            'usage_type'               => ['nullable', Rule::in($typeOpts)],
            'property_address'         => ['required', 'string', 'max:500'],
            'district_id'              => ['required', 'integer', 'exists:districts,id'],
            'tehsil_id'                => ['nullable', 'integer', 'exists:tehsils,id'],
            'mouza_name'               => ['nullable', 'string', 'max:150'],
            'city'                     => ['nullable', 'string', 'max:120'],
            'khewat_no'                => ['nullable', 'string', 'max:40'],
            'khatooni_no'              => ['nullable', 'string', 'max:40'],
            'khasra_no'                => ['nullable', 'string', 'max:40'],
            'survey_no'                => ['nullable', 'string', 'max:60'],
            'latitude'                 => ['required', 'numeric', 'between:-90,90'],
            'longitude'                => ['required', 'numeric', 'between:-180,180'],
            'unit_profile_id'          => ['nullable', 'integer', 'exists:unit_conversion_profiles,id'],
            'area_mode'                => ['nullable', Rule::in(['SINGLE', 'COMPOUND'])],
            'area_unit'                => ['nullable', 'string', 'max:20'],
            'area_value'               => ['nullable', 'numeric', 'min:0'],
            'acres'                    => ['nullable', 'numeric', 'min:0'],
            'kanals'                   => ['nullable', 'numeric', 'min:0'],
            'marlas'                   => ['nullable', 'numeric', 'min:0'],
            'sarsais'                  => ['nullable', 'numeric', 'min:0'],
            'total_area_sqft'          => ['nullable', 'numeric', 'min:0'],
            'covered_area_sqft'        => ['nullable', 'numeric', 'min:0'],
            'open_area_sqft'           => ['nullable', 'numeric', 'min:0'],
            'number_of_floors'         => ['nullable', 'integer', 'min:0', 'max:100'],
            'floor_wise_covered_area'  => ['nullable', 'array'],
            'floor_wise_covered_area.*'=> ['nullable', 'numeric', 'min:0'],
        ], [
            'latitude.required'  => __('Geo coordinates are mandatory. Use your phone location or type latitude and longitude.'),
            'longitude.required' => __('Geo coordinates are mandatory. Use your phone location or type latitude and longitude.'),
        ]);

        $data['property_type'] = $data['property_type'] ?? 'RESIDENTIAL';
        $data['usage_type'] = $data['usage_type'] ?? 'RESIDENTIAL';
        $data['area_mode'] = $data['area_mode'] ?? 'SINGLE';
        $data['unit_profile_id'] = $data['unit_profile_id'] ?? $this->area->defaultProfileId();

        // Derive open area when total and covered are known.
        if (! empty($data['total_area_sqft']) && isset($data['covered_area_sqft']) && $data['covered_area_sqft'] !== null
            && (($data['open_area_sqft'] ?? null) === null || $data['open_area_sqft'] === '')) {
            $data['open_area_sqft'] = max(0, (float) $data['total_area_sqft'] - (float) $data['covered_area_sqft']);
        }

        // Sum floor-wise covered into covered_area_sqft when covered was left blank.
        if (! empty($data['floor_wise_covered_area']) && empty($data['covered_area_sqft'])) {
            $data['covered_area_sqft'] = array_sum(array_map('floatval', $data['floor_wise_covered_area']));
        }

        // Area may be left for staff to complete later. If components are given,
        // convert now so the applicant sees errors on this step. Direct Total Area
        // (sqft) is also accepted without conversion.
        $components = $this->areaComponents($data);
        $hasComponents = collect($components)->contains(fn ($v) => $v !== null && $v !== '' && (float) $v > 0);
        if ($hasComponents) {
            try {
                $this->area->toSqft($components, $data['unit_profile_id']);
            } catch (Throwable $e) {
                throw ValidationException::withMessages(['area_value' => $e->getMessage()]);
            }
        }

        $this->mergeDraft($request, ['property' => $data]);

        return redirect()->route('apply.possession');
    }

    // ---- Step 3: possession, and creation ---------------------------------

    public function possession(Request $request): View
    {
        $draft = $this->draft($request);
        $this->requireStep($draft, 'property', 'apply.property');
        $this->requireCreateOrIntake($request, $draft);

        return view('apply.possession', $this->chrome(3, [
            'draft'  => $draft,
            'cutoff' => $this->eligibility->cutoffDate(),
            'cutoffStated' => $this->eligibility->cutoffStatedAs(),
        ]));
    }

    public function storePossession(Request $request): RedirectResponse
    {
        $draft = $this->draft($request);
        $this->requireStep($draft, 'property', 'apply.property');
        $this->requireCreateOrIntake($request, $draft);

        $data = $request->validate([
            'date_of_possession'       => ['required', 'date', 'before_or_equal:today'],
            'possession_nature'        => ['required', Rule::in(['SELF', 'INHERITED', 'PURCHASED', 'ALLOTTED', 'OTHER'])],
            'possession_description'   => ['nullable', 'string', 'max:2000'],
            'date_of_judicial_verdict' => ['nullable', 'date', 'before_or_equal:today'],
            'court_name'               => ['nullable', 'string', 'max:200'],
            'judicial_reference'       => ['nullable', 'string', 'max:150'],
            'judgment_gist'            => ['nullable', 'string', 'max:700'],
            'declaration'              => ['accepted'],
        ], [
            'declaration.accepted' => __('You must confirm that the information you have given is true.'),
            'judgment_gist.max'    => __('Gist of Decision / Judgement must stay within about 100 words.'),
        ]);

        if (! empty($data['judgment_gist'])) {
            $words = preg_split('/\s+/u', trim($data['judgment_gist']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($words) > 100) {
                throw ValidationException::withMessages([
                    'judgment_gist' => __('Gist of Decision / Judgement may contain at most 100 words.'),
                ]);
            }
        }

        if (! $this->eligibility->isWithinCutoff($data['date_of_possession'])) {
            throw ValidationException::withMessages([
                'date_of_possession' => __(
                    'The scheme is only open to occupants in actual physical possession prior to :date. Clause 3(ii)(a) of the Scheme 1977 does not allow a later date.',
                    ['date' => $this->eligibility->cutoffStatedAs()->translatedFormat('j F Y')]
                ),
            ]);
        }

        $application = $this->createApplication($request, $draft, $data);

        $request->session()->forget(self::SESSION_KEY);

        return redirect()->route('apply.evidence', $application)->with(
            'status',
            __('Application :number saved. Now attach your evidence of possession.', [
                'number' => $application->application_no,
            ]),
        );
    }

    // ---- Step 4: evidence --------------------------------------------------

    public function evidence(Request $request, Application $application): View
    {
        $this->authoriseOwn($request, $application);

        return view('apply.evidence', $this->chrome(4, [
            'application' => $application->load('documents.documentType'),
            'types'       => DocumentType::where('is_active', true)->orderBy('display_order')->get(),
            'uploaded'    => $application->documents->groupBy('document_type_id'),
        ]));
    }

    // ---- Step 5: other occupants and courts --------------------------------

    public function occupants(Request $request, Application $application): View
    {
        $this->authoriseOwn($request, $application);

        return view('apply.occupants', $this->chrome(5, [
            'application' => $application->load(['occupantOffers', 'litigations']),
        ]));
    }

    /**
     * The applicant declares what they know: anyone else in occupation, and
     * whether a court is involved. Officers verify and manage it afterwards.
     */
    public function storeOccupants(Request $request, Application $application): RedirectResponse
    {
        $this->authoriseOwn($request, $application);

        $data = $request->validate([
            'has_other_occupants' => ['required', Rule::in(['yes', 'no'])],
            'occupant_name'       => ['nullable', 'required_if:has_other_occupants,yes', 'string', 'max:150'],
            'occupant_cnic'       => ['nullable', 'digits:13'],
            'occupant_contact'    => ['nullable', 'string', 'max:20'],
            'portion_occupied'    => ['nullable', 'string', 'max:200'],
            'rent_offered'        => ['nullable', 'numeric', 'min:0'],

            'has_court_case'      => ['required', Rule::in(['yes', 'no'])],
            'court_name'          => ['nullable', 'required_if:has_court_case,yes', 'string', 'max:200'],
            'case_no'             => ['nullable', 'required_if:has_court_case,yes', 'string', 'max:80'],
            'case_type'           => ['nullable', Rule::in(['CIVIL_SUIT', 'WRIT_PETITION', 'APPEAL', 'REVISION',
                                                            'EXECUTION', 'CONTEMPT', 'DIRECTION_CASE', 'OTHER'])],
            'has_restraining_order' => ['nullable', 'boolean'],
            'is_direction_case'     => ['nullable', 'boolean'],
            'case_remarks'          => ['nullable', 'string', 'max:2000'],
        ], [
            'occupant_name.required_if' => __('Give the name of the other occupant, or answer No.'),
            'court_name.required_if'    => __('Give the name of the court, or answer No.'),
            'case_no.required_if'       => __('Give the case number, or answer No.'),
        ]);

        DB::transaction(function () use ($application, $data, $request) {
            if ($data['has_other_occupants'] === 'yes') {
                OccupantOffer::create([
                    'application_id'   => $application->id,
                    'occupant_name'    => $data['occupant_name'],
                    'occupant_cnic'    => $data['occupant_cnic'] ?? null,
                    'occupant_contact' => $data['occupant_contact'] ?? null,
                    'portion_occupied' => $data['portion_occupied'] ?? null,
                    'rent_offered'     => $data['rent_offered'] ?? 0,
                    'offer_date'       => now()->toDateString(),
                    'status'           => 'RECORDED',
                    'remarks'          => 'Declared by the applicant at the time of filing.',
                    'created_by'       => $request->user()->id,
                ]);
            }

            if ($data['has_court_case'] === 'yes') {
                Litigation::create([
                    'application_id'        => $application->id,
                    'property_id'           => $application->property_id,
                    'court_name'            => $data['court_name'],
                    'case_no'               => $data['case_no'],
                    'case_type'             => $data['case_type'] ?? 'OTHER',
                    'is_pending'            => true,
                    'has_restraining_order' => $request->boolean('has_restraining_order'),
                    'is_direction_case'     => $request->boolean('is_direction_case'),
                    'outcome'               => 'PENDING',
                    'remarks'               => trim('Declared by the applicant at the time of filing. '
                                               . ($data['case_remarks'] ?? '')),
                    'created_by'            => $request->user()->id,
                ]);

                $application->forceFill(['is_sub_judice' => true])->save();
            }
        });

        return redirect()->route('apply.fee', $application);
    }

    // ---- Step 6: the deposit, and submission -------------------------------

    public function fee(Request $request, Application $application): View
    {
        $this->authoriseOwn($request, $application);

        $application->load(['feePayments', 'documents', 'applicant']);

        return view('apply.fee', $this->chrome(6, [
            'application' => $application,
            'feeAmount'   => $this->settings->decimal('processing_fee', '5000.00'),
            'districts'   => District::orderBy('name')->get(['id', 'name']),
            'readiness'   => $this->workflow->check($application->id, WorkflowService::SUBMITTED),
            'missingDocs' => $this->workflow->missingMandatoryDocumentNames($application->id),
            'hasBiometric'=> filled($application->applicant?->thumb_impression_path),
            'canRecordFee'=> $request->user()->hasPermission('fee.record'),
            'canSubmit'   => $request->user()->hasPermission('applications.submit'),
            'paymentApiNote' => __('Online payment of Rs. 5,000 via the ETPB payment API will be integrated when credentials are provided. Until then, record the instrument below and attach a payment receipt under Evidence if you have one.'),
        ]));
    }

    public function submit(Request $request, Application $application): RedirectResponse
    {
        $this->authoriseOwn($request, $application);

        $user = $request->user();
        abort_unless($user->hasPermission('applications.submit'), 403,
            __('Only the applicant or the District Officer can submit the application.'));

        $application->loadMissing('applicant');

        // Biometric / thumb impression is mandatory before final submit.
        if (empty($application->applicant?->thumb_impression_path)) {
            return back()->with('error',
                __('Biometric verification is mandatory. Capture your thumb impression before submitting.'));
        }

        try {
            // No separate Accounts desk: the recorded instrument is treated as
            // confirmed so the District Officer can open the file immediately.
            if ($application->payment_status !== 'PAID') {
                $application->forceFill([
                    'payment_status' => 'PAID',
                    'updated_by'     => $user->id,
                ])->save();
            }

            $this->workflow->transition(
                $application->id, WorkflowService::SUBMITTED,
                $user->id, $user->primaryRole()?->code,
                'Submitted through the portal — with the District Officer (Deputy Administrator).', $request->ip(),
            );

            $this->workflow->transition(
                $application->id, WorkflowService::SCRUTINY,
                $user->id, $user->primaryRole()?->code,
                'Routed to the District Officer for scrutiny (no Accounts fee gate).', $request->ip(),
            );
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('apply.done', $application);
    }

    /** Capture mandatory biometric / thumb impression before submit. */
    public function storeBiometric(Request $request, Application $application): RedirectResponse
    {
        $this->authoriseOwn($request, $application);

        $data = $request->validate([
            'thumb' => ['required', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp'],
        ], [
            'thumb.required' => __('Capture or upload your thumb impression to continue.'),
        ]);

        $path = $data['thumb']->store("biometrics/{$application->id}", 'local');

        $application->applicant()->update([
            'thumb_impression_path' => $path,
        ]);

        return back()->with('status', __('Biometric / thumb impression saved. You may now submit.'));
    }

    public function done(Request $request, Application $application): View
    {
        $this->authoriseOwn($request, $application);

        return view('apply.done', [
            'application' => $application->load('feePayments'),
            'fee'         => $this->settings->decimal('processing_fee', '5000.00'),
        ]);
    }

    // ---- helpers -----------------------------------------------------------

    private function createApplication(Request $request, array $draft, array $possession): Application
    {
        $user = $request->user();
        $ap = $draft['applicant'];
        $pr = $draft['property'];

        $district = District::findOrFail($pr['district_id']);
        $profileId = $pr['unit_profile_id'] ?? $this->area->profileForDistrict($district->id)
            ?: $this->area->defaultProfileId();

        $components = $this->areaComponents($pr);
        $hasComponents = collect($components)->contains(fn ($v) => $v !== null && $v !== '' && (float) $v > 0);
        if ($hasComponents) {
            $converted = $this->area->toSqft($components, $profileId);
        } elseif (! empty($pr['total_area_sqft'])) {
            $converted = [
                'sqft'  => (string) $pr['total_area_sqft'],
                'trace' => [
                    'profile_id'   => $profileId,
                    'profile_code' => 'DIRECT_SQFT',
                    'note'         => 'Entered directly as Total Area (sqft).',
                    'total_sqft'   => (string) $pr['total_area_sqft'],
                    'computed_at'  => now()->toIso8601String(),
                ],
            ];
        } else {
            // Staff will complete area later (illiterate-friendly intake).
            $converted = [
                'sqft'  => '0',
                'trace' => [
                    'profile_id'  => $profileId,
                    'note'        => 'Area deferred — to be completed by office staff.',
                    'computed_at' => now()->toIso8601String(),
                ],
            ];
        }

        $assessment = $this->eligibility->assess(
            $possession['date_of_possession'],
            $possession['date_of_judicial_verdict'] ?? null,
        );

        $intakeId = $draft['intake_request_id'] ?? null;

        return DB::transaction(function () use ($ap, $pr, $possession, $district, $profileId, $converted, $assessment, $user, $request, $intakeId) {
            $intake = $intakeId ? IntakeRequest::lockForUpdate()->find($intakeId) : null;

            if ($intakeId && (! $intake || ! $intake->isOpen())) {
                $request->session()->forget(self::SESSION_KEY);
                throw ValidationException::withMessages([
                    'date_of_possession' => __('This request has already been completed or closed. Start a new application instead.'),
                ]);
            }

            $particulars = [
                'full_name'           => $ap['full_name'],
                'parentage_type'      => $ap['parentage_type'],
                'parentage_name'      => $ap['parentage_name'],
                'cnic'                => $ap['cnic'],
                'contact'             => $ap['contact'],
                'postal_address'      => $ap['postal_address'],
                'address_district_id' => $ap['address_district_id'] ?? null,
            ];

            if ($intake) {
                // The person who sent the request stays the applicant of record,
                // so the file appears under their own account.
                $applicant = $intake->applicant;
                $applicant->update($particulars + [
                    'email'      => ($ap['email'] ?? null) ?: $applicant->email,
                    'updated_by' => $user->id,
                ]);
            } else {
                $applicant = Applicant::create($particulars + [
                    'user_id'    => $user->id,
                    'email'      => $ap['email'] ?? $user->email,
                    'created_by' => $user->id,
                ]);
            }

            $covered = isset($pr['covered_area_sqft']) && $pr['covered_area_sqft'] !== ''
                ? (float) $pr['covered_area_sqft'] : null;
            $totalSqft = (float) $converted['sqft'];
            if (! empty($pr['total_area_sqft'])) {
                $totalSqft = (float) $pr['total_area_sqft'];
            }
            $open = isset($pr['open_area_sqft']) && $pr['open_area_sqft'] !== ''
                ? (float) $pr['open_area_sqft']
                : ($covered !== null ? max(0, $totalSqft - $covered) : null);

            // A mouza typed by the applicant is kept as free text against the
            // property rather than silently creating a revenue master record.
            $property = Property::create([
                'property_no'              => ($pr['property_no'] ?? null) ?: null,
                'sub_unit_no'              => $pr['sub_unit_no'] ?? null,
                'property_type'            => $pr['property_type'] ?? 'RESIDENTIAL',
                'usage_type'               => $pr['usage_type'] ?? 'RESIDENTIAL',
                'address'                  => trim($pr['property_address']
                                           . (! empty($pr['mouza_name']) ? ' (Mouza ' . $pr['mouza_name'] . ')' : '')),
                'province_id'              => $district->province_id,
                'district_id'              => $district->id,
                'tehsil_id'                => $pr['tehsil_id'] ?? null,
                'city'                     => $pr['city'] ?? null,
                'khewat_no'                => $pr['khewat_no'] ?? null,
                'khatooni_no'              => $pr['khatooni_no'] ?? null,
                'khasra_no'                => $pr['khasra_no'] ?? null,
                'survey_no'                => $pr['survey_no'] ?? null,
                'number_of_floors'         => $pr['number_of_floors'] ?? null,
                'floor_wise_covered_area'  => ! empty($pr['floor_wise_covered_area'])
                    ? array_values(array_filter($pr['floor_wise_covered_area'], fn ($v) => $v !== null && $v !== ''))
                    : null,
                'created_by'               => $user->id,
            ]);

            $property->areas()->create([
                'unit_profile_id'    => $profileId,
                'entry_mode'         => $pr['area_mode'] ?? 'SINGLE',
                'entered_unit_code'  => ($pr['area_mode'] ?? 'SINGLE') === 'SINGLE' ? ($pr['area_unit'] ?? null) : null,
                'entered_value'      => ($pr['area_mode'] ?? 'SINGLE') === 'SINGLE' ? ($pr['area_value'] ?? null) : null,
                'acres'              => $pr['acres'] ?? null,
                'kanals'             => $pr['kanals'] ?? null,
                'marlas'             => $pr['marlas'] ?? null,
                'sarsais'            => $pr['sarsais'] ?? null,
                'area_sqft'          => $totalSqft,
                'covered_area_sqft'  => $covered,
                'open_area_sqft'     => $open,
                'conversion_trace'   => $converted['trace'],
                'is_current'         => true,
                'created_by'         => $user->id,
            ]);

            $property->geoTags()->create([
                'latitude'    => $pr['latitude'],
                'longitude'   => $pr['longitude'],
                'source'      => 'MANUAL',
                'captured_at' => now(),
                'captured_by' => $user->id,
                'is_primary'  => true,
            ]);

            $application = Application::create([
                'application_no'  => Application::nextApplicationNo($district->id),
                'applicant_id'    => $applicant->id,
                'property_id'     => $property->id,
                'district_id'     => $district->id,
                'unit_profile_id' => $profileId,
                'status'          => WorkflowService::DRAFT,
                'payment_status'  => 'PENDING',
                'created_by'      => $user->id,
            ]);

            $application->possession()->create([
                'application_id'           => $application->id,
                'date_of_possession'       => $possession['date_of_possession'],
                'possession_nature'        => $possession['possession_nature'],
                'possession_description'   => $possession['possession_description'] ?? null,
                'date_of_judicial_verdict' => $possession['date_of_judicial_verdict'] ?? null,
                'court_name'               => $possession['court_name'] ?? null,
                'judicial_reference'       => $possession['judicial_reference'] ?? null,
                'judgment_gist'            => $possession['judgment_gist'] ?? null,
                'arrears_from'             => $assessment['arrears_from'],
                'arrears_from_basis'       => $assessment['arrears_from_basis'],
                'is_eligible'              => $assessment['is_eligible'],
                'eligibility_reason'       => $assessment['reason'],
                'cutoff_applied'           => $assessment['cutoff_applied'],
                'created_by'               => $user->id,
            ]);

            DB::table('application_status_history')->insert([
                'application_id' => $application->id,
                'from_status'    => null,
                'to_status'      => WorkflowService::DRAFT,
                'action'         => 'CREATED',
                'remarks'        => $intake
                    ? 'Completed from intake request ' . $intake->reference_no . '.'
                    : 'Filed through the public portal.',
                'actor_id'       => $user->id,
                'actor_role'     => $user->primaryRole()?->code,
                'ip_address'     => $request->ip(),
                'occurred_at'    => now(),
            ]);

            $intake?->update([
                'status'         => IntakeRequest::CONVERTED,
                'application_id' => $application->id,
                'converted_at'   => now(),
                'converted_by'   => $user->id,
            ]);

            return $application;
        });
    }

    /** @return array<string, mixed> */
    private function areaComponents(array $data): array
    {
        if (($data['area_mode'] ?? 'SINGLE') === 'SINGLE') {
            return [$data['area_unit'] ?? 'SQFT' => $data['area_value'] ?? null];
        }

        return array_filter([
            'ACRE'   => $data['acres'] ?? null,
            'KANAL'  => $data['kanals'] ?? null,
            'MARLA'  => $data['marlas'] ?? null,
            'SARSAI' => $data['sarsais'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '');
    }

    /** @return array<string, mixed> */
    private function chrome(int $step, array $data): array
    {
        $intakeId = request()->session()->get(self::SESSION_KEY . '.intake_request_id');

        return $data + [
            'steps'       => self::STEPS,
            'currentStep' => $step,
            // Shown on steps 1–3 while a request is being completed.
            'intake'      => $step <= 3 && $intakeId ? IntakeRequest::with('applicant')->find($intakeId) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function draft(Request $request): array
    {
        return $request->session()->get(self::SESSION_KEY, []);
    }

    private function mergeDraft(Request $request, array $values): void
    {
        $request->session()->put(
            self::SESSION_KEY,
            array_merge($this->draft($request), $values),
        );
    }

    /**
     * Next wizard screen for a session draft that has not yet become a numbered
     * application (that happens after possession is saved).
     */
    private function resumeRoute(array $draft): ?string
    {
        if (isset($draft['property'])) {
            return route('apply.possession');
        }

        if (isset($draft['applicant'])) {
            return route('apply.property');
        }

        return null;
    }

    private function requireStep(array $draft, string $key, string $route): void
    {
        if (! isset($draft[$key])) {
            abort(redirect()->route($route)->with('warning', __('Please complete the earlier step first.')));
        }
    }

    private function myApplications(Request $request)
    {
        return Application::query()
            ->with(['property:id,property_no,sub_unit_no', 'district:id,name', 'possession'])
            ->whereHas('applicant', fn ($q) => $q->where('user_id', $request->user()->id))
            ->orderByDesc('created_at')
            ->get();
    }

    private function authoriseOwn(Request $request, Application $application): void
    {
        $user = $request->user();

        if ($application->applicant?->user_id === $user->id) {
            return;
        }
        // A dealing assistant files on behalf of walk-in applicants; the
        // district office also completes files for applicants it has called.
        if ($user->hasAnyPermission('applications.create', 'applications.update')
            && $user->hasPermission('applications.view_district')
            && (int) $application->district_id === (int) $user->district_id) {
            return;
        }

        abort(403, __('This application is not yours.'));
    }

    /**
     * Create the applicant record and the request the district office will
     * pick up. Re-sending step 1 updates the open request instead of filing a
     * second one.
     */
    private function submitIntakeRequest(Request $request, array $data): IntakeRequest
    {
        $user = $request->user();
        $draft = $this->draft($request);

        $particulars = [
            'full_name'           => $data['full_name'],
            'parentage_type'      => $data['parentage_type'],
            'parentage_name'      => $data['parentage_name'],
            'cnic'                => $data['cnic'],
            'contact'             => $data['contact'],
            'email'               => ($data['email'] ?? null) ?: $user->email,
            'postal_address'      => $data['postal_address'],
            'address_district_id' => $data['address_district_id'] ?? null,
        ];

        $intake = DB::transaction(function () use ($user, $draft, $data, $particulars) {
            $existing = isset($draft['intake_request_id'])
                ? IntakeRequest::find($draft['intake_request_id'])
                : null;

            if ($existing && $existing->user_id === $user->id && $existing->isOpen()) {
                $existing->applicant->update($particulars + ['updated_by' => $user->id]);
                if ((int) $existing->district_id !== (int) $data['property_district_id']) {
                    $existing->update(['district_id' => $data['property_district_id']]);
                }

                return $existing;
            }

            $applicant = Applicant::create($particulars + [
                'user_id'    => $user->id,
                'created_by' => $user->id,
            ]);

            return IntakeRequest::create([
                'reference_no' => IntakeRequest::nextReferenceNo((int) $data['property_district_id']),
                'applicant_id' => $applicant->id,
                'district_id'  => $data['property_district_id'],
                'user_id'      => $user->id,
                'status'       => IntakeRequest::NEW,
                'created_by'   => $user->id,
            ]);
        });

        $this->mergeDraft($request, ['intake_request_id' => $intake->id]);

        return $intake;
    }

    private function authoriseIntake(Request $request, IntakeRequest $intake): void
    {
        $user = $request->user();

        if ($intake->user_id === $user->id || $intake->canBeHandledBy($user)) {
            return;
        }

        abort(403, __('This request is outside your jurisdiction.'));
    }

    /**
     * Steps 2 and 3 create a new application. Officers who do not file
     * applications themselves may use them only to complete a request.
     */
    private function requireCreateOrIntake(Request $request, array $draft): void
    {
        if ($request->user()->hasPermission('applications.create')) {
            return;
        }

        abort_if(empty($draft['intake_request_id']), 403,
            __('Open a request from the requests queue to complete it.'));
    }

    private function myRequests(Request $request)
    {
        return IntakeRequest::query()
            ->with(['district:id,name', 'application:id,application_no'])
            ->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->get();
    }
}
