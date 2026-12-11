<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Services\WorkflowService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Officer work queues.
 *
 * Each queue answers one question: what is sitting on my desk right now. They
 * are deliberately separate lists rather than filters on the master list,
 * because an officer's day is organised by the act they are about to perform,
 * not by the state an application happens to be in.
 *
 * Submitted applications go to the District Officer (Deputy Administrator)
 * for scrutiny — there is no separate Accounts fee-confirmation desk.
 */
class QueueController extends Controller
{
    /** Applications waiting for the District Officer to scrutinise. */
    public function scrutiny(Request $request): View
    {
        $user = $request->user();

        // Legacy / edge unpaid rows (kept for the view; normally empty).
        $awaitingPayment = Application::query()->visibleTo($user)
            ->with(['applicant:id,full_name', 'district:id,name', 'feePayments'])
            ->where('payment_status', 'PENDING')
            ->whereIn('status', [
                WorkflowService::SUBMITTED,
                WorkflowService::FEE_VERIFICATION,
            ])
            ->orderBy('submitted_at')
            ->get();

        $toScrutinise = Application::query()->visibleTo($user)
            ->with(['applicant:id,full_name', 'property:id,property_no', 'district:id,name'])
            ->whereIn('status', [
                WorkflowService::SUBMITTED,
                WorkflowService::FEE_VERIFICATION,
                WorkflowService::SCRUTINY,
                WorkflowService::SITE_INSPECTION,
            ])
            ->orderBy('submitted_at')
            ->paginate(10);

        return view('queues.scrutiny', [
            'awaitingPayment' => $awaitingPayment,
            'applications'    => $toScrutinise,
            'stats'           => [
                'deposits'   => $awaitingPayment->count(),
                'scrutiny'   => $toScrutinise->total(),
            ],
        ]);
    }

    /** Assessment work, ordered by how close the 60-day limit is. */
    public function assessment(Request $request): View
    {
        $user = $request->user();

        $applications = Application::query()->visibleTo($user)
            ->with(['applicant:id,full_name', 'property:id,property_no', 'district:id,name'])
            ->where('payment_status', 'PAID')
            ->whereIn('status', [
                WorkflowService::ASSESSMENT_PROPOSED,
                WorkflowService::NOTICE_ISSUED,
                WorkflowService::OBJECTION_WINDOW,
                WorkflowService::HEARING,
                WorkflowService::RENT_FIXED,
            ])
            ->orderByRaw('COALESCE(assessment_extended_to, assessment_due_date) IS NULL')
            ->orderByRaw('COALESCE(assessment_extended_to, assessment_due_date) ASC')
            ->paginate(10);

        $base = Application::query()->visibleTo($user)
            ->where('payment_status', 'PAID')
            ->whereIn('status', [
                WorkflowService::ASSESSMENT_PROPOSED,
                WorkflowService::NOTICE_ISSUED,
                WorkflowService::OBJECTION_WINDOW,
                WorkflowService::HEARING,
                WorkflowService::RENT_FIXED,
            ]);

        $overdue = (clone $base)
            ->whereRaw('COALESCE(assessment_extended_to, assessment_due_date) IS NOT NULL')
            ->whereRaw('COALESCE(assessment_extended_to, assessment_due_date) < CURDATE()')
            ->count();

        $dueSoon = (clone $base)
            ->whereRaw('COALESCE(assessment_extended_to, assessment_due_date) IS NOT NULL')
            ->whereRaw('COALESCE(assessment_extended_to, assessment_due_date) BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)')
            ->count();

        return view('queues.assessment', [
            'applications' => $applications,
            'stats'        => [
                'in_queue' => $applications->total(),
                'overdue'  => $overdue,
                'due_soon' => $dueSoon,
            ],
        ]);
    }

