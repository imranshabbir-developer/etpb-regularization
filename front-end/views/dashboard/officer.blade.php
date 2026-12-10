@extends('layouts.app')

@section('title', __('Dashboard'))
@section('heading', __('Dashboard'))

@section('content')

@php
    $first = auth()->user()->greetingName();
@endphp

<div class="page-head">
    <h1>{{ now()->hour < 12 ? __('Good morning') : (now()->hour < 17 ? __('Good afternoon') : __('Good evening')) }},
        {{ $first }}</h1>
    <p class="lede">
        {{ __(auth()->user()->primaryRole()?->name ?? '') }}
        @if (auth()->user()->district) &middot; {{ __(auth()->user()->district->name) }} @endif
    </p>
</div>

@if (! empty($work))
    <div class="tiles">
        @foreach ($work as $tile)
            <a href="{{ $tile['route'] }}" class="tile {{ $tile['tone'] }} no-underline hover:no-underline block">
                <div class="tile-label">{{ __($tile['label']) }}</div>
                <div class="tile-value">{{ is_numeric($tile['value']) ? number_format($tile['value']) : $tile['value'] }}</div>
                <div class="tile-sub">{{ __($tile['sub'] ?? '') }}</div>
            </a>
        @endforeach
    </div>
@endif

<div class="tabs" data-tabs="officer-home">
    <div class="tab-list" role="tablist" aria-label="{{ __('Your work') }}">
        @if ($handlesRequests)
            <button type="button" role="tab" class="tab" id="tab-requests" aria-controls="panel-requests" aria-selected="true">
                {{ __('Requests to call') }}
                @php $waitingNew = $newRequests->where('status', \App\Models\IntakeRequest::NEW)->count(); @endphp
                @if ($waitingNew > 0)<span class="badge badge-warn">{{ $waitingNew }}</span>@endif
            </button>
        @endif
        <button type="button" role="tab" class="tab" id="tab-recent" aria-controls="panel-recent"
                aria-selected="{{ $handlesRequests ? 'false' : 'true' }}">
            {{ __('Recent applications') }}
        </button>
    </div>

    @if ($handlesRequests)
        <div class="tab-panel" role="tabpanel" id="panel-requests" aria-labelledby="tab-requests">
            <div class="card">
                <div class="card-head">
                    <h3>{{ __('Applicants waiting for a call') }}</h3>
                    <div class="card-actions">
                        <a href="{{ route('queue.requests') }}" class="btn btn-outline btn-sm">{{ __('All') }}</a>
                    </div>
                </div>
                @if ($newRequests->isEmpty())
                    <div class="empty">
                        @include('partials.icon', ['name' => 'check'])
                        <p class="mb-0">{{ __('No one is waiting for a call.') }}</p>
                    </div>
                @else
                    <div class="card-body tight">
                        @foreach ($newRequests as $req)
                            <div class="request-row">
                                <div class="min-w-0">
                                    <strong>{{ $req->applicant?->full_name }}</strong>
                                    <span class="badge badge-{{ $req->statusTone() }}">{{ __($req->statusLabel()) }}</span>
                                    <div class="faint text-[.8rem]">
                                        <span class="tabular-nums">{{ $req->applicant?->contact }}</span>
                                        &middot; {{ __($req->district?->name ?? '') }}
                                        &middot; {{ __('sent :time', ['time' => $req->created_at->diffForHumans()]) }}
                                    </div>
                                </div>
                                @if ($req->canBeHandledBy(auth()->user()))
                                    <a href="{{ route('apply.requests.resume', $req) }}" class="btn btn-primary btn-sm">
                                        {{ __('Complete application') }}
                                    </a>
                                @endif
                            </div>
                            @if (! $loop->last)<hr class="divider my-1">@endif
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    @endif

    <div class="tab-panel" role="tabpanel" id="panel-recent" aria-labelledby="tab-recent" @if ($handlesRequests) hidden @endif>
<div class="card">
    <div class="card-head">
        <h3>{{ __('Recent applications') }}</h3>
        <div class="card-actions">
            <a href="{{ route('applications.index') }}" class="btn btn-outline btn-sm">{{ __('All') }}</a>
        </div>
    </div>

    @if ($recent->isEmpty())
        <div class="empty">
            @include('partials.icon', ['name' => 'empty'])
            <p class="mb-0">{{ __('Nothing yet.') }}</p>
        </div>
    @else
        <div class="table-wrap border-0 rounded-none">
            <table class="data">
                <thead>
                <tr><th>{{ __('Application') }}</th><th>{{ __('Applicant') }}</th><th>{{ __('Stage') }}</th><th>{{ __('Updated') }}</th></tr>
                </thead>
                <tbody>
                @foreach ($recent as $app)
                    <tr>
                        <td class="nowrap">
                            <a href="{{ route('applications.show', $app) }}">{{ $app->application_no }}</a>
                        </td>
                        <td>{{ $app->applicant?->full_name }}</td>
                        <td><span class="badge badge-{{ $app->statusTone() }}">{{ __($app->statusLabel()) }}</span></td>
                        <td class="nowrap faint" title="{{ $app->updated_at?->translatedFormat('d-m-Y H:i') }}">{{ $app->updated_at?->translatedFormat('d M') }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
    </div>
</div>

@endsection
