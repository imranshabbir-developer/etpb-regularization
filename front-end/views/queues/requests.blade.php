@extends('layouts.app')

@section('title', __('Requests to call'))
@section('heading', __('Requests to call'))

@section('content')

<div class="page-head">
    <h1>{{ __('Requests to call') }}</h1>
    <p class="lede">{{ __('Applicants who sent only their particulars. Call them, then complete the application with them.') }}</p>
</div>

<div class="tiles">
    <div class="tile {{ $counts['new'] > 0 ? 'is-warn' : '' }}">
        <div class="tile-label">{{ __('Waiting for a call') }}</div>
        <div class="tile-value">{{ number_format($counts['new']) }}</div>
    </div>
    <div class="tile">
        <div class="tile-label">{{ __('Contacted') }}</div>
        <div class="tile-value">{{ number_format($counts['contacted']) }}</div>
    </div>
    <div class="tile">
        <div class="tile-label">{{ __('Completed or closed') }}</div>
        <div class="tile-value">{{ number_format($counts['done']) }}</div>
    </div>
</div>

<div class="tab-list" role="tablist" aria-label="{{ __('Requests') }}">
    <a role="tab" class="tab no-underline" href="{{ route('queue.requests', ['tab' => 'open']) }}"
       aria-selected="{{ $tab === 'open' ? 'true' : 'false' }}">
        {{ __('Open') }} <span class="badge badge-neutral">{{ $counts['new'] + $counts['contacted'] }}</span>
    </a>
    <a role="tab" class="tab no-underline" href="{{ route('queue.requests', ['tab' => 'done']) }}"
       aria-selected="{{ $tab === 'done' ? 'true' : 'false' }}">
        {{ __('Completed or closed') }} <span class="badge badge-neutral">{{ $counts['done'] }}</span>
    </a>
</div>

<div class="card">
    @if ($requests->isEmpty())
        <div class="empty">
            @include('partials.icon', ['name' => 'check'])
            <p class="mb-0">{{ $tab === 'open' ? __('No one is waiting for a call.') : __('Nothing here yet.') }}</p>
        </div>
    @else
        <div class="card-body tight">
            @foreach ($requests as $req)
                @php $a = $req->applicant; @endphp
                <div class="request-row">
                    <div class="min-w-0">
                        <div class="inline-list">
                            <strong>{{ $a?->nameWithParentage(true) }}</strong>
                            <span class="badge badge-{{ $req->statusTone() }}">{{ __($req->statusLabel()) }}</span>
                        </div>
                        <div class="faint text-[.8rem] mt-0.5">
                            <span class="tabular-nums">{{ $req->reference_no }}</span>
                            &middot; {{ __('CNIC') }} <span class="tabular-nums">{{ $a?->maskedCnic() }}</span>
                            &middot; {{ __($req->district?->name ?? '') }}
                            &middot; {{ __('sent :time', ['time' => $req->created_at->diffForHumans()]) }}
                        </div>
                        @if ($req->contacted_at)
                            <div class="faint text-[.78rem]">
                                {{ __('Contacted :time by :name', ['time' => $req->contacted_at->diffForHumans(), 'name' => $req->contactedBy?->name ?? '—']) }}
                                @if ($req->officer_remarks) &middot; {{ $req->officer_remarks }} @endif
                            </div>
                        @endif
                        @if ($req->status === \App\Models\IntakeRequest::CLOSED && $req->closed_reason)
                            <div class="faint text-[.78rem]">{{ __('Closed:') }} {{ $req->closed_reason }}</div>
                        @endif
                    </div>

                    <div class="btn-row">
                        @if ($req->isOpen())
                            <a href="tel:{{ preg_replace('/[^0-9+]/', '', (string) $a?->contact) }}" class="btn btn-outline btn-sm">
                                @include('partials.icon', ['name' => 'phone']) {{ $a?->contact }}
                            </a>
                            @if ($req->canBeHandledBy(auth()->user()))
                                <a href="{{ route('apply.requests.resume', $req) }}" class="btn btn-primary btn-sm">
                                    {{ __('Complete application') }} @include('partials.icon', ['name' => 'arrow-right'])
                                </a>
                            @endif
                        @elseif ($req->application)
                            <a href="{{ route('applications.show', $req->application) }}" class="btn btn-outline btn-sm">
                                {{ $req->application->application_no }}
                            </a>
                        @endif
                    </div>
                </div>

                @if ($req->isOpen() && $req->canBeHandledBy(auth()->user()))
                    <details class="mb-2">
                        <summary class="cursor-pointer text-[.82rem] muted">{{ __('Record the call, or close the request') }}</summary>
                        <div class="grid-2 mt-2">
                            <form method="POST" action="{{ route('intake.contacted', $req) }}">
                                @csrf
                                <div class="field">
                                    <label for="remarks_{{ $req->id }}">{{ __('Note from the call (optional)') }}</label>
                                    <textarea id="remarks_{{ $req->id }}" name="officer_remarks" class="textarea"
                                              style="min-height:60px" maxlength="2000">{{ $req->officer_remarks }}</textarea>
                                </div>
                                <button type="submit" class="btn btn-outline btn-sm">{{ __('Mark as contacted') }}</button>
                            </form>
                            <form method="POST" action="{{ route('intake.close', $req) }}">
                                @csrf
                                <div class="field">
                                    <label for="close_{{ $req->id }}">{{ __('Reason for closing') }} <span class="req">*</span></label>
                                    <textarea id="close_{{ $req->id }}" name="closed_reason" class="textarea"
                                              style="min-height:60px" required minlength="5" maxlength="2000"></textarea>
                                </div>
                                <button type="submit" class="btn btn-ghost btn-sm">{{ __('Close request') }}</button>
                            </form>
                        </div>
                    </details>
                @endif

                @if (! $loop->last)<hr class="divider my-1">@endif
            @endforeach
        </div>
        @if ($requests->hasPages())
            <div class="card-foot">{{ $requests->links() }}</div>
        @endif
    @endif
</div>

@endsection
