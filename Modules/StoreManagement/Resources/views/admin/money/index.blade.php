@extends('adminmodule::layouts.master')

@section('title', translate('Food money'))

@section('content')
    @php
        $O = \Modules\StoreManagement\Entities\StoreOrder::class;
        $P = \Modules\StoreManagement\Entities\StorePayment::class;
        $heldWords = ['statement' => 'A statement is late', 'limit' => 'Owes more than its limit', 'refund' => 'A refund was not sent in time'];
        $checkWords = ['ok' => ['badge-success', 'Same at Fapshi'], 'mismatch' => ['badge-danger', 'Not the same at Fapshi'], 'missing' => ['badge-danger', 'Unknown at Fapshi'], 'unreachable' => ['badge-warning', 'Could not be checked']];
        $go = fn(array $change) => route('admin.store-money.index', array_filter($change + $link, fn($v) => $v !== ''));
    @endphp
    <div class="main-content">
        <div class="container-fluid">
            <h2 class="fs-22 mb-1">{{ translate('Food money') }}</h2>
            <p class="fs-12 text-muted mb-3" style="max-width: 760px">{{ translate('A customer pays once, food and delivery together, to the store or to E-Ride. Here is how much of it is with whom, what goes to the driver, what is E-Ride\'s, and what each store owes now.') }}</p>

            <form action="{{ route('admin.store-money.index') }}" method="GET" class="d-flex flex-wrap align-items-end gap-2 mb-3">
                <input type="hidden" name="tab" value="{{ $f['tab'] }}">
                <div><label class="fs-12" style="text-transform: none" for="m-from">{{ translate('Paid from') }}</label><input id="m-from" type="date" name="from" class="form-control" value="{{ $link['from'] }}"></div>
                <div><label class="fs-12" style="text-transform: none" for="m-to">{{ translate('Until') }}</label><input id="m-to" type="date" name="to" class="form-control" value="{{ $link['to'] }}"></div>
                <div style="min-width: 190px"><label class="fs-12" style="text-transform: none" for="m-store">{{ translate('Store') }}</label>
                    <select id="m-store" name="store" class="form-select">
                        <option value="">{{ translate('All_stores') }}</option>
                        @foreach($stores as $s)<option value="{{ $s->id }}" @selected($f['store'] === $s->id)>{{ $s->name }}</option>@endforeach
                    </select>
                </div>
                <button class="btn btn-primary">{{ translate('Show') }}</button>
                @can('store_edit')<a class="btn btn-outline-primary" href="{{ route('admin.store-money.export', array_filter($link, fn($v) => $v !== '')) }}"><i class="bi bi-download"></i> CSV</a>@endcan
            </form>

            <div class="row g-3 mb-3">
                @foreach([
                    ['Customers paid', $sum->paid, translate(key: '{stores} to stores, {eride} to E-Ride', replace: ['stores' => getCurrencyFormat($sum->with_stores), 'eride' => getCurrencyFormat($sum->with_eride)])],
                    ['The stores\' part', $sum->store_part, translate('Food, less refunds and E-Ride\'s part')],
                    ['The drivers\' part', $sum->driver_part, translate('Their delivery fares, less E-Ride\'s commission')],
                    ['E-Ride\'s part', $sum->eride_part, translate('Commission on deliveries and on the food, less what E-Ride covers')],
                    ['Given back to customers', $sum->refunded, translate(key: '{amount} still to be sent', replace: ['amount' => getCurrencyFormat($refundsWaiting)])],
                    ['Not final yet', $sum->going_on, translate('Orders on their way or waiting for a decision')],
                ] as [$label, $value, $hint])
                    <div class="col-xl-2 col-md-4 col-6"><div class="card h-100"><div class="card-body p-3">
                        <div class="fs-12 text-muted">{{ translate($label) }}</div>
                        <div class="fs-18 fw-bold">{{ getCurrencyFormat($value) }}</div>
                        <div class="fs-12 text-muted">{{ $hint }}</div>
                    </div></div></div>
                @endforeach
            </div>

            <ul class="nav nav--tabs p-1 rounded bg-white mb-3" role="tablist" style="width: fit-content">
                @foreach(['partners' => 'Stores', 'orders' => 'Orders', 'payments' => 'Payments at Fapshi'] as $key => $label)
                    <li class="nav-item"><a class="nav-link {{ $f['tab'] === $key ? 'active' : '' }}" href="{{ $go(['tab' => $key, 'only' => '']) }}">{{ translate($label) }}@if($key === 'payments' && $problems) ({{ $problems }})@endif</a></li>
                @endforeach
            </ul>

            <div class="card"><div class="card-body">
                <div class="table-responsive">
                @if($f['tab'] === 'partners')
                    <table class="table table-borderless align-middle">
                        <thead class="table-light"><tr>
                            <th>{{ translate('Store') }}</th><th>{{ translate('Customers pay') }}</th><th class="text-end">{{ translate('Orders') }}</th><th class="text-end">{{ translate('Customers paid') }}</th>
                            <th class="text-end">{{ translate('Its part') }}</th><th class="text-end">{{ translate('E-Ride\'s part') }}</th><th class="text-end">{{ translate('Given back') }}</th>
                            <th class="text-end">{{ translate('Owes E-Ride now') }}</th><th class="text-end">{{ translate('E-Ride holds for it') }}</th>
                        </tr></thead>
                        <tbody>
                        @forelse($partners as $p)
                            <tr onclick="location.href='{{ route('admin.store.payouts', $p->store) }}'" style="cursor:pointer">
                                <td><a class="fw-semibold" href="{{ route('admin.store.payouts', $p->store) }}">{{ $p->store->name }}</a>
                                    @if($p->percent > 0)<div class="fs-12 text-muted">{{ translate(key: 'E-Ride takes {percent}% of the food', replace: ['percent' => $p->percent + 0]) }}</div>@endif
                                    @foreach($p->held as $h)<div class="fs-12 text-danger">{{ translate($heldWords[$h]) }}</div>@endforeach
                                </td>
                                <td class="fs-12">{{ $p->store->takesOwnPayments() ? translate('Its own Fapshi') : ($p->store->connected() ? translate('E-Ride\'s Fapshi until it has settled') : translate('E-Ride\'s Fapshi')) }}</td>
                                <td class="text-end">{{ $p->sum->n }}</td>
                                <td class="text-end">{{ getCurrencyFormat($p->sum->paid) }}</td>
                                <td class="text-end">{{ getCurrencyFormat($p->sum->store_part) }}</td>
                                <td class="text-end">{{ getCurrencyFormat($p->sum->eride_part) }}</td>
                                <td class="text-end">{{ getCurrencyFormat($p->sum->refunded) }}</td>
                                <td class="text-end"><b class="{{ $p->owed['late'] > 0 ? 'text-danger' : '' }}">{{ getCurrencyFormat($p->owed['total']) }}</b>
                                    @if($p->limit && $p->owed['total'] > 0)<div class="fs-12 text-muted">{{ translate('of') }} {{ getCurrencyFormat($p->limit) }}</div>@endif</td>
                                <td class="text-end">{{ getCurrencyFormat($p->balance) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="text-center text-muted py-5">{{ translate('Nothing here.') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                    {{ $partners->links() }}
                @elseif($f['tab'] === 'orders')
                    <table class="table table-borderless align-middle">
                        <thead class="table-light"><tr>
                            <th>{{ translate('Order') }}</th><th>{{ translate('Store') }}</th><th>{{ translate('The money is with') }}</th><th class="text-end">{{ translate('Customer paid') }}</th>
                            <th class="text-end">{{ translate('The store') }}</th><th class="text-end">{{ translate('The driver') }}</th><th class="text-end">E-Ride</th><th class="text-end">{{ translate('Given back') }}</th>
                            <th class="text-end">{{ translate('Store owes E-Ride') }}</th><th>{{ translate('Where it stands') }}</th>
                        </tr></thead>
                        <tbody>
                        @forelse($orders as $o)
                            <tr>
                                <td><a class="fw-semibold" href="{{ route('admin.store-order.show', $o) }}">#{{ $o->ref_id }}</a><div class="fs-12 text-muted">{{ $o->paid_at?->format('d M, H:i') }}</div></td>
                                <td>{{ $o->store?->displayName() }}</td>
                                <td class="fs-12">{{ $o->paid_to === $O::PAID_TO_SHOP ? translate('The store') : 'E-Ride' }}
                                    @foreach($checks[$o->id] ?? [] as $c)@if($c->check_result)<div><span class="badge {{ $checkWords[$c->check_result][0] ?? '' }}">{{ translate($checkWords[$c->check_result][1] ?? $c->check_result) }}</span></div>@endif @endforeach
                                </td>
                                <td class="text-end">{{ getCurrencyFormat($o->total + $o->pay_fee) }}@if($o->pay_fee > 0)<div class="fs-12 text-muted">{{ translate('fee') }} {{ getCurrencyFormat($o->pay_fee) }}</div>@endif</td>
                                @if($o->settled_at)
                                    <td class="text-end">{{ getCurrencyFormat($o->partner_earning) }}</td><td class="text-end">{{ getCurrencyFormat($o->driver_part) }}</td><td class="text-end">{{ getCurrencyFormat($o->eride_part) }}</td>
                                @else
                                    <td colspan="3" class="text-center fs-12 text-muted">{{ $o->refunded_amount > 0 ? translate('Stopped: the money goes back') : translate('Not final yet') }}</td>
                                @endif
                                <td class="text-end">{{ $o->refunded_amount > 0 ? getCurrencyFormat($o->refunded_amount) : '' }}</td>
                                <td class="text-end">{{ $o->owed_to_eride > 0 ? getCurrencyFormat($o->owed_to_eride) : '' }}@if($o->owed_to_eride > 0)<div class="fs-12 text-muted">{{ $o->statement_id ? translate('On a statement') : translate('On the next statement') }}</div>@endif</td>
                                <td>@include('storemanagement::admin.orders._status', ['status' => $o->status])</td>
                            </tr>
                        @empty
                            <tr><td colspan="10" class="text-center text-muted py-5">{{ translate('No order was paid in these days.') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                    {{ $orders->links() }}
                @else
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                        <p class="fs-12 text-muted mb-0" style="max-width: 640px">{{ $settings['payment_check'] ? translate(key: 'Payments into the stores\' own Fapshi. Every night E-Ride reads those of the last {days} days again at Fapshi, and tells you when something is not the same.', replace: ['days' => $settings['payment_check_days']]) : translate('Payments into the stores\' own Fapshi. The nightly check is off in the settings; you can check one by one.') }}</p>
                        <a class="btn btn-sm {{ $f['only'] === 'problems' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ $go(['only' => $f['only'] === 'problems' ? '' : 'problems']) }}">{{ translate('Only problems') }} ({{ $problems }})</a>
                    </div>
                    <table class="table table-borderless align-middle">
                        <thead class="table-light"><tr>
                            <th>{{ translate('Payment') }}</th><th>{{ translate('Order') }}</th><th>{{ translate('Store') }}</th><th class="text-end">{{ translate('Amount') }}</th><th>{{ translate('Here') }}</th><th>{{ translate('At Fapshi') }}</th><th></th>
                        </tr></thead>
                        <tbody>
                        @forelse($payments as $p)
                            <tr>
                                <td><span class="fw-semibold">{{ $p->trans_id }}</span><div class="fs-12 text-muted">{{ $p->created_at->format('d M Y, H:i') }}{{ $p->medium ? ' · ' . $p->medium : '' }}{{ $p->environment !== 'live' ? ' · ' . translate('test mode') : '' }}</div></td>
                                <td>@if($p->order)<a href="{{ route('admin.store-order.show', $p->order) }}">#{{ $p->order->ref_id }}</a>@endif</td>
                                <td>{{ $p->store?->displayName() }}</td>
                                <td class="text-end">{{ getCurrencyFormat($p->amount) }}</td>
                                <td class="fs-12">{{ translate(['created' => 'Started', 'pending' => 'Waiting', 'successful' => 'Paid', 'failed' => 'Failed', 'expired' => 'Expired', 'mismatched' => 'Wrong amount'][$p->status] ?? $p->status) }}</td>
                                <td class="fs-12">@if($p->check_result)<span class="badge {{ $checkWords[$p->check_result][0] ?? '' }}">{{ translate($checkWords[$p->check_result][1] ?? $p->check_result) }}</span> <span class="text-muted">{{ $p->checked_at?->format('d M, H:i') }}</span>@if($p->check_note)<div class="text-muted">{{ $p->check_note }}</div>@endif @else<span class="text-muted">{{ translate('Not checked yet') }}</span>@endif</td>
                                <td class="text-end">@can('store_edit')<form method="POST" action="{{ route('admin.store-money.check', $p) }}">@csrf<button class="btn btn-sm btn-outline-primary">{{ translate('Check now') }}</button></form>@endcan</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center text-muted py-5">{{ $f['only'] === 'problems' ? translate('Every payment checked is the same at Fapshi.') : translate('No payment into a store\'s own Fapshi in these days.') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                    {{ $payments->links() }}
                @endif
                </div>
            </div></div>
        </div>
    </div>
@endsection
