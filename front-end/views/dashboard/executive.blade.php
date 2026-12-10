@extends('layouts.app')

@section('title', __('Overview'))
@section('heading', __('Overview'))

@section('content')

@php
    $h = $headline;
    $p = $performance;
    $first = auth()->user()->greetingName();
    $short = function ($n) {
        $n = (float) $n;
        if ($n >= 10000000) return 'Rs. ' . number_format($n / 10000000, 2) . ' ' . __('cr');
        if ($n >= 100000)   return 'Rs. ' . number_format($n / 100000, 2) . ' ' . __('lac');
        return 'Rs. ' . number_format($n, 0);
    };
    $breachCount = ($breaches['assessment']->count() ?? 0) + ($breaches['approval']->count() ?? 0);

    $trend = [
        'labels' => $monthly->keys()->values(),
        'intake' => $monthly->values()->values(),
        'disposal' => $disposal->values()->values(),
        'intakeLabel' => __('Submitted'),
        'disposalLabel' => __('Regularized'),
    ];
    $attention = [
        'labels' => [__('Awaiting deposit'), __('Sub judice'), __('Objections'), __('Stays')],
        'values' => [
            (int) $h['pending_pay'],
            (int) $h['sub_judice'],
            (int) ($objections['open'] ?? 0),
            (int) ($litigation['stays'] ?? 0),
        ],
        'colors' => ['#E8891A', '#3B7DD4', '#C4680A', '#B3261E'],
        'centerLabel' => __('Flags'),
    ];
@endphp

<div class="page-head">
    <h1>{{ now()->hour < 12 ? __('Good morning') : (now()->hour < 17 ? __('Good afternoon') : __('Good evening')) }},
        {{ $first }}</h1>
    <p class="lede">
        {{ __(auth()->user()->primaryRole()?->name ?? '') }}
        @cannot('do', 'records.correct')
            &middot; <span class="badge badge-info">{{ __('View only') }}</span>
        @endcannot
    </p>
</div>

<div class="tiles">
    <div class="tile">
        <div class="tile-label">{{ __('Open cases') }}</div>
        <div class="tile-value">{{ number_format($h['open']) }}</div>
        <div class="tile-sub">{{ __(':total total · :rate% disposed', ['total' => number_format($h['all']), 'rate' => $h['disposal_rate']]) }}</div>
        @if (($waitingRequests ?? 0) > 0)
            <div class="tile-sub">{{ __('+ :count step-1 request(s) awaiting a call', ['count' => number_format($waitingRequests)]) }}</div>
        @endif
    </div>
    <div class="tile">
        <div class="tile-label">{{ __('Regularized') }}</div>
        <div class="tile-value">{{ number_format($h['regularized']) }}</div>
        <div class="tile-sub">{{ __(':amount / year secured', ['amount' => $short((float) $h['monthly_rent'] * 12)]) }}</div>
    </div>
    <div class="tile {{ $h['recovery_rate'] < 50 ? 'is-warn' : '' }}">
        <div class="tile-label">{{ __('Arrears recovery') }}</div>
        <div class="tile-value">{{ $h['recovery_rate'] }}%</div>
        <div class="tile-sub">{{ __(':amount outstanding', ['amount' => $short($h['outstanding'])]) }}</div>
    </div>
    <div class="tile {{ $breachCount > 0 ? 'is-danger' : 'is-gold' }}">
        <div class="tile-label">{{ __('SLA breaches') }}</div>
        <div class="tile-value">{{ number_format($breachCount) }}</div>
        <div class="tile-sub">{{ __('assessment + approval') }}</div>
    </div>
</div>

