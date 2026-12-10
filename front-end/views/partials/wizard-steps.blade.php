{{--
    The six heads of the requirements shown as six steps, so an applicant
    always knows where they are and how much is left.
--}}
<ol class="wizard-steps" aria-label="{{ __('Application steps') }}">
    @foreach ($steps as $n => $step)
        @php
            $state = $n < $currentStep ? 'is-done' : ($n === $currentStep ? 'is-current' : '');
        @endphp
        <li class="wizard-step {{ $state }}"
            @if ($n === $currentStep) aria-current="step" @endif>
            <span class="n">{{ $n < $currentStep ? '✓' : $n }}</span>
            <span class="t">{{ __($step['title'] ?? '') }}</span>
            <span class="h">{{ __($step['head'] ?? '') }}</span>
        </li>
    @endforeach
</ol>

@if (! empty($intake))
    <div class="alert alert-info">
        @include('partials.icon', ['name' => 'info'])
        <div>
            <p class="mb-0">
                @if ($intake->user_id === auth()->id())
                    {{ __('Your particulars (request :ref) are already with the district office. You are now filling in the rest yourself.', ['ref' => $intake->reference_no]) }}
                @else
                    {{ __('Completing request :ref for :name — :contact.', [
                        'ref' => $intake->reference_no,
                        'name' => $intake->applicant?->full_name,
                        'contact' => $intake->applicant?->contact,
                    ]) }}
                @endif
            </p>
        </div>
    </div>
@endif
