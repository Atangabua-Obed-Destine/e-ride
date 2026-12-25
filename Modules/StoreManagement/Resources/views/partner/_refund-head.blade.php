{{-- A refund as the partner reads it: which order, what the customer says, what E-Ride decided. $r, $R (class). --}}
@php($photos = \App\Lib\PrivateFiles::urls('store/refund', $r->photos) ?: [])
<div class="d-flex flex-wrap align-items-baseline gap-2">
    <b class="fs-5">#{{ $r->order?->ref_id }}</b>
    <span class="text-muted" style="font-size:13px">{{ $r->order?->paid_at?->format('d M, H:i') }}@if($r->store?->branch_name) · {{ $r->store->branch_name }}@endif · {{ $r->customer?->first_name }}</span>
    <span class="ms-auto fw-bold">{{ getCurrencyFormat($r->amount ?: $r->asked_amount) }}</span>
</div>
<div style="font-size:14px">{{ $r->order?->itemsSummary() }}</div>
<div class="fw-semibold mt-1">{{ $r->reason ? translate($R::REASONS[$r->reason] ?? $r->reason) : translate($R::SOURCES[$r->source] ?? $r->source) }}</div>
@if($r->asked_items)<div style="font-size:14px">{{ collect($r->asked_items)->map(fn($i) => $i['quantity'] . 'x ' . $i['name'])->implode(', ') }}</div>@endif
@if($r->comment)<div class="r-quote mt-1">"{{ $r->comment }}"</div>@endif
@if($photos)<div class="d-flex gap-2 flex-wrap mt-2">@foreach($photos as $p)<a href="{{ $p }}" target="_blank" rel="noopener"><img class="r-photo" src="{{ $p }}" alt="{{ translate('Photo of the customer') }}"></a>@endforeach</div>@endif
@if($r->store_words)<div class="r-quote mt-1">{{ translate('You said') }}: "{{ $r->store_words }}"</div>@endif
@if($r->decided_at)
    <div class="mt-1" style="font-size:14px">{{ translate('E-Ride decided') }}: {{ $r->status === $R::REFUSED ? translate('no refund') : translate(key: '{amount} back to the customer', replace: ['amount' => getCurrencyFormat($r->amount)]) }}@if($r->bearer), {{ translate(['store' => 'at your cost', 'rider' => 'the rider pays for it', 'eride' => 'E-Ride pays for it'][$r->bearer]) }}@endif.@if($r->note) "{{ $r->note }}"@endif</div>
@endif
