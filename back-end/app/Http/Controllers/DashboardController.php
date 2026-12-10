<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\IntakeRequest;
use App\Services\ArrearsService;
use App\Services\ReportDataService;
use App\Services\SettingService;
use App\Services\WorkflowService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The home screen, which is a different thing depending on who signed in.
 *
 * A member of the public wants one question answered — what is happening with
 * my application, and is anything waiting on me. An officer wants their work
 * queue. The Chairman wants performance. Showing all three to everyone would
 * make the screen useless to all of them, so the controller picks a view
 * rather than piling conditionals into one template.
 */
class DashboardController extends Controller
{
    public function __construct(
        private readonly ArrearsService $arrears,
        private readonly SettingService $settings,
        private readonly ReportDataService $data,
    ) {
    }

    public function __invoke(Request $request): View
    {
        $user = $request->user();

        if ($user->isApplicant()) {
            return $this->applicantHome($request);
        }

        // Chairman / Secretary / Auditor see performance first. The Administrator
        // also holds reports.executive, but their first job is the approval queue,
        // so they land on the officer work screen like the District Officer.
        if ($user->hasPermission('reports.executive')
            && ! $user->hasPermission('applications.scrutinise')
            && ! $user->hasPermission('approvals.administrator')) {
            return $this->executiveHome($request);
        }

        return $this->officerHome($request);
    }

    // ---- the public ---------------------------------------------------------

    private function applicantHome(Request $request): View
    {
        $user = $request->user();

        $applications = Application::query()
            ->with(['property:id,property_no,sub_unit_no', 'district:id,name', 'possession'])
            ->whereHas('applicant', fn ($q) => $q->where('user_id', $user->id))
            ->orderByDesc('created_at')
            ->get();

        // What, if anything, is waiting on the applicant rather than the office.
        $actions = [];
        foreach ($applications as $app) {
            if ($app->status === WorkflowService::DRAFT) {
                $actions[] = [
                    'app'   => $app,
                    'tone'  => 'warn',
                    'title' => __('Finish this application'),
                    'body'  => __('It has not been submitted yet, so the department has not seen it.'),
                    'cta'   => __('Continue'),
                    'route' => route('apply.evidence', $app),
                ];
            } elseif ($app->status === WorkflowService::RETURNED_DEFICIENT) {
                $actions[] = [
                    'app'   => $app,
                    'tone'  => 'danger',
                    'title' => __('The office needs something from you'),
                    'body'  => $app->status_remarks ?: __('A document is missing or unclear.'),
                    'cta'   => __('Open'),
                    'route' => route('documents.index', $app),
                ];
            } elseif ($app->payment_status === 'PENDING') {
                $actions[] = [
                    'app'   => $app,
                    'tone'  => 'warn',
                    'title' => __('Your Rs. :amount deposit is not confirmed', [
                        'amount' => number_format((float) $this->settings->decimal('processing_fee', '5000.00'), 0),
                    ]),
                    'body'  => __('Nothing moves until Accounts confirms it with the bank.'),
                    'cta'   => __('Deposit'),
                    'route' => route('fee.index', $app),
                ];
            } elseif ((float) $app->arrears_balance > 0) {
                $actions[] = [
                    'app'   => $app,
                    'tone'  => 'warn',
                    'title' => __('Rs. :amount is outstanding', ['amount' => number_format((float) $app->arrears_balance, 0)]),
                    'body'  => __('Arrears must be cleared, or spread over instalments, before approval.'),
                    'cta'   => __('See the ledger'),
                    'route' => route('arrears.index', $app),
                ];
            }
        }

        $requests = IntakeRequest::query()
            ->with('district:id,name')
            ->where('user_id', $user->id)
            ->whereIn('status', [IntakeRequest::NEW, IntakeRequest::CONTACTED, IntakeRequest::CLOSED])
            ->orderByDesc('created_at')
            ->get();

        return view('dashboard.applicant', [
            'applications' => $applications,
            'requests'     => $requests,
            'actions'      => $actions,
            'fee'          => $this->settings->decimal('processing_fee', '5000.00'),
            'cutoff'       => $this->settings->date('possession_cutoff_date', '2009-12-31'),
            'cutoffStated' => $this->settings->date('possession_cutoff_date', '2009-12-31')?->addDay(),
        ]);
    }

    // ---- officers ------------------------------------------------------------

