@extends('adminmodule::layouts.master')

@section('title', $store->name . ' · ' . translate('Payouts'))

@section('content')
    <div class="main-content">
        <div class="container-fluid" style="max-width: 980px">
            <div class="d-flex align-items-center gap-2 mb-3">
                <a href="{{ route('admin.store.index') }}" class="btn btn-light btn-sm"><i class="bi bi-arrow-left"></i></a>
                <h2 class="fs-22 mb-0">{{ $store->name }}</h2>
            </div>
            @include('storemanagement::admin.stores._tabs', ['active' => 'payouts'])

            <div class="row g-3 mb-3">
                <div class="col-md-4">
                    <div class="card h-100"><div class="card-body">
                        <div class="fs-12 text-muted">{{ translate('Owed_to_partner') }}</div>
                        <div class="fs-24 fw-bold {{ $balance > 0 ? 'text-primary' : '' }}">{{ getCurrencyFormat($balance) }}</div>
                        <div class="fs-12 text-muted">{{ translate('What it earned on orders paid to E-Ride, less refunds and payouts') }}</div>
                    </div></div>
                </div>
                <div class="col-md-4">
                    <div class="card h-100"><div class="card-body">
                        <div class="fs-12 text-muted">{{ translate('Delivered_orders') }}</div>
                        <div class="fs-24 fw-bold">{{ $deliveredCount }}</div>
                    </div></div>
                </div>
                <div class="col-md-4">
                    <div class="card h-100"><div class="card-body">
                        <div class="fs-12 text-muted">{{ translate('Pay_to') }}</div>
                        @if($store->payout_number)
                            <div class="fw-semibold">{{ ['mtn_momo' => 'MTN MoMo', 'orange_money' => 'Orange Money', 'bank' => translate('Bank'), 'cash' => translate('Cash')][$store->payout_method] ?? $store->payout_method }}</div>
                            <div>{{ $store->payout_number }}</div>
                            <div class="fs-12 text-muted">{{ $store->payout_name }}</div>
                        @else
                            <div class="text-muted fs-12">{{ translate('No_payout_details_yet') }}</div>
                        @endif
                    </div></div>
                </div>
            </div>

            {{-- Paid into the business's own Fapshi: status, weekly statements. --}}
            <div class="card mb-3"><div class="card-body">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                    <h5 class="mb-0">{{ translate('Own Mobile Money (Fapshi)') }}</h5>
                    @if($store->takesOwnPayments())
                        <span class="badge bg-success">{{ translate('Customers pay the business directly') }}{{ ($store->fapshiValues()['mode'] ?? '') === 'test' ? ' · ' . translate('test mode') : '' }}</span>
                    @elseif($store->connected())
                        <span class="badge bg-warning text-dark">{{ translate('Connected, but customers pay E-Ride until it has settled') }}</span>
                    @elseif($store->fapshi_ok_at)
                        <span class="badge bg-secondary">{{ translate('Connected, switched off') }}</span>
                    @else
                        <span class="badge bg-light text-dark">{{ translate('Not connected: E-Ride collects and pays out') }}</span>
                    @endif
                </div>
                @php($held = \Modules\StoreManagement\Lib\StoreMoney::heldFor($store))
                @if($held)
                    <div class="alert alert-warning py-2 mb-2 fs-14">
                        {{ collect($held)->map(fn($h) => translate(['statement' => 'A statement is late', 'limit' => 'Owes more than its limit', 'refund' => 'A refund was not sent in time'][$h]))->implode('. ') }}.
                        {{ translate(['fallback' => 'Its customers pay E-Ride until it has settled.', 'pause' => 'It takes no app orders until it has settled.', 'nothing' => 'Nothing is stopped (see the settings).'][\Modules\StoreManagement\Lib\StoreSettings::all()['late_action']]) }}
                    </div>
                @endif
                <div class="fs-14 mb-2">{{ translate('Owes E-Ride now') }}: <b>{{ getCurrencyFormat($owed['total']) }}</b>
                    <span class="fs-12 text-muted">({{ translate('statements') }} {{ getCurrencyFormat($owed['due']) }} + {{ translate('orders since') }} {{ getCurrencyFormat($owed['unbilled']) }}@if($owed['credits'] != 0) {{ $owed['credits'] > 0 ? '-' : '+' }} {{ translate('corrections') }} {{ getCurrencyFormat(abs($owed['credits'])) }}@endif)</span>
                    <a class="fs-12 ms-1" href="{{ route('admin.store-money.index', ['tab' => 'orders', 'store' => $store->id]) }}">{{ translate('Order by order') }}</a>
                </div>
                @can('store_edit')
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <form method="POST" action="{{ route('admin.store.own-payments.sandbox', $store) }}" onsubmit='return confirm(@json(translate("For demo stores only: customers will pay with pretend Mobile Money on E-Ride sandbox. Continue?")))'>@csrf
                            <button class="btn btn-sm btn-outline-secondary">{{ translate('Use the E-Ride Fapshi sandbox (demo)') }}</button>
                        </form>
                        @if($store->connected())
                            <form method="POST" action="{{ route('admin.store.own-payments.off', $store) }}">@csrf
                                <button class="btn btn-sm btn-outline-danger">{{ translate('Switch off') }}</button>
                            </form>
                        @endif
                    </div>
                @endcan
                <h6 class="fs-14 fw-semibold">{{ translate('Weekly statements') }}</h6>
                @forelse($statements as $st)
                    <div class="d-flex flex-wrap align-items-center gap-2 py-2 border-top fs-14">
                        <div class="flex-grow-1">
                            <div class="fw-semibold">{{ $st->period_from->format('d M') }} – {{ $st->period_to->format('d M Y') }} · {{ getCurrencyFormat($st->amount) }}</div>
                            <div class="fs-12 text-muted">{{ $st->orders_count }} {{ translate('orders') }} · {{ translate('Delivery fees') }} {{ getCurrencyFormat($st->delivery_fees) }}@if($st->commission > 0) · {{ translate('E-Ride\'s part of the food') }} {{ getCurrencyFormat($st->commission) }}@endif @if($st->other > 0) · {{ translate('Other') }} {{ getCurrencyFormat($st->other) }}@endif @if($st->credits != 0) · {{ translate('Corrections') }} {{ getCurrencyFormat(-$st->credits) }}@endif @if($st->early) · {{ translate('asked for by the store') }}@endif</div>
                        </div>
                        @if($st->status === \Modules\StoreManagement\Entities\StoreStatement::PAID)
                            <span class="badge bg-success">{{ translate('Paid') }}{{ $st->reference ? ' · ' . $st->reference : '' }}</span>
                        @else
                            <span class="badge {{ $st->isLate() ? 'bg-danger' : 'bg-warning text-dark' }}">{{ translate('Due') }} {{ $st->due_at->format('d M') }}</span>
                            @can('store_edit')
                                <form method="POST" action="{{ route('admin.store.statements.paid', [$store, $st->id]) }}" class="d-flex gap-1">@csrf
                                    <input name="reference" class="form-control form-control-sm" style="max-width:150px" required maxlength="110" placeholder="{{ translate('Reference') }}" aria-label="{{ translate('Reference') }}">
                                    <button class="btn btn-sm btn-outline-success">{{ translate('Mark paid') }}</button>
                                </form>
                            @endcan
                        @endif
                    </div>
                @empty
                    <p class="text-muted fs-14 mb-0">{{ translate('No statement yet. Statements are made every Monday for orders paid into the own Fapshi account of the business.') }}</p>
                @endforelse
            </div></div>

            @can('store_edit')
                <div class="row g-3 mb-3">
                    <div class="col-lg-6">
                        <div class="card h-100"><div class="card-body">
                            <h5 class="mb-1">{{ translate('Terms of this store') }}</h5>
                            <p class="fs-12 text-muted">{{ translate('Leave empty to follow the general settings.') }}</p>
                            <form action="{{ route('admin.store.money-terms', $store) }}" method="POST" class="row g-2">
                                @csrf
                                <div class="col-6">
                                    <label class="fs-12" for="t-pct">{{ translate('E-Ride\'s part of the food (%)') }}</label>
                                    <input id="t-pct" type="number" name="commission_pct" class="form-control" min="0" max="100" step="0.5" value="{{ $store->commission_pct }}" placeholder="{{ \Modules\StoreManagement\Lib\StoreSettings::all()['commission_percent'] }}">
                                </div>
                                <div class="col-6">
                                    <label class="fs-12" for="t-limit">{{ translate('The most it may owe (0: no limit)') }}</label>
                                    <input id="t-limit" type="number" name="owed_limit" class="form-control" min="0" step="any" value="{{ $store->owed_limit }}" placeholder="{{ (int)\Modules\StoreManagement\Lib\StoreSettings::all()['owed_limit'] }}">
                                </div>
                                <div class="col-12">
                                    <label class="d-flex align-items-center gap-2 fs-12" style="text-transform: none"><input type="checkbox" name="own_payments_exempt" value="1" @checked($store->own_payments_exempt)> {{ translate('May use E-Ride\'s Fapshi even when every store must have its own') }}</label>
                                </div>
                                <div class="col-12"><button class="btn btn-sm btn-primary">{{ translate('Save') }}</button></div>
                            </form>
                        </div></div>
                    </div>
                    <div class="col-lg-6">
                        <div class="card h-100"><div class="card-body">
                            <h5 class="mb-1">{{ translate('Correct the account') }}</h5>
                            <p class="fs-12 text-muted">{{ $store->connected() ? translate('Goes on the next weekly statement.') : translate('Goes with what E-Ride holds for this store.') }}</p>
                            <form action="{{ route('admin.store.adjustments.add', $store) }}" method="POST" class="row g-2">
                                @csrf
                                <div class="col-7">
                                    <label class="fs-12" for="j-side">{{ translate('Who owes whom') }}</label>
                                    <select id="j-side" name="side" class="form-select"><option value="eride_owes">{{ translate('E-Ride owes the store') }}</option><option value="store_owes">{{ translate('The store owes E-Ride') }}</option></select>
                                </div>
                                <div class="col-5"><label class="fs-12" for="j-amount">{{ translate('Amount') }}</label><input id="j-amount" type="number" name="amount" class="form-control" min="1" step="any" required></div>
                                <div class="col-12"><input type="text" name="note" class="form-control" maxlength="290" required placeholder="{{ translate('Why (the store reads it)') }}" aria-label="{{ translate('Why (the store reads it)') }}"></div>
                                <div class="col-12"><button class="btn btn-sm btn-primary">{{ translate('Add') }}</button></div>
                            </form>
                        </div></div>
                    </div>
                </div>
            @endcan

            @if($adjustments->isNotEmpty())
                <div class="card mb-3"><div class="card-body">
                    <h5 class="mb-2">{{ translate('Corrections') }}</h5>
                    @foreach($adjustments as $a)
                        <div class="d-flex flex-wrap align-items-center gap-2 py-2 border-top fs-14">
                            <div class="flex-grow-1" style="min-width: 220px; flex-basis: 0">
                                <div>{{ $a->label() }}@if($a->order) · <a href="{{ route('admin.store-order.show', $a->order) }}">#{{ $a->order->ref_id }}</a>@endif</div>
                                <div class="fs-12 text-muted">{{ $a->created_at->format('d M Y') }}{{ $a->author ? ' · ' . $a->author->first_name : '' }}{{ $a->note ? ' · ' . $a->note : '' }}</div>
                            </div>
                            <b class="{{ $a->amount < 0 ? 'text-danger' : 'text-success' }}">{{ $a->amount > 0 ? '+' : '-' }} {{ getCurrencyFormat(abs($a->amount)) }}</b>
                            @if($a->settled_in === 'statement')<span class="badge bg-light text-dark">{{ translate('On a statement') }}</span>
                            @elseif($a->settled_in === 'balance')<span class="badge bg-light text-dark">{{ translate('With the payouts') }}</span>
                            @else
                                <span class="badge bg-warning text-dark">{{ translate('On the next statement') }}</span>
                                @can('store_edit')<form method="POST" action="{{ route('admin.store.adjustments.to-balance', [$store, $a->id]) }}">@csrf<button class="btn btn-sm btn-outline-primary">{{ translate('Put it with the payouts') }}</button></form>@endcan
                            @endif
                        </div>
                    @endforeach
                </div></div>
            @endif

            @can('store_edit')
                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="mb-1">{{ translate('Record_a_payout') }}</h5>
                        <p class="fs-12 text-muted">{{ translate('Send the money first (MoMo, bank or cash), then record it here so both sides see the same balance.') }}</p>
                        <form action="{{ route('admin.store.payouts.record', $store) }}" method="POST" class="row g-2 align-items-end" onsubmit='return confirm(@json(translate("Record this payout? It reduces what E-Ride owes the partner.")))'>
                            @csrf
                            <div class="col-sm-3">
                                <label class="form-label">{{ translate('Amount') }} *</label>
                                <input type="number" name="amount" class="form-control" required min="1" step="1" value="{{ $balance > 0 ? round($balance) : '' }}">
                            </div>
                            <div class="col-sm-3">
                                <label class="form-label">{{ translate('Method') }}</label>
                                <input type="text" name="method" class="form-control" maxlength="30" value="{{ ['mtn_momo' => 'MTN MoMo', 'orange_money' => 'Orange Money'][$store->payout_method] ?? '' }}">
                            </div>
                            <div class="col-sm-3">
                                <label class="form-label">{{ translate('Reference') }}</label>
                                <input type="text" name="reference" class="form-control" maxlength="100" placeholder="{{ translate('Transaction_ID') }}">
                            </div>
                            <div class="col-sm-3">
                                <button type="submit" class="btn btn-primary w-100">{{ translate('Record') }}</button>
                            </div>
                        </form>
                    </div>
                </div>
            @endcan

            <div class="card">
                <div class="card-body">
                    <h5 class="mb-3">{{ translate('Payout_history') }}</h5>
                    <div class="table-responsive">
                        <table class="table table-borderless align-middle">
                            <thead class="table-light"><tr>
                                <th>{{ translate('Date') }}</th><th>{{ translate('Amount') }}</th><th>{{ translate('Method') }}</th><th>{{ translate('Reference') }}</th><th>{{ translate('By') }}</th>
                            </tr></thead>
                            <tbody>
                            @forelse($payouts as $payout)
                                <tr>
                                    <td>{{ $payout->created_at->format('d M Y, H:i') }}</td>
                                    <td class="fw-semibold">{{ getCurrencyFormat($payout->amount) }}</td>
                                    <td>{{ $payout->method }}</td>
                                    <td>{{ $payout->reference }}</td>
                                    <td class="fs-12">{{ $payout->author?->first_name }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-center text-muted py-4">{{ translate('No payouts yet.') }}</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                    {!! $payouts->links() !!}
                </div>
            </div>
        </div>
    </div>
@endsection
