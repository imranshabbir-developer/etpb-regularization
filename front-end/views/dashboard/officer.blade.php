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

@endsection
