@extends('layouts.app')

@section('title', __('Request sent'))
@section('heading', __('Request sent'))

@section('content')

@php $mine = $intake->user_id === auth()->id(); @endphp

<div class="container-narrow">
    <div class="card">
        <div class="card-body text-center py-10">
            <div class="brand-mark mx-auto mb-3">@include('partials.icon', ['name' => 'check'])</div>
            <h1 class="mb-1">
                {{ $mine ? __('Your particulars have been sent') : __('Request :ref', ['ref' => $intake->reference_no]) }}
            </h1>
            <p class="lede mb-4">
                {{ __('They are with the :district district office.', ['district' => __($intake->district?->name ?? '')]) }}
            </p>

            <p class="text-2xl font-bold text-pk-800 tabular-nums mb-2">{{ $intake->reference_no }}</p>
            <p class="mb-5">
                <span class="badge badge-{{ $intake->statusTone() }}">{{ __($intake->statusLabel()) }}</span>
            </p>

            @if ($intake->isOpen())
                <div class="text-start">
                    <h4>{{ __('What happens next') }}</h4>
                    <ol class="ps-5 text-[.92rem] muted">
                        <li>{{ __('An officer will call you on :contact.', ['contact' => $intake->applicant?->contact]) }}</li>
                        <li>{{ __('The officer fills in the property and possession details with you, and tells you which papers to bring.') }}</li>
                        <li>{{ __('Your application number is issued once the details are complete.') }}</li>
                    </ol>
                    <p class="hint">
                        {{ __('Keep this reference number — quote it when the office calls or when you visit.') }}
                    </p>
                </div>

                <div class="btn-row justify-center mt-4">
                    <a href="{{ route('dashboard') }}" class="btn btn-primary">{{ __('Done') }}</a>
                    <a href="{{ route('apply.requests.resume', $intake) }}" class="btn btn-outline">
                        {{ __('Fill in the rest myself') }} @include('partials.icon', ['name' => 'arrow-right'])
                    </a>
                </div>
            @elseif ($intake->status === \App\Models\IntakeRequest::CONVERTED && $intake->application)
                <div class="btn-row justify-center mt-4">
                    <a href="{{ route('applications.show', $intake->application) }}" class="btn btn-primary">
                        {{ __('Open application :no', ['no' => $intake->application->application_no]) }}
                    </a>
                </div>
            @else
                <div class="alert alert-warn text-start">
                    @include('partials.icon', ['name' => 'alert'])
                    <div><p class="mb-0">{{ __('This request was closed by the office.') }} {{ $intake->closed_reason }}</p></div>
                </div>
            @endif
        </div>
    </div>
</div>

@endsection
