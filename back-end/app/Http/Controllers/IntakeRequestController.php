<?php

namespace App\Http\Controllers;

use App\Models\IntakeRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Requests sent from step 1 of the guided form. The district office calls the
 * applicant, records that it has done so, and either completes the application
 * through the guided form or closes the request with a reason.
 */
class IntakeRequestController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_if($user->isApplicant(), 403);

        $tab = in_array($request->query('tab'), ['open', 'done'], true) ? $request->query('tab') : 'open';

        $base = fn () => IntakeRequest::query()->visibleTo($user);

        $requests = $base()
            ->with(['applicant', 'district:id,name', 'application:id,application_no', 'contactedBy:id,name'])
            ->when($tab === 'open',
                fn ($q) => $q->open()->orderByRaw("status = 'NEW' DESC")->orderBy('created_at'),
                fn ($q) => $q->whereIn('status', [IntakeRequest::CONVERTED, IntakeRequest::CLOSED])->orderByDesc('updated_at'))
            ->paginate(10)
            ->withQueryString();

        return view('queues.requests', [
            'requests' => $requests,
            'tab'      => $tab,
            'counts'   => [
                'new'       => $base()->where('status', IntakeRequest::NEW)->count(),
                'contacted' => $base()->where('status', IntakeRequest::CONTACTED)->count(),
                'done'      => $base()->whereIn('status', [IntakeRequest::CONVERTED, IntakeRequest::CLOSED])->count(),
            ],
        ]);
    }

    public function contacted(Request $request, IntakeRequest $intake): RedirectResponse
    {
        $this->authorise($request, $intake);

        $data = $request->validate([
            'officer_remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! $intake->isOpen()) {
            return back()->with('error', __('This request is no longer open.'));
        }

        $intake->update([
            'status'          => IntakeRequest::CONTACTED,
            'contacted_at'    => now(),
            'contacted_by'    => $request->user()->id,
            'officer_remarks' => $data['officer_remarks'] ?? $intake->officer_remarks,
        ]);

        return back()->with('status', __('Request :ref marked as contacted.', ['ref' => $intake->reference_no]));
    }

    public function close(Request $request, IntakeRequest $intake): RedirectResponse
    {
        $this->authorise($request, $intake);

        $data = $request->validate([
            'closed_reason' => ['required', 'string', 'min:5', 'max:2000'],
        ], [
            'closed_reason.required' => __('Record why the request is being closed.'),
        ]);

        if (! $intake->isOpen()) {
            return back()->with('error', __('This request is no longer open.'));
        }

        $intake->update([
            'status'        => IntakeRequest::CLOSED,
            'closed_at'     => now(),
            'closed_by'     => $request->user()->id,
            'closed_reason' => $data['closed_reason'],
        ]);

        return back()->with('status', __('Request :ref closed.', ['ref' => $intake->reference_no]));
    }

    private function authorise(Request $request, IntakeRequest $intake): void
    {
        abort_unless($intake->canBeHandledBy($request->user()), 403,
            __('This request is outside your jurisdiction.'));
    }
}
