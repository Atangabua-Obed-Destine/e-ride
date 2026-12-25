@extends('storemanagement::partner.layout')

@section('title', translate('Refunds'))

@push('head')
<style>
    .r-card { background: #fff; border: 1px solid var(--line); border-radius: 6px; padding: 14px; margin-bottom: 12px; }
    .r-card.is-todo { border-color: var(--red); }
    .r-card .btn, .r-card .form-control { border-radius: 6px; }
    .r-quote { background: #f4f4f6; border-radius: 6px; padding: 8px 10px; font-size: 14px; }
    .r-photo { width: 76px; height: 76px; object-fit: cover; border-radius: 6px; }
    .r-steps { font-size: 13px; color: var(--muted); }
    .r-h { font-size: 13px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); margin: 18px 0 8px; }
</style>
@endpush

@section('content')
    @php
        $R = \Modules\StoreManagement\Entities\StoreRefund::class;
        $head = fn($r) => view('storemanagement::partner._refund-head', ['r' => $r, 'R' => $R]);
    @endphp
    <h1 class="fs-4 fw-bold mb-1">{{ translate('Refunds') }}</h1>
    <p class="text-muted mb-2" style="font-size:14px">
        {{ translate(key: 'A customer who has a problem with an order asks for their money here. You have {hours} hours to answer. If you refuse or do not answer, E-Ride looks at what happened and decides.', replace: ['hours' => $settings['refund_answer_hours']]) }}
        @if($settings['refund_no_answer'] === 'accept'){{ translate('Without an answer in time, the refund is accepted.') }}@endif
    </p>
    @if($errors->any())<div class="alert alert-danger" role="alert"><ul class="mb-0 ps-3">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

    @if($ask->isEmpty() && $send->isEmpty())
        <div class="r-card text-muted">{{ translate('Nothing to do: no customer is waiting for you.') }}</div>
    @endif

    @if($ask->isNotEmpty())<h2 class="r-h">{{ translate('To answer') }} ({{ $ask->count() }})</h2>@endif
    @foreach($ask as $r)
        <div class="r-card is-todo">
            {{ $head($r) }}
            <div class="text-danger fw-semibold my-2" style="font-size:13px">{{ translate(key: 'Answer before {time}', replace: ['time' => $r->answer_by?->format('d M, H:i')]) }}</div>
            <form method="POST" action="{{ route('partner.refunds.answer', $r->id) }}" onsubmit='return confirm(@json(translate("Give this money back to the customer? It comes off what you earn on this order.")))'>@csrf
                <input type="hidden" name="agree" value="1">
                <button class="btn btn-success w-100">{{ translate(key: 'Yes, give {amount} back', replace: ['amount' => getCurrencyFormat($r->asked_amount)]) }}</button>
            </form>
            <details class="mt-2">
                <summary class="btn btn-outline-secondary w-100">{{ translate('No, or not all of it') }}</summary>
                <form method="POST" action="{{ route('partner.refunds.answer', $r->id) }}" class="d-grid gap-2 mt-2">@csrf
                    <input type="hidden" name="agree" value="0">
                    <label class="form-label mb-0" for="w-{{ $r->id }}" style="font-size:13px">{{ translate('Say why. E-Ride and the customer read it.') }}</label>
                    <textarea id="w-{{ $r->id }}" name="words" class="form-control" rows="3" maxlength="590" required></textarea>
                    <label class="form-label mb-0" for="o-{{ $r->id }}" style="font-size:13px">{{ translate('What you would give back, if you offer less') }}</label>
                    <input id="o-{{ $r->id }}" type="number" name="offer" class="form-control" min="0" max="{{ $r->asked_amount }}" step="any" placeholder="0">
                    <button class="btn btn-dark">{{ translate('Send my answer to E-Ride') }}</button>
                </form>
            </details>
        </div>
    @endforeach

    @if($send->isNotEmpty())<h2 class="r-h">{{ translate('Money to send') }} ({{ $send->count() }})</h2>@endif
    @foreach($send as $r)
        <div class="r-card is-todo">
            {{ $head($r) }}
            <div class="r-quote my-2">
                <div>{{ translate(key: 'Send {amount} from your Mobile Money to:', replace: ['amount' => getCurrencyFormat($r->amount)]) }}</div>
                <div class="fw-bold fs-5">{{ $r->phone }}</div>
                <div>{{ $r->phone_name }}</div>
                <div class="{{ $r->isLate() ? 'text-danger fw-semibold' : 'text-muted' }}" style="font-size:13px">{{ $r->isLate() ? translate('Late') . ': ' : '' }}{{ translate(key: 'before {time}', replace: ['time' => $r->send_by?->format('d M, H:i')]) }}</div>
            </div>
            @if($r->store_credit > 0)<div class="text-success mb-2" style="font-size:13px">{{ translate(key: 'E-Ride gives you {amount} back for it on your next statement.', replace: ['amount' => getCurrencyFormat($r->store_credit)]) }}</div>@endif
            <form method="POST" action="{{ route('partner.refunds.sent', $r->id) }}" class="d-flex flex-wrap gap-2">@csrf
                <input name="reference" class="form-control" style="flex:1 1 180px" minlength="4" maxlength="78" required placeholder="{{ translate('Reference in the SMS of your operator') }}" aria-label="{{ translate('Reference in the SMS of your operator') }}">
                <button class="btn btn-success">{{ translate('I sent it') }}</button>
            </form>
        </div>
    @endforeach

    @if($waiting->isNotEmpty())<h2 class="r-h">{{ translate('With E-Ride or the customer') }}</h2>@endif
    @foreach($waiting as $r)
        <div class="r-card">
            {{ $head($r) }}
            <div class="fw-semibold mt-2" style="font-size:14px">
                @switch($r->status)
                    @case($R::TO_DECIDE) {{ translate('E-Ride looks at what happened and decides.') }} @break
                    @case($R::DISPUTED) {{ translate('The customer says the money did not come. E-Ride checks the reference.') }} @break
                    @case($R::SENT) {{ translate(key: 'Sent on {date}, reference {ref}. The customer confirms.', replace: ['date' => $r->sent_at?->format('d M, H:i'), 'ref' => $r->sent_ref]) }} @break
                    @default {{ translate('E-Ride holds this money and sends it to the customer.') }}
                @endswitch
            </div>
        </div>
    @endforeach

    @if($past->isNotEmpty())<h2 class="r-h">{{ translate('Past') }}</h2>@endif
    @foreach($past as $r)
        <details class="r-card">
            <summary class="d-flex flex-wrap align-items-center gap-2">
                <b>#{{ $r->order?->ref_id }}</b>
                <span class="text-muted" style="font-size:13px">{{ $r->created_at->format('d M Y') }}</span>
                <span class="ms-auto fw-bold">{{ getCurrencyFormat($r->status === $R::DONE ? $r->amount : $r->asked_amount) }}</span>
                <span class="badge {{ $r->status === $R::DONE ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $r->label() }}</span>
            </summary>
            <div class="mt-2">{{ $head($r) }}</div>
            <div class="r-steps mt-2">
                @foreach($r->events as $e)
                    <div>{{ $e->created_at?->format('d M, H:i') }} · {{ translate(['customer' => 'The customer', 'store' => 'The store', 'eride' => 'E-Ride', 'system' => 'By itself'][$e->who] ?? $e->who) }}: {{ $e->label() }}{{ $e->amount ? ' · ' . getCurrencyFormat($e->amount) : '' }}</div>
                @endforeach
            </div>
        </details>
    @endforeach
    {{ $past->links() }}
@endsection