    /** Objections still undecided, oldest first — these hold up the fixation. */
    public function objections(Request $request): View
    {
        $user = $request->user();

        $objections = DB::table('objections as o')
            ->join('applications as a', 'a.id', '=', 'o.application_id')
            ->leftJoin('districts as d', 'd.id', '=', 'a.district_id')
            ->leftJoin('public_notices as n', 'n.id', '=', 'o.public_notice_id')
            ->whereNull('o.deleted_at')->whereNull('a.deleted_at')
            ->whereIn('o.status', ['FILED', 'UNDER_HEARING'])
            ->when(! $user->hasPermission('applications.view_all'),
                   fn ($q) => $q->where('a.district_id', $user->district_id))
            ->select('o.id', 'o.objection_no', 'o.objector_name', 'o.filed_on', 'o.is_within_time',
                     'o.status', 'o.plea', 'a.id as application_id', 'a.application_no',
                     'd.name as district', 'n.objection_deadline')
            ->orderBy('o.filed_on')
            ->paginate(10);

        $filed = DB::table('objections as o')
            ->join('applications as a', 'a.id', '=', 'o.application_id')
            ->whereNull('o.deleted_at')->whereNull('a.deleted_at')
            ->where('o.status', 'FILED')
            ->when(! $user->hasPermission('applications.view_all'),
                   fn ($q) => $q->where('a.district_id', $user->district_id))
            ->count();

        $hearing = DB::table('objections as o')
            ->join('applications as a', 'a.id', '=', 'o.application_id')
            ->whereNull('o.deleted_at')->whereNull('a.deleted_at')
            ->where('o.status', 'UNDER_HEARING')
            ->when(! $user->hasPermission('applications.view_all'),
                   fn ($q) => $q->where('a.district_id', $user->district_id))
            ->count();

        return view('queues.objections', [
            'objections' => $objections,
            'stats'      => [
                'undecided' => $objections->total(),
                'filed'     => $filed,
                'hearing'   => $hearing,
            ],
        ]);
    }

    /** Where the money is: assessed, recovered, outstanding. */
    public function arrears(Request $request): View
    {
        $user = $request->user();

        $applications = Application::query()->visibleTo($user)
            ->with(['applicant:id,full_name', 'district:id,name'])
            ->where('arrears_balance', '>', 0)
            ->orderByDesc('arrears_balance')
            ->paginate(10);

        $totals = Application::query()->visibleTo($user)
            ->selectRaw('COALESCE(SUM(total_arrears),0) a, COALESCE(SUM(arrears_paid),0) p, '
                      . 'COALESCE(SUM(arrears_balance),0) b')
            ->first();

        return view('queues.arrears', [
            'applications' => $applications,
            'totals'       => $totals,
        ]);
    }

    /** The sub-judice inventory. */
    public function litigation(Request $request): View
    {
        $user = $request->user();

        $litigations = DB::table('litigations as l')
            ->leftJoin('applications as a', 'a.id', '=', 'l.application_id')
            ->leftJoin('districts as d', 'd.id', '=', 'a.district_id')
            ->leftJoin('applicants as ap', 'ap.id', '=', 'a.applicant_id')
            ->whereNull('l.deleted_at')
            ->when(! $user->hasPermission('applications.view_all'),
                   fn ($q) => $q->where('a.district_id', $user->district_id))
            ->select('l.*', 'a.application_no', 'a.id as application_id',
                     'd.name as district', 'ap.full_name as applicant')
            ->orderByDesc('l.is_pending')
            ->orderBy('l.next_hearing_date')
            ->paginate(10);

        $scope = DB::table('litigations as l')
            ->leftJoin('applications as a', 'a.id', '=', 'l.application_id')
            ->whereNull('l.deleted_at')
            ->when(! $user->hasPermission('applications.view_all'),
                   fn ($q) => $q->where('a.district_id', $user->district_id));

        $pending = (clone $scope)->where('l.is_pending', true)->count();
        $restraining = (clone $scope)->where('l.has_restraining_order', true)->where('l.is_pending', true)->count();

        return view('queues.litigation', [
            'litigations' => $litigations,
            'today'       => Carbon::today(),
            'stats'       => [
                'total'       => $litigations->total(),
                'pending'     => $pending,
                'restraining' => $restraining,
            ],
        ]);
    }
}