<div class="tabs" data-tabs="executive-home">
    <div class="tab-list" role="tablist" aria-label="{{ __('Overview') }}">
        <button type="button" role="tab" class="tab" id="tab-deadlines" aria-controls="panel-deadlines" aria-selected="true">
            {{ __('Deadlines') }}
            @if ($p['assessment_overdue'] + $p['approval_overdue'] > 0)
                <span class="badge badge-danger">{{ $p['assessment_overdue'] + $p['approval_overdue'] }}</span>
            @endif
        </button>
        <button type="button" role="tab" class="tab" id="tab-attention" aria-controls="panel-attention" aria-selected="false">
            {{ __('Needs attention') }}
        </button>
        <button type="button" role="tab" class="tab" id="tab-trend" aria-controls="panel-trend" aria-selected="false">
            {{ __('Intake vs disposal') }}
        </button>
    </div>

    <div class="tab-panel" role="tabpanel" id="panel-deadlines" aria-labelledby="tab-deadlines">
    <div class="card">
        <div class="card-head">
            <h3>{{ __('Deadline performance') }}</h3>
            @if ($p['assessment_overdue'] + $p['approval_overdue'] > 0)
                <span class="badge badge-danger">{{ __(':count overdue', ['count' => $p['assessment_overdue'] + $p['approval_overdue']]) }}</span>
            @else
                <span class="badge badge-good">{{ __('On time') }}</span>
            @endif
        </div>
        <div class="card-body">
            @foreach ([
                [__('Assessment (60 days)'), $p['assessment_ontime'], $p['assessment_overdue']],
                [__('Approval (1 month)'), $p['approval_ontime'], $p['approval_overdue']],
            ] as [$label, $pct, $over])
                <div class="mb-4 last:mb-0">
                    <div class="flex items-baseline justify-between gap-2">
                        <strong class="text-[.88rem]">{{ $label }}</strong>
                        <span class="tabular-nums text-[.88rem] font-semibold">{{ $pct }}%</span>
                    </div>
                    <div class="sla-bar mt-2">
                        <div class="sla-fill {{ $pct >= 90 ? '' : ($pct >= 70 ? 'is-warn' : 'is-danger') }}"
                             style="width:{{ $pct }}%"></div>
                    </div>
                    @if ($over > 0)
                        <div class="tile-sub text-danger-600">{{ __(':count past the limit', ['count' => number_format($over)]) }}</div>
                    @endif
                </div>
            @endforeach
            <p class="hint mb-0 mt-3">{{ __('Clause 10(i)(e) · Clause 3(ii)(d)') }}</p>
        </div>
        <div class="card-foot">
            <a href="{{ route('reports.glimpse') }}" class="btn btn-primary btn-sm">
                {{ __('Full glimpse') }} @include('partials.icon', ['name' => 'arrow-right'])
            </a>
        </div>
    </div>
    </div>

    <div class="tab-panel" role="tabpanel" id="panel-attention" aria-labelledby="tab-attention" hidden>
    <div class="card">
        <div class="card-head"><h3>{{ __('Needs attention') }}</h3></div>
        <div class="card-body chart-card-body">
            <div class="chart-frame is-md">
                <canvas data-etpb-chart="doughnut" data-etpb-source="exec-attention-data"
                        aria-label="{{ __('Items needing attention') }}"></canvas>
            </div>
            <script type="application/json" id="exec-attention-data">@json($attention)</script>
            <div class="btn-row mt-3">
                <a href="{{ route('reports.executive') }}" class="btn btn-outline btn-sm">{{ __('Consolidated report') }}</a>
            </div>
        </div>
    </div>
    </div>

    <div class="tab-panel" role="tabpanel" id="panel-trend" aria-labelledby="tab-trend" hidden>
    <div class="card">
        <div class="card-head"><h3>{{ __('Intake vs disposal (12 months)') }}</h3></div>
        <div class="card-body chart-card-body">
            <div class="chart-frame">
                <canvas data-etpb-chart="line-dual" data-etpb-source="exec-trend-data"
                        aria-label="{{ __('Monthly intake and regularization') }}"></canvas>
            </div>
            <script type="application/json" id="exec-trend-data">@json($trend)</script>
        </div>
    </div>
    </div>
</div>

@endsection
