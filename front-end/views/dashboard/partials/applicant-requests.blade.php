<div class="card">
    <div class="card-head">
        <h3>{{ __('Particulars sent to the office') }}</h3>
    </div>
    <div class="card-body tight">
        @foreach ($requests as $req)
            <div class="request-row">
                <div class="min-w-0">
                    <strong class="tabular-nums">{{ $req->reference_no }}</strong>
                    <span class="badge badge-{{ $req->statusTone() }}">{{ __($req->statusLabel()) }}</span>
                    <div class="faint text-[.8rem]">
                        {{ __($req->district?->name ?? '') }} &middot; {{ __('sent :time', ['time' => $req->created_at->diffForHumans()]) }}
                    </div>
                    @if ($req->isOpen())
                        <div class="muted text-[.82rem] mt-0.5">{{ __('An officer will call you. You do not need to send your particulars again.') }}</div>
                    @elseif ($req->closed_reason)
                        <div class="muted text-[.82rem] mt-0.5">{{ __('Closed:') }} {{ $req->closed_reason }}</div>
                    @endif
                </div>
                @if ($req->isOpen())
                    <a href="{{ route('apply.requests.resume', $req) }}" class="btn btn-outline btn-sm">
                        {{ __('Fill in the rest myself') }}
                    </a>
                @endif
            </div>
            @if (! $loop->last)<hr class="divider my-1">@endif
        @endforeach
    </div>
</div>
