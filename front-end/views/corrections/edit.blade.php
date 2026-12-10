@extends('layouts.app')

@section('title', __('Correct record'))
@section('heading', __('Correct record — :no', ['no' => $application->application_no]))

@section('content')

@php
    $ap = $application->applicant;
    $pr = $application->property;
    $po = $application->possession;
    $typeLabels = [
        'OPEN_PLOT' => __('Open Plot'),
        'RESIDENTIAL' => __('Residential'),
        'COMMERCIAL' => __('Commercial'),
        'RESIDENTIAL_CUM_COMMERCIAL' => __('Residential-cum-commercial'),
        'OTHER' => __('Others'),
    ];
    $errorTab = collect(['applicant', 'property', 'possession'])->first(fn ($g) => $errors->has($g . '.*'));
    $fieldLabels = [
        'full_name' => __('Name'), 'parentage_type' => __('Parentage'), 'parentage_name' => __('Parentage name'),
        'cnic' => __('CNIC'), 'contact' => __('Contact'), 'email' => __('Email'), 'postal_address' => __('Address'),
        'property_no' => __('Property no.'), 'sub_unit_no' => __('Sub-unit no.'), 'property_type' => __('Property type'),
        'usage_type' => __('Usage'), 'address' => __('Property address'), 'city' => __('City or town'),
        'khewat_no' => __('Khewat no.'), 'khatooni_no' => __('Khatooni no.'), 'khasra_no' => __('Khasra / Survey No.'),
        'survey_no' => __('Survey No.'), 'number_of_floors' => __('Number of floors'),
        'possession_description' => __('How possession began'), 'court_name' => __('Name of Court'),
        'judicial_reference' => __('Case reference'), 'judgment_gist' => __('Gist of Decision'),
    ];
@endphp

<div class="page-head">
    <h1>{{ __('Correct record') }}</h1>
    <p class="lede">
        {{ $application->application_no }} &mdash; {{ $ap?->full_name }}
    </p>
    <div class="inline-list mt-1">
        <a href="{{ route('applications.show', $application) }}" class="badge badge-neutral">&larr; {{ __('Case file') }}</a>
        <span class="badge badge-{{ $application->statusTone() }}">{{ __($application->statusLabel()) }}</span>
    </div>
</div>

<div class="alert alert-info">
    @include('partials.icon', ['name' => 'info'])
    <div>
        <p class="mb-0">
            {{ __('Only descriptive particulars can be corrected here. Dates, areas and amounts that decide eligibility, rent or arrears follow their own statutory process. Every correction is recorded in the audit log with the old value, the new value and your reason.') }}
        </p>
    </div>
</div>

