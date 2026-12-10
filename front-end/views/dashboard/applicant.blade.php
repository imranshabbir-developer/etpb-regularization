@extends('layouts.app')

@section('title', __('Home'))
@section('heading', __('Home'))

@section('content')

@php $first = auth()->user()->greetingName(); @endphp

<div class="page-head">
    <h1>{{ now()->hour < 12 ? __('Good morning') : (now()->hour < 17 ? __('Good afternoon') : __('Good evening')) }},
        {{ $first }}</h1>
    <p class="lede">{{ __('Regularization of Possession') }}</p>
</div>

@if ($applications->isNotEmpty())
    <div class="tiles">
        <div class="tile">
            <div class="tile-label">{{ __('My applications') }}</div>
            <div class="tile-value">{{ number_format($applications->count()) }}</div>
            <div class="tile-sub">
                {{ __(':open open · :regularized regularized', [
                    'open' => $applications->where('status', '!=', \App\Services\WorkflowService::REGULARIZED)->count(),
                    'regularized' => $applications->where('status', \App\Services\WorkflowService::REGULARIZED)->count(),
                ]) }}
            </div>
        </div>
        <div class="tile {{ count($actions) > 0 ? 'is-warn' : '' }}">
            <div class="tile-label">{{ __('Needs your action') }}</div>
            <div class="tile-value">{{ number_format(count($actions)) }}</div>
            <div class="tile-sub">{{ count($actions) ? __('Finish these first') : __('Nothing waiting on you') }}</div>
        </div>
    </div>
@endif

@forelse ($actions as $action)
    <div class="alert alert-{{ $action['tone'] }}">
        @include('partials.icon', ['name' => 'alert'])
        <div class="flex flex-wrap items-center gap-3 w-full">
            <div class="min-w-0 flex-1">
                <strong>{{ __($action['title']) }}</strong>
                <p class="mb-0">
                    {{ __($action['body'] ?? '') }}
                    <span class="faint">({{ $action['app']->application_no }})</span>
                </p>
            </div>
            <a href="{{ $action['route'] }}" class="btn btn-primary btn-sm shrink-0">
                {{ __($action['cta']) }} @include('partials.icon', ['name' => 'arrow-right'])
            </a>
        </div>
    </div>
@empty
@endforelse

@if ($applications->isEmpty() && $requests->isNotEmpty())
    @include('dashboard.partials.applicant-requests')
    <div class="btn-row mt-4">
        <a href="{{ route('apply.start') }}" class="btn btn-outline">
            @include('partials.icon', ['name' => 'plus']) {{ __('Apply for another property') }}
        </a>
    </div>
@elseif ($applications->isEmpty())
    <div class="card">
        <div class="card-body text-center py-10">
            <div class="brand-mark mx-auto mb-3">@include('partials.icon', ['name' => 'file'])</div>
            <h2 class="mb-2">{{ __('You have not applied yet') }}</h2>
            <p class="lede max-w-[540px] mx-auto mb-4">
                {!! __('If you were in actual physical possession of an evacuee trust property <strong>prior to :date</strong>, you can apply to be recorded as its tenant.', ['date' => e($cutoffStated?->translatedFormat('j F Y'))]) !!}
            </p>
            <a href="{{ route('apply.start') }}" class="btn btn-primary btn-lg">
                {{ __('Start an application') }} @include('partials.icon', ['name' => 'arrow-right'])
            </a>
            <p class="hint mt-3 mb-0">
                {{ __('Six short steps · you will need your CNIC, your papers, and a Rs. :fee pay order', ['fee' => number_format((float) $fee, 0)]) }}
            </p>
        </div>
    </div>
@else
    @if ($requests->isNotEmpty())
    <div class="tabs" data-tabs="applicant-home">
        <div class="tab-list" role="tablist" aria-label="{{ __('My applications') }}">
            <button type="button" role="tab" class="tab" id="tab-apps" aria-controls="panel-apps" aria-selected="true">
                {{ __('My applications') }} <span class="badge badge-neutral">{{ $applications->count() }}</span>
            </button>
            <button type="button" role="tab" class="tab" id="tab-requests" aria-controls="panel-requests" aria-selected="false">
                {{ __('Sent to the office') }} <span class="badge badge-neutral">{{ $requests->count() }}</span>
            </button>
        </div>
        <div class="tab-panel" role="tabpanel" id="panel-requests" aria-labelledby="tab-requests" hidden>
            @include('dashboard.partials.applicant-requests')
        </div>
        <div class="tab-panel" role="tabpanel" id="panel-apps" aria-labelledby="tab-apps">
    @endif
    @foreach ($applications as $app)
        <div class="card">
            <div class="card-head flex-wrap">
                <h3>{{ $app->application_no }}</h3>
                <span class="badge badge-{{ $app->payment_status === 'PAID' ? 'good' : 'warn' }}">
                    {{ __('Payment :status', ['status' => __($app->payment_status ?? '')]) }}
                </span>
                <span class="badge badge-{{ $app->statusTone() }}">{{ __($app->statusLabel()) }}</span>
            </div>

            <div class="card-body">
                <dl class="kv">
                    <dt>{{ __('Property') }}</dt>
                    <dd>
                        {{ $app->property?->property_no }}@if ($app->property?->sub_unit_no)/{{ $app->property->sub_unit_no }}@endif
                        &middot; {{ __($app->district?->name ?? '') }}
                    </dd>
                    @if ($app->assessed_monthly_rent)
                        <dt>{{ __('Rent fixed') }}</dt>
                        <dd><strong>Rs. {{ number_format((float) $app->assessed_monthly_rent, 2) }}</strong> {{ __('a month') }}</dd>
                    @endif
                    @if ((float) $app->total_arrears > 0)
                        <dt>{{ __('Arrears') }}</dt>
                        <dd>
                            {{ __(':amount still to pay', ['amount' => 'Rs. ' . number_format((float) $app->arrears_balance, 2)]) }}
                        </dd>
                    @endif
                </dl>

                <div class="btn-row mt-4">
                    @if ($app->status === \App\Services\WorkflowService::DRAFT)
                        <a href="{{ route('apply.evidence', $app) }}" class="btn btn-primary btn-sm">
                            {{ __('Continue') }}
                        </a>
                    @else
                        <a href="{{ route('applications.show', $app) }}" class="btn btn-outline btn-sm">
                            {{ __('View') }}
                        </a>
                    @endif
                    <a href="{{ route('documents.index', $app) }}" class="btn btn-ghost btn-sm">{{ __('Documents') }}</a>
                    <a href="{{ route('fee.index', $app) }}" class="btn btn-ghost btn-sm">{{ __('Deposit') }}</a>
                    @if ((float) $app->total_arrears > 0)
                        <a href="{{ route('arrears.index', $app) }}" class="btn btn-ghost btn-sm">{{ __('Arrears') }}</a>
                    @endif
                </div>
            </div>
        </div>
    @endforeach
    @if ($requests->isNotEmpty())
        </div>
    </div>
    @endif

    <div class="btn-row mt-4">
        <a href="{{ route('apply.start') }}" class="btn btn-outline">
            @include('partials.icon', ['name' => 'plus']) {{ __('Apply for another property') }}
        </a>
    </div>
@endif

@endsection