    private function officerHome(Request $request): View
    {
        $user = $request->user();
        $scope = fn () => Application::query()->visibleTo($user);
        $today = now()->toDateString();

        // Each tile is a piece of work, and clicking it goes to that work.
        $work = [];

        $handlesRequests = $user->hasAnyPermission('applications.create', 'applications.scrutinise');
        $newRequests = collect();

        if ($handlesRequests) {
            $newRequests = IntakeRequest::query()->visibleTo($user)->open()
                ->with(['applicant:id,full_name,contact', 'district:id,name'])
                ->orderByRaw("status = 'NEW' DESC")->orderBy('created_at')
                ->limit(5)->get();

            $waiting = IntakeRequest::query()->visibleTo($user)->where('status', IntakeRequest::NEW)->count();

            $work[] = [
                'label' => __('Requests to call'),
                'value' => $waiting,
                'sub'   => __('particulars sent from step 1'),
                'tone'  => $waiting > 0 ? 'is-warn' : '',
                'route' => route('queue.requests'),
            ];
        }

        if ($user->hasPermission('fee.verify')) {
            $work[] = [
                'label' => __('Deposits to confirm'),
                'value' => $scope()->where('payment_status', 'PENDING')
                             ->whereHas('feePayments', fn ($q) => $q->where('status', 'PENDING'))->count(),
                'sub'   => __('nothing proceeds until confirmed'),
                'tone'  => 'is-warn',
                'route' => route('queue.scrutiny'),
            ];
        }

        if ($user->hasPermission('applications.scrutinise')) {
            $work[] = [
                'label' => __('Waiting for scrutiny'),
                'value' => $scope()->where('payment_status', 'PAID')
                             ->whereIn('status', [WorkflowService::FEE_VERIFICATION, WorkflowService::SCRUTINY])
                             ->count(),
                'sub'   => __('paid, and ready to examine'),
                'tone'  => '',
                'route' => route('queue.scrutiny'),
            ];
        }

        if ($user->hasPermission('assessment.propose')) {
            $overdue = $scope()->open()
                ->whereNotNull('assessment_due_date')->whereNull('rent_fixed_at')
                ->whereDate(DB::raw('COALESCE(assessment_extended_to, assessment_due_date)'), '<', $today)
                ->count();

            $work[] = [
                'label' => __('Assessments in hand'),
                'value' => $scope()->open()->whereIn('status', [
                    WorkflowService::ASSESSMENT_PROPOSED, WorkflowService::NOTICE_ISSUED,
                    WorkflowService::OBJECTION_WINDOW, WorkflowService::HEARING,
                ])->count(),
                'sub'   => $overdue > 0
                    ? __(':count past the 60-day limit', ['count' => $overdue])
                    : __('all within the 60-day limit'),
                'tone'  => $overdue > 0 ? 'is-danger' : '',
                'route' => route('queue.assessment'),
            ];
        }

        if ($user->hasPermission('objections.decide')) {
            $open = DB::table('objections as o')
                ->join('applications as a', 'a.id', '=', 'o.application_id')
                ->whereIn('o.status', ['FILED', 'UNDER_HEARING'])
                ->whereNull('o.deleted_at')->whereNull('a.deleted_at')
                ->when(! $user->hasPermission('applications.view_all'),
                       fn ($q) => $q->where('a.district_id', $user->district_id))
                ->count();

            $work[] = [
                'label' => __('Objections to decide'),
                'value' => $open,
                'sub'   => __('rent cannot be fixed until decided'),
                'tone'  => $open > 0 ? 'is-warn' : '',
                'route' => route('queue.objections'),
            ];
        }

        if ($user->hasPermission('approvals.administrator')) {
            $overdue = $scope()->where('status', WorkflowService::PENDING_ADMIN_APPROVAL)
                ->whereDate('admin_approval_due_date', '<', $today)->count();

            $work[] = [
                'label' => __('Awaiting your approval'),
                'value' => $scope()->where('status', WorkflowService::PENDING_ADMIN_APPROVAL)->count(),
                'sub'   => $overdue > 0
                    ? __(':count past the one-month limit', ['count' => $overdue])
                    : __('within the one-month limit'),
                'tone'  => $overdue > 0 ? 'is-danger' : '',
                'route' => route('queue.approvals'),
            ];
        }

        if ($user->hasPermission('arrears.view')) {
            $work[] = [
                'label' => __('Arrears outstanding'),
                'value' => 'Rs. ' . number_format((float) ($scope()->sum('arrears_balance') ?: 0), 0),
                'sub'   => __('across all open cases'),
                'tone'  => 'is-gold',
                'route' => route('queue.arrears'),
            ];
        }

        $recent = $scope()
            ->with(['applicant:id,full_name', 'property:id,property_no,sub_unit_no', 'district:id,name'])
            ->orderByDesc('updated_at')->limit(5)->get();

        return view('dashboard.officer', [
            'work'            => $work,
            'recent'          => $recent,
            'handlesRequests' => $handlesRequests,
            'newRequests'     => $newRequests,
        ]);
    }

    // ---- Chairman and above --------------------------------------------------

    private function executiveHome(Request $request): View
    {
        $user = $request->user();

        return view('dashboard.executive', [
            'headline'    => $this->data->headline($user),
            'performance' => $this->data->performance($user),
            'monthly'     => $this->data->monthlyIntake($user),
            'disposal'    => $this->data->monthlyDisposal($user),
            'litigation'  => $this->data->litigationSummary($user),
            'breaches'    => $this->data->breaches($user),
            'objections'  => $this->data->objections(),
            'waitingRequests' => IntakeRequest::query()->visibleTo($user)->open()->count(),
        ]);
    }
}