<form method="POST" action="{{ route('corrections.update', $application) }}" novalidate>
    @csrf
    @method('PUT')

    <div class="tabs" data-tabs="correction">
        <div class="tab-list" role="tablist" aria-label="{{ __('Record') }}">
            <button type="button" role="tab" class="tab" id="tab-fix-applicant" aria-controls="panel-fix-applicant"
                    aria-selected="true" @if ($errorTab === 'applicant') data-force="1" @endif>{{ __('Applicant') }}</button>
            <button type="button" role="tab" class="tab" id="tab-fix-property" aria-controls="panel-fix-property"
                    aria-selected="false" @if ($errorTab === 'property') data-force="1" @endif>{{ __('Property') }}</button>
            @if ($po)
                <button type="button" role="tab" class="tab" id="tab-fix-possession" aria-controls="panel-fix-possession"
                        aria-selected="false" @if ($errorTab === 'possession') data-force="1" @endif>{{ __('Possession') }}</button>
            @endif
            <button type="button" role="tab" class="tab" id="tab-fix-history" aria-controls="panel-fix-history" aria-selected="false">
                {{ __('Correction history') }} <span class="badge badge-neutral">{{ $history->count() }}</span>
            </button>
        </div>

        {{-- ---------- Applicant ---------- --}}
        <div class="tab-panel" role="tabpanel" id="panel-fix-applicant" aria-labelledby="tab-fix-applicant">
            <div class="card">
                <div class="card-body">
                    <div class="grid-2">
                        <div class="field">
                            <label for="ap_full_name">{{ __('Name') }} <span class="req">*</span></label>
                            <input type="text" id="ap_full_name" name="applicant[full_name]" maxlength="150"
                                   class="input @error('applicant.full_name') is-invalid @enderror"
                                   value="{{ old('applicant.full_name', $ap?->full_name) }}">
                            @error('applicant.full_name')<p class="error-text">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="ap_cnic">{{ __('CNIC') }} <span class="req">*</span></label>
                            <input type="text" id="ap_cnic" name="applicant[cnic]" maxlength="13" inputmode="numeric"
                                   class="input @error('applicant.cnic') is-invalid @enderror"
                                   value="{{ old('applicant.cnic', $ap?->cnic) }}">
                            @error('applicant.cnic')<p class="error-text">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="ap_parentage_type">{{ __('Parentage') }}</label>
                            <select id="ap_parentage_type" name="applicant[parentage_type]" class="select">
                                <option value="FATHER" @selected(old('applicant.parentage_type', $ap?->parentage_type) === 'FATHER')>{{ __('son or daughter of') }}</option>
                                <option value="HUSBAND" @selected(old('applicant.parentage_type', $ap?->parentage_type) === 'HUSBAND')>{{ __('wife of') }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label for="ap_parentage_name">{{ __('Parentage name') }} <span class="req">*</span></label>
                            <input type="text" id="ap_parentage_name" name="applicant[parentage_name]" maxlength="150"
                                   class="input @error('applicant.parentage_name') is-invalid @enderror"
                                   value="{{ old('applicant.parentage_name', $ap?->parentage_name) }}">
                            @error('applicant.parentage_name')<p class="error-text">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="ap_contact">{{ __('Contact') }} <span class="req">*</span></label>
                            <input type="text" id="ap_contact" name="applicant[contact]" maxlength="20"
                                   class="input @error('applicant.contact') is-invalid @enderror"
                                   value="{{ old('applicant.contact', $ap?->contact) }}">
                            @error('applicant.contact')<p class="error-text">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="ap_email">{{ __('Email') }}</label>
                            <input type="email" id="ap_email" name="applicant[email]" maxlength="150"
                                   class="input @error('applicant.email') is-invalid @enderror"
                                   value="{{ old('applicant.email', $ap?->email) }}">
                            @error('applicant.email')<p class="error-text">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <div class="field">
                        <label for="ap_postal_address">{{ __('Address') }} <span class="req">*</span></label>
                        <textarea id="ap_postal_address" name="applicant[postal_address]" maxlength="500"
                                  class="textarea @error('applicant.postal_address') is-invalid @enderror">{{ old('applicant.postal_address', $ap?->postal_address) }}</textarea>
                        @error('applicant.postal_address')<p class="error-text">{{ $message }}</p>@enderror
                    </div>
                </div>
            </div>
        </div>

        {{-- ---------- Property ---------- --}}
        <div class="tab-panel" role="tabpanel" id="panel-fix-property" aria-labelledby="tab-fix-property" hidden>
            <div class="card">
                <div class="card-body">
                    <div class="grid-2">
                        @foreach (['property_no' => 60, 'sub_unit_no' => 60, 'city' => 120, 'khewat_no' => 40, 'khatooni_no' => 40, 'khasra_no' => 40, 'survey_no' => 60] as $f => $max)
                            <div class="field">
                                <label for="pr_{{ $f }}">{{ $fieldLabels[$f] }}</label>
                                <input type="text" id="pr_{{ $f }}" name="property[{{ $f }}]" maxlength="{{ $max }}"
                                       class="input @error('property.' . $f) is-invalid @enderror"
                                       value="{{ old('property.' . $f, $pr?->{$f}) }}">
                                @error('property.' . $f)<p class="error-text">{{ $message }}</p>@enderror
                            </div>
                        @endforeach
                        <div class="field">
                            <label for="pr_number_of_floors">{{ __('Number of floors') }}</label>
                            <input type="number" id="pr_number_of_floors" name="property[number_of_floors]" min="0" max="100"
                                   class="input @error('property.number_of_floors') is-invalid @enderror"
                                   value="{{ old('property.number_of_floors', $pr?->number_of_floors) }}">
                            @error('property.number_of_floors')<p class="error-text">{{ $message }}</p>@enderror
                        </div>
                        @foreach (['property_type' => __('Property type'), 'usage_type' => __('Usage')] as $f => $label)
                            <div class="field">
                                <label for="pr_{{ $f }}">{{ $label }}</label>
                                <select id="pr_{{ $f }}" name="property[{{ $f }}]" class="select">
                                    @foreach ($types as $t)
                                        <option value="{{ $t }}" @selected(old('property.' . $f, $pr?->{$f}) === $t)>{{ $typeLabels[$t] ?? $t }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endforeach
                    </div>
                    <div class="field">
                        <label for="pr_address">{{ __('Property address') }} <span class="req">*</span></label>
                        <textarea id="pr_address" name="property[address]" maxlength="500"
                                  class="textarea @error('property.address') is-invalid @enderror">{{ old('property.address', $pr?->address) }}</textarea>
                        @error('property.address')<p class="error-text">{{ $message }}</p>@enderror
                    </div>
                </div>
            </div>
        </div>

        {{-- ---------- Possession ---------- --}}
        @if ($po)
            <div class="tab-panel" role="tabpanel" id="panel-fix-possession" aria-labelledby="tab-fix-possession" hidden>
                <div class="card">
                    <div class="card-body">
                        <p class="hint mt-0">
                            {{ __('Date of possession: :date (not editable here).', ['date' => \Illuminate\Support\Carbon::parse($po->date_of_possession)->translatedFormat('d-m-Y')]) }}
                        </p>
                        <div class="grid-2">
                            <div class="field">
                                <label for="po_court_name">{{ __('Name of Court') }}</label>
                                <input type="text" id="po_court_name" name="possession[court_name]" maxlength="200" class="input"
                                       value="{{ old('possession.court_name', $po->court_name) }}">
                            </div>
                            <div class="field">
                                <label for="po_judicial_reference">{{ __('Case reference') }}</label>
                                <input type="text" id="po_judicial_reference" name="possession[judicial_reference]" maxlength="150" class="input"
                                       value="{{ old('possession.judicial_reference', $po->judicial_reference) }}">
                            </div>
                        </div>
                        <div class="field">
                            <label for="po_possession_description">{{ __('How possession began') }}</label>
                            <textarea id="po_possession_description" name="possession[possession_description]" maxlength="2000"
                                      class="textarea">{{ old('possession.possession_description', $po->possession_description) }}</textarea>
                        </div>
                        <div class="field">
                            <label for="po_judgment_gist">{{ __('Gist of Decision') }}</label>
                            <textarea id="po_judgment_gist" name="possession[judgment_gist]" maxlength="700"
                                      class="textarea @error('possession.judgment_gist') is-invalid @enderror">{{ old('possession.judgment_gist', $po->judgment_gist) }}</textarea>
                            @error('possession.judgment_gist')<p class="error-text">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </div>
            </div>
        @endif

        {{-- ---------- History ---------- --}}
        <div class="tab-panel" role="tabpanel" id="panel-fix-history" aria-labelledby="tab-fix-history" hidden>
            <div class="card">
                @if ($history->isEmpty())
                    <div class="empty">
                        @include('partials.icon', ['name' => 'empty'])
                        <p class="mb-0">{{ __('No corrections have been made to this record.') }}</p>
                    </div>
                @else
                    <div class="card-body">
                        <ul class="timeline">
                            @foreach ($history as $h)
                                @php
                                    $old = json_decode((string) $h->old_values, true) ?: [];
                                    $new = json_decode((string) $h->new_values, true) ?: [];
                                @endphp
                                <li class="is-done">
                                    <div class="t-title">{{ $h->description }}</div>
                                    <div class="t-meta">
                                        {{ \Illuminate\Support\Carbon::parse($h->created_at)->translatedFormat('d-m-Y H:i') }}
                                        &middot; {{ $h->user_name }}
                                    </div>
                                    @foreach ($new as $field => $value)
                                        <div class="t-meta">
                                            {{ $fieldLabels[$field] ?? $field }}:
                                            <span class="line-through">{{ $old[$field] ?? '—' }}</span>
                                            &rarr; <strong>{{ $value ?? '—' }}</strong>
                                        </div>
                                    @endforeach
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <div class="field mb-0">
                <label for="correction_reason">{{ __('Reason for the correction') }} <span class="req">*</span></label>
                <textarea id="correction_reason" name="correction_reason" maxlength="2000" required minlength="20"
                          class="textarea @error('correction_reason') is-invalid @enderror"
                          placeholder="{{ __('e.g. CNIC mistyped at intake; verified against the original CNIC card.') }}">{{ old('correction_reason') }}</textarea>
                @error('correction_reason')<p class="error-text">{{ $message }}</p>@enderror
            </div>
        </div>
        <div class="card-foot">
            <div class="btn-row">
                <button type="submit" class="btn btn-primary">
                    @include('partials.icon', ['name' => 'check']) {{ __('Save correction') }}
                </button>
                <a href="{{ route('applications.show', $application) }}" class="btn btn-ghost">{{ __('Cancel') }}</a>
            </div>
        </div>
    </div>
</form>

@endsection
