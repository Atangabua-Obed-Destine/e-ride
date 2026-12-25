{{-- Whose money is whose in this order. $order, $payments (into the store's own Fapshi), $statement. --}}
@php($shop = $order->paid_to === \Modules\StoreManagement\Entities\StoreOrder::PAID_TO_SHOP)
<div class="card mb-3"><div class="card-body">
    <h5 class="mb-3">{{ translate('Whose money is whose') }}</h5>
    <div class="d-flex flex-column gap-1 fs-14">
        <div class="d-flex justify-content-between"><span>{{ translate('The customer paid') }}</span><b>{{ getCurrencyFormat($order->total + $order->pay_fee) }}</b></div>
        @if($order->pay_fee > 0)<div class="d-flex justify-content-between fs-12 text-muted"><span>{{ translate('of which the Mobile Money fee') }}</span><span>{{ getCurrencyFormat($order->pay_fee) }}</span></div>@endif
        <div class="d-flex justify-content-between"><span>{{ translate('The money is with') }}</span><b>{{ $shop ? translate('The store (its own Fapshi)') : 'E-Ride' }}</b></div>
        @if($order->eride_received > 0)<div class="d-flex justify-content-between fs-12 text-muted"><span>{{ translate('Delivery fee paid to E-Ride') }}</span><span>{{ getCurrencyFormat($order->eride_received) }}</span></div>@endif
        <hr class="my-2">
        @if($order->settled_at)
            <div class="d-flex justify-content-between"><span>{{ translate('The store') }}</span><b>{{ getCurrencyFormat($order->partner_earning) }}</b></div>
            <div class="d-flex justify-content-between"><span>{{ translate('The driver') }}</span><b>{{ getCurrencyFormat($order->driver_part) }}</b></div>
            <div class="d-flex justify-content-between"><span>E-Ride</span><b>{{ getCurrencyFormat($order->eride_part) }}</b></div>
            @if($order->commission > 0)<div class="d-flex justify-content-between fs-12 text-muted"><span>{{ translate(key: 'of which {percent}% of the food', replace: ['percent' => $order->commission_pct + 0]) }}</span><span>{{ getCurrencyFormat($order->commission) }}</span></div>@endif
            @if($order->reseller_commission > 0)<div class="d-flex justify-content-between"><span>{{ translate('The reseller') }}</span><b>{{ getCurrencyFormat($order->reseller_commission) }}</b></div>@endif
        @elseif($order->refunded_amount <= 0)
            <div class="fs-12 text-muted">{{ translate('Shared when the order is delivered.') }}</div>
        @endif
        @if($order->refunded_amount > 0)<div class="d-flex justify-content-between text-danger"><span>{{ translate('Given back to the customer') }}</span><b>{{ getCurrencyFormat($order->refunded_amount) }}</b></div>@endif
        @if($order->owed_to_eride > 0)
            <hr class="my-2">
            <div class="d-flex justify-content-between"><span>{{ translate('The store owes E-Ride') }}</span><b>{{ getCurrencyFormat($order->owed_to_eride) }}</b></div>
            <div class="fs-12 text-muted">{{ $statement ? translate(key: 'On the statement of {from} to {to}', replace: ['from' => $statement->period_from->format('d M'), 'to' => $statement->period_to->format('d M')]) . ' · ' . ($statement->status === \Modules\StoreManagement\Entities\StoreStatement::PAID ? translate('Paid') : translate('Not paid yet')) : translate('On the next statement') }}</div>
        @endif
        @foreach($payments as $p)
            <div class="border-top pt-2 mt-1 fs-12">
                <div class="d-flex justify-content-between gap-2"><span>Fapshi {{ $p->trans_id ?: translate('not started') }}</span><span>{{ getCurrencyFormat($p->amount) }} · {{ translate(['created' => 'Started', 'pending' => 'Waiting', 'successful' => 'Paid', 'failed' => 'Failed', 'expired' => 'Expired', 'mismatched' => 'Wrong amount'][$p->status] ?? $p->status) }}</span></div>
                @if($p->check_result)<div class="{{ in_array($p->check_result, ['mismatch', 'missing'], true) ? 'text-danger' : 'text-muted' }}">{{ translate(['ok' => 'Same at Fapshi', 'mismatch' => 'Not the same at Fapshi', 'missing' => 'Unknown at Fapshi', 'unreachable' => 'Could not be checked'][$p->check_result] ?? $p->check_result) }}, {{ $p->checked_at?->format('d M, H:i') }}{{ $p->check_note ? ' · ' . $p->check_note : '' }}</div>@endif
                @if($p->trans_id)@can('store_edit')<form method="POST" action="{{ route('admin.store-money.check', $p) }}" class="mt-1">@csrf<button class="btn btn-sm btn-outline-primary">{{ translate('Check now') }}</button></form>@endcan @endif
            </div>
        @endforeach
    </div>
</div></div>
