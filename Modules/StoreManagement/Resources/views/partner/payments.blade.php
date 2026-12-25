@extends('storemanagement::partner.layout')

@section('title', translate('Mobile Money'))

@section('content')
    @php($own = $brand->connected())
    <h1 class="fs-4 fw-bold mb-1">{{ translate('Mobile Money') }}</h1>
    <p class="text-muted mb-3" style="font-size:14px">
        {{ $own ? translate('Customers pay straight into your Fapshi account: food, goods and delivery. Each week E-Ride sends a statement of what you owe it for its riders.')
                : translate('Customers pay E-Ride, and E-Ride pays you out. Connect your own Fapshi account to receive the money directly.') }}
    </p>
    @if(session('fapshi_error'))<div class="alert alert-danger" role="alert">{{ session('fapshi_error') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger"><ul class="mb-0 ps-3">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
    @include('storemanagement::partner._money-notice')

    @if($isBranch)
        <div class="p-card p-3">{{ translate(key: 'Mobile Money is managed by the owner of {brand}.', replace: ['brand' => $brand->name]) }}</div>
    @else
        <div class="row g-3">
            <div class="col-lg-6">
                <div class="p-card p-3 mb-3">
                    <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                        <h2 class="fs-6 fw-bold m-0">{{ translate('Your Fapshi account') }}</h2>
                        @if($brand->fapshi_ok_at)
                            <span class="badge text-bg-success">{{ translate('Connected') }}</span>
                        @elseif($keys)
                            <span class="badge text-bg-warning">{{ translate('Not tested') }}</span>
                        @else
                            <span class="badge text-bg-secondary">{{ translate('Not connected') }}</span>
                        @endif
                    </div>
                    @if(!$enabled)
                        <p class="text-muted mb-0" style="font-size:14px">{{ translate('E-Ride has not opened this yet. Customers pay E-Ride, and E-Ride pays you out.') }}</p>
                    @else
                        <ol class="ps-3 text-muted" style="font-size:13px">
                            <li>{{ translate('In your Fapshi dashboard, open your service and copy its API user and API key.') }}</li>
                            <li>{{ translate('Set the webhook to the address below, with a secret of your choice, and paste the same secret here.') }}</li>
                            <li>{{ translate('Save, then Test the connection. Switch on when it says Connected.') }}</li>
                        </ol>
                        <form method="POST" action="{{ route('partner.payments.keys') }}" class="d-grid gap-2" autocomplete="off">@csrf
                            <label class="form-label mb-0" for="f-user" style="font-size:13px">{{ translate('API user') }}</label>
                            <input id="f-user" name="api_user" class="form-control" maxlength="120" required value="{{ old('api_user', $keys['api_user'] ?? '') }}">
                            <label class="form-label mb-0" for="f-key" style="font-size:13px">{{ translate('API key') }}</label>
                            <input id="f-key" name="api_key" type="password" class="form-control" maxlength="200" placeholder="{{ $keys ? translate('Saved. Leave empty to keep it.') : '' }}">
                            <label class="form-label mb-0" for="f-secret" style="font-size:13px">{{ translate('Webhook secret') }}</label>
                            <input id="f-secret" name="webhook_secret" type="password" class="form-control" maxlength="200" placeholder="{{ !empty($keys['webhook_secret']) ? translate('Saved. Leave empty to keep it.') : '' }}">
                            <label class="form-label mb-0" for="f-mode" style="font-size:13px">{{ translate('Mode') }}</label>
                            <select id="f-mode" name="mode" class="form-select">
                                <option value="live" @selected(($keys['mode'] ?? 'live') === 'live')>{{ translate('Live (real money)') }}</option>
                                <option value="test" @selected(($keys['mode'] ?? '') === 'test')>{{ translate('Test (sandbox)') }}</option>
                            </select>
                            <button type="submit" class="btn btn-dark" style="border-radius:6px">{{ translate('Save') }}</button>
                        </form>
                        @if($webhookUrl)
                            <div class="mt-3" style="font-size:13px">
                                <div class="fw-semibold">{{ translate('Webhook address for Fapshi') }}</div>
                                <div class="input-group input-group-sm mt-1">
                                    <input class="form-control" value="{{ $webhookUrl }}" readonly id="wh" aria-label="{{ translate('Webhook address for Fapshi') }}">
                                    <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('wh').value); window.partnerToast(@js(translate('Copied')))">{{ translate('Copy') }}</button>
                                </div>
                            </div>
                        @endif
                        @if($keys)
                            <form method="POST" action="{{ route('partner.payments.test') }}" class="mt-3">@csrf
                                <button type="submit" class="btn btn-outline-primary w-100" style="border-radius:6px">{{ translate('Test the connection') }}</button>
                            </form>
                        @endif
                        @if($brand->fapshi_ok_at)
                            <form method="POST" action="{{ route('partner.payments.toggle') }}" class="mt-3 d-flex align-items-center gap-2">@csrf
                                <input type="hidden" name="on" value="{{ $brand->own_payments ? 0 : 1 }}">
                                <div class="flex-grow-1" style="font-size:14px">
                                    <div class="fw-semibold">{{ translate('Customers pay my Fapshi') }}</div>
                                    <div class="text-muted" style="font-size:12px">{{ $brand->own_payments ? translate('On: from the next order, the money goes straight to you.') : translate('Off: customers pay E-Ride, and E-Ride pays you out.') }}</div>
                                </div>
                                <button type="submit" class="btn {{ $brand->own_payments ? 'btn-outline-danger' : 'btn-success' }}" style="border-radius:6px">{{ $brand->own_payments ? translate('Switch off') : translate('Switch on') }}</button>
                            </form>
                        @endif
                    @endif
                </div>
            </div>

            <div class="col-lg-6">
                <div class="p-card p-3 mb-3" id="owed">
                    <h2 class="fs-6 fw-bold mb-1">{{ translate('What you owe E-Ride now') }}</h2>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <div class="fs-3 fw-bold flex-grow-1">{{ getCurrencyFormat($owed['total']) }}</div>
                        @if($owed['total'] >= 1)
                            <form method="POST" action="{{ route('partner.payments.pay-now') }}" class="m-0">@csrf
                                <button type="submit" class="btn btn-primary" style="border-radius:6px">{{ $owed['due'] > 0 ? translate('Pay the oldest statement') : translate('Pay now') }}</button>
                            </form>
                        @endif
                    </div>
                    <div class="text-muted" style="font-size:13px">
                        {{ translate(key: 'Statements {due}, orders since {new}', replace: ['due' => getCurrencyFormat($owed['due']), 'new' => getCurrencyFormat($owed['unbilled'])]) }}@if($owed['credits'] > 0), {{ translate(key: 'less {amount} E-Ride owes you', replace: ['amount' => getCurrencyFormat($owed['credits'])]) }}@elseif($owed['credits'] < 0), {{ translate(key: 'plus {amount} of corrections', replace: ['amount' => getCurrencyFormat(-$owed['credits'])]) }}@endif.
                        @if($limit) {{ translate(key: 'Your limit is {amount}.', replace: ['amount' => getCurrencyFormat($limit)]) }}@endif
                    </div>
                </div>

                <div class="p-card p-3 mb-3">
                    <h2 class="fs-6 fw-bold mb-1">{{ translate('How the money is shared') }}</h2>
                    <ul class="ps-3 mb-0 text-muted" style="font-size:14px">
                        <li>{{ $percent > 0 ? translate(key: 'Food: yours, less {percent}% for E-Ride.', replace: ['percent' => $percent + 0]) : translate('Food: all yours. E-Ride takes no percentage.') }}</li>
                        <li>{{ translate('Delivery by an E-Ride rider: the fee goes to E-Ride, which pays the rider.') }}</li>
                        <li>{{ $rules['own_delivery_share_percent'] > 0 ? translate(key: 'Delivery by your own staff: yours, less {percent}% for E-Ride.', replace: ['percent' => $rules['own_delivery_share_percent'] + 0]) : translate('Delivery by your own staff: all yours.') }}</li>
                        <li>{{ $rules['fee_payer'] === 'customer' ? translate(key: 'Mobile Money fee ({percent}%): the customer pays it on top.', replace: ['percent' => $rules['fee_percent'] + 0]) : translate(key: 'Mobile Money fee ({percent}%): Fapshi takes it from what you receive.', replace: ['percent' => $rules['fee_percent'] + 0]) }}</li>
                    </ul>
                </div>

                <div class="p-card p-3 mb-3">
                    <h2 class="fs-6 fw-bold mb-1">{{ translate('E-Ride statements') }}</h2>
                    <p class="text-muted" style="font-size:13px">{{ translate(key: 'Every Monday: what you owe E-Ride for the orders of the past week paid into your account. You have {days} days to pay it.', replace: ['days' => $rules['statement_due_days']]) }}@if($rules['statement_from_balance']) {{ translate('When E-Ride holds enough of your money, it is taken from there.') }}@endif</p>
                    @forelse($statements as $st)
                        <div class="d-flex align-items-center gap-2 py-2 border-top" style="font-size:14px">
                            <div class="flex-grow-1">
                                <div class="fw-semibold">{{ $st->period_from->format('d M') }} – {{ $st->period_to->format('d M Y') }}</div>
                                <div class="text-muted" style="font-size:12px">
                                    {{ translate(key: '{n} orders', replace: ['n' => $st->orders_count]) }} · {{ translate('Delivery fees') }} {{ getCurrencyFormat($st->delivery_fees) }}@if($st->commission > 0) · {{ translate('E-Ride\'s part of the food') }} {{ getCurrencyFormat($st->commission) }}@endif @if($st->credits != 0) · {{ translate('Corrections') }} {{ getCurrencyFormat(-$st->credits) }}@endif @if($st->other > 0) · {{ translate('Other') }} {{ getCurrencyFormat($st->other) }}@endif
                                </div>
                            </div>
                            <div class="text-end">
                                <div class="fw-bold">{{ getCurrencyFormat($st->amount) }}</div>
                                @if($st->status === \Modules\StoreManagement\Entities\StoreStatement::PAID)
                                    <span class="badge text-bg-success">{{ translate('Paid') }}</span>
                                @else
                                    <form method="POST" action="{{ route('partner.payments.statement.pay', $st->id) }}" class="m-0">@csrf
                                        <button type="submit" class="btn btn-sm {{ $st->isLate() ? 'btn-danger' : 'btn-primary' }}" style="border-radius:6px">{{ translate('Pay by Mobile Money') }}</button>
                                    </form>
                                    <div class="text-muted" style="font-size:11px">{{ translate(key: 'Due {date}', replace: ['date' => $st->due_at->format('d M')]) }}</div>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="text-muted mb-0" style="font-size:14px">{{ translate('No statement yet.') }}</p>
                    @endforelse
                </div>

                @if($corrections->isNotEmpty())
                <div class="p-card p-3">
                    <h2 class="fs-6 fw-bold mb-1">{{ translate('Corrections') }}</h2>
                    @foreach($corrections as $a)
                        <div class="d-flex align-items-center gap-2 py-2 border-top" style="font-size:14px">
                            <div class="flex-grow-1"><div>{{ $a->label() }}{{ $a->order ? ' · #' . $a->order->ref_id : '' }}</div>
                                <div class="text-muted" style="font-size:12px">{{ $a->created_at->format('d M Y') }}{{ $a->note ? ' · ' . $a->note : '' }}</div></div>
                            <b class="{{ $a->amount < 0 ? 'text-danger' : 'text-success' }}" style="white-space:nowrap">{{ $a->amount > 0 ? '+' : '-' }} {{ getCurrencyFormat(abs($a->amount)) }}</b>
                        </div>
                    @endforeach
                </div>
                @endif
            </div>
        </div>
    @endif
@endsection
