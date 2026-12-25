{{-- One refund: what happened, who said what, and what staff can do now. $r, $refunds (the service), $withOrder. --}}
@php
    $S = \Modules\StoreManagement\Entities\StoreRefund::class;
    $O = \Modules\StoreManagement\Entities\StoreOrder::class;
    $o = $r->order;
    $money = \Modules\StoreManagement\Lib\StoreSettings::all();
    $h = $refunds->history($r);
    $photos = \App\Lib\PrivateFiles::urls('store/refund', $r->photos) ?: [];
    $decidable = $o && in_array($r->status, [$S::ASKED, $S::TO_DECIDE], true);
    $most = $decidable ? $refunds->refundable($o) : 0;
    $driver = $r->driver ?? $o?->trip?->driver;
    $who = ['customer' => 'The customer', 'store' => 'The store', 'eride' => 'E-Ride', 'system' => 'By itself'];
@endphp
<div class="card mb-3" id="refund-{{ $r->id }}">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
            <div>
                <div class="fs-16 fw-semibold">{{ getCurrencyFormat($r->amount ?: $r->asked_amount) }} · {{ $r->reason ? translate($S::REASONS[$r->reason] ?? $r->reason) : translate($S::SOURCES[$r->source] ?? $r->source) }}</div>
                <div class="fs-12 text-muted">
                    @if($withOrder && $o)<a href="{{ route('admin.store-order.show', $o) }}">{{ translate('Order') }} #{{ $o->ref_id }}</a> · {{ $r->store?->displayName() }} · @endif
                    {{ $r->created_at->format('d M Y, H:i') }}
                </div>
            </div>
            <div class="d-flex flex-wrap gap-1 align-items-start">
                <span class="badge {{ $r->badge() }}">{{ $r->isLate() ? translate('Late') : $r->label() }}</span>
                @if($r->status === $S::ASKED)<span class="badge badge-info">{{ translate('Answer before') }} {{ $r->answer_by?->format('d M, H:i') }}</span>@endif
                @if($r->status === $S::TO_SEND)<span class="badge badge-info">{{ $r->sender === $S::BY_STORE ? translate('The store sends it') : translate('E-Ride sends it') }} · {{ $r->send_by?->format('d M, H:i') }}</span>@endif
            </div>
        </div>

        <div class="row g-3">
            <div class="col-lg-4">
                <h6 class="mb-2">{{ translate('What happened') }}</h6>
                <div class="d-flex flex-column gap-1 fs-12">
                    @if($r->comment)<div class="bg-light rounded p-2">"{{ $r->comment }}"</div>@endif
                    @if($r->asked_items)
                        <div>{{ translate('Asked for') }}: {{ collect($r->asked_items)->map(fn($i) => $i['quantity'] . 'x ' . $i['name'])->implode(', ') }} ({{ getCurrencyFormat($r->asked_amount) }})</div>
                    @endif
                    @if($photos)
                        <div class="d-flex flex-wrap gap-2 my-1">@foreach($photos as $p)<a href="{{ $p }}" target="_blank" rel="noopener"><img src="{{ $p }}" alt="{{ translate('Photo of the customer') }}" style="width:72px;height:72px;object-fit:cover;border-radius:6px"></a>@endforeach</div>
                    @endif
                    @if($r->store_words)<div class="bg-light rounded p-2"><span class="fw-semibold">{{ translate('The store') }}:</span> "{{ $r->store_words }}"@if($r->store_offer) {{ translate('Offers') }} {{ getCurrencyFormat($r->store_offer) }}.@endif</div>@endif
                    @if($r->store_answer === 'none')<div class="text-danger">{{ translate('The store did not answer in time') }}</div>@endif
                    @if($r->not_received_words)<div class="bg-light rounded p-2"><span class="fw-semibold">{{ translate('Did not arrive') }}:</span> "{{ $r->not_received_words }}"</div>@endif
                    @if($o && $withOrder)
                        @foreach([
                            ['Paid', $o->paid_at?->format('d M, H:i')],
                            ['Accepted', $o->accepted_at ? $o->accepted_at->format('H:i') . ($o->prep_minutes ? ' (' . $o->prep_minutes . ' min)' : '') : null],
                            ['Ready', $o->ready_at?->format('H:i')],
                            ['Rider had it', $o->picked_up_at?->format('H:i')],
                            ['Delivered', $o->delivered_at?->format('d M, H:i')],
                            ['Stopped', $o->cancelled_at?->format('d M, H:i')],
                            ['Reason written', $o->cancel_reason],
                        ] as [$label, $value])
                            @if($value)<div class="d-flex justify-content-between gap-3"><span class="text-muted">{{ translate($label) }}</span><span class="fw-semibold text-end">{{ $value }}</span></div>@endif
                        @endforeach
                        <div class="d-flex justify-content-between gap-3"><span class="text-muted">{{ translate('Food') }} + {{ translate('Delivery') }}</span><span class="fw-semibold">{{ getCurrencyFormat($o->items_subtotal) }} + {{ getCurrencyFormat($o->delivery_fee) }}</span></div>
                        <div class="d-flex justify-content-between gap-3"><span class="text-muted">{{ translate('The money is with') }}</span><span class="fw-semibold">{{ $o->paid_to === $O::PAID_TO_SHOP ? translate('The store') : 'E-Ride' }}</span></div>
                    @endif
                </div>
            </div>

            <div class="col-lg-4">
                <h6 class="mb-2">{{ translate('The people') }}</h6>
                <div class="fs-12">
                    <div class="fw-semibold">{{ trim($r->customer?->first_name . ' ' . $r->customer?->last_name) }} · {{ $r->customer?->phone }}</div>
                    <div class="text-muted">{{ translate(key: '{orders} orders received. Last 90 days: asked {asked} other times, given back {given}.', replace: ['orders' => $h['customer_orders'], 'asked' => $h['customer_asked'], 'given' => $h['customer_given']]) }}</div>
                    <div class="fw-semibold mt-2">{{ $r->store?->displayName() }} · {{ $r->store?->phone }}</div>
                    <div class="text-muted">{{ translate(key: 'Last 90 days: {all} other refunds, {fault} at its cost.', replace: ['all' => $h['store_refunds'], 'fault' => $h['store_at_fault']]) }}</div>
                    @if($driver)
                        <div class="fw-semibold mt-2"><a href="{{ route('admin.driver.show', ['id' => $driver->id]) }}">{{ trim($driver->first_name . ' ' . $driver->last_name) }}</a> · {{ $driver->phone }}</div>
                        <div class="text-muted">{{ translate(key: 'The rider. Last 90 days: {n} other refunds at their cost.', replace: ['n' => $h['driver_at_fault']]) }}</div>
                    @endif
                    <div class="bg-light rounded p-2 mt-2">{{ translate('Send to') }}: <b>{{ $r->phone }}</b> · {{ $r->phone_name }}@if($r->sent_ref && $r->sent_ref !== 'wallet')<br>{{ translate('Reference') }}: <b>{{ $r->sent_ref }}</b>, {{ $r->sent_at?->format('d M, H:i') }}@endif</div>
                </div>
            </div>

            <div class="col-lg-4">
                <h6 class="mb-2">{{ translate('The decision of E-Ride') }}</h6>
                @if($r->bearer || $r->decided_at)
                    <div class="d-flex flex-column gap-1 fs-12 mb-2">
                        @if($r->bearer)
                            <div class="d-flex justify-content-between"><span>{{ translate('Back to the customer') }}</span><span class="fw-semibold">{{ getCurrencyFormat($r->amount) }}</span></div>
                            <div class="d-flex justify-content-between"><span>{{ translate('Who pays for it') }}</span><span class="fw-semibold">{{ translate($S::BEARERS[$r->bearer] ?? $r->bearer) }}</span></div>
                            @if($r->store_credit > 0)<div class="d-flex justify-content-between"><span>{{ translate('Given back to the store') }}</span><span class="fw-semibold">{{ getCurrencyFormat($r->store_credit) }}</span></div>@endif
                            @if($r->driver_charge > 0)<div class="d-flex justify-content-between"><span>{{ translate('Taken from the rider') }}</span><span class="fw-semibold">{{ getCurrencyFormat($r->driver_charge) }}</span></div>@endif
                        @endif
                        @if($r->note)<div class="text-muted">"{{ $r->note }}"</div>@endif
                        @if($r->decider)<div class="text-muted">{{ $r->decider->first_name }}, {{ $r->decided_at?->format('d M Y, H:i') }}</div>@endif
                    </div>
                @endif
                @can('store_edit')
                    @if($decidable)
                        @if($r->status === $S::ASKED)<p class="fs-12 text-muted mb-2">{{ translate('The store has not answered yet. You can wait for it, or decide now.') }}</p>@endif
                        @php
                            $first = (float)($r->store_offer ?: min($r->asked_amount, $most));
                            $guess = in_array($r->reason, $S::DELIVERY_REASONS, true) && $o->trip?->driver_id ? $S::BY_RIDER : ($r->source === $S::CUSTOMER ? $S::BY_STORE : '');
                        @endphp
                        <form action="{{ route('admin.store-refund.decide', $r) }}" method="POST" class="refund-decision" data-items="{{ (float)$o->items_subtotal }}" data-fee="{{ (float)$o->delivery_fee }}"
                              data-moved="{{ in_array($o->status, [$O::DELIVERED, $O::DELIVERY_FAILED, $O::PICKED_UP], true) ? 1 : 0 }}" data-failed="{{ $o->status === $O::DELIVERY_FAILED ? 1 : 0 }}"
                              data-fee-on-store="{{ $money['failed_fee_on_store'] ? 1 : 0 }}" data-rider-percent="{{ $money['refund_rider_percent'] }}">
                            @csrf @method('PUT')
                            <div class="d-flex flex-wrap gap-1 mb-2">
                                <button type="button" class="btn btn-sm btn-outline-primary" data-amount="{{ round($most) }}">{{ translate('All of it') }} {{ getCurrencyFormat($most) }}</button>
                                @if($o->items_subtotal < $most)<button type="button" class="btn btn-sm btn-outline-primary" data-amount="{{ round($o->items_subtotal) }}">{{ translate('The food') }}</button>@endif
                                @if($r->asked_amount < $most && $r->asked_amount != $o->items_subtotal)<button type="button" class="btn btn-sm btn-outline-primary" data-amount="{{ round($r->asked_amount) }}">{{ translate('As asked') }}</button>@endif
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-amount="0">{{ translate('Nothing') }}</button>
                            </div>
                            <label class="fs-12" style="text-transform: none" for="a-{{ $r->id }}">{{ translate('Back to the customer') }}</label>
                            <input id="a-{{ $r->id }}" type="number" name="amount" class="form-control form-control-sm mb-2" min="0" max="{{ $most }}" step="any" required value="{{ round($first) }}">
                            <div class="refund-who">
                                <label class="fs-12" style="text-transform: none" for="b-{{ $r->id }}">{{ translate('Who pays for it') }}</label>
                                <select id="b-{{ $r->id }}" name="bearer" class="form-select form-select-sm mb-2">
                                    <option value="">{{ translate('Choose') }}</option>
                                    @foreach($S::BEARERS as $key => $label)
                                        @continue($key === $S::BY_RIDER && !$o->trip?->driver_id)
                                        <option value="{{ $key }}" @selected($guess === $key)>{{ translate($label) }}</option>
                                    @endforeach
                                </select>
                                <div class="row g-2 mb-2">
                                    <div class="col-6 refund-credit"><label class="fs-12" style="text-transform: none" for="c-{{ $r->id }}">{{ translate('Given back to the store') }}</label><input id="c-{{ $r->id }}" type="number" name="credit" min="0" step="any" class="form-control form-control-sm"></div>
                                    <div class="col-6 refund-charge"><label class="fs-12" style="text-transform: none" for="d-{{ $r->id }}">{{ translate('Taken from the rider') }}</label><input id="d-{{ $r->id }}" type="number" name="charge" min="0" step="any" class="form-control form-control-sm"></div>
                                </div>
                            </div>
                            <label class="fs-12" style="text-transform: none" for="n-{{ $r->id }}">{{ translate('What the customer is told (needed when you refuse)') }}</label>
                            <textarea id="n-{{ $r->id }}" name="note" rows="2" maxlength="590" class="form-control form-control-sm fs-12 mb-2"></textarea>
                            <button class="btn btn-sm btn-primary">{{ translate('Decide') }}</button>
                        </form>
                    @elseif($r->status === $S::TO_SEND && $r->sender === $S::BY_ERIDE)
                        <form action="{{ route('admin.store-refund.sent', $r) }}" method="POST">
                            @csrf
                            <p class="fs-12 text-muted mb-2">{{ translate(key: 'Send {amount} by Mobile Money to {phone}, then write the reference.', replace: ['amount' => getCurrencyFormat($r->amount), 'phone' => $r->phone]) }}</p>
                            <div class="d-flex gap-2">
                                <input name="reference" class="form-control form-control-sm" required minlength="4" maxlength="78" placeholder="{{ translate('Reference') }}" aria-label="{{ translate('Reference') }}">
                                <button class="btn btn-sm btn-primary">{{ translate('Sent') }}</button>
                            </div>
                        </form>
                    @elseif($r->status === $S::TO_SEND)
                        <form action="{{ route('admin.store-refund.take-over', $r) }}" method="POST" onsubmit='return confirm(@json(translate("E-Ride sends this money, and the store owes it on its next statement. Continue?")))'>
                            @csrf
                            <p class="fs-12 text-muted mb-2">{{ translate('The store holds this money and must send it. If it does not, E-Ride can send it and add it to what the store owes.') }}</p>
                            <button class="btn btn-sm btn-outline-primary">{{ translate('E-Ride sends it instead') }}</button>
                        </form>
                    @elseif($r->status === $S::DISPUTED)
                        <form action="{{ route('admin.store-refund.dispute', $r) }}" method="POST">
                            @csrf
                            <p class="fs-12 text-muted mb-2">{{ translate('The customer says the money did not come. Check the reference with the operator and with whoever sent it.') }}</p>
                            <textarea name="note" rows="2" maxlength="590" class="form-control form-control-sm fs-12 mb-2" placeholder="{{ translate('What you checked (the customer reads it)') }}" aria-label="{{ translate('What you checked (the customer reads it)') }}"></textarea>
                            <div class="d-flex flex-wrap gap-2">
                                <button name="was_sent" value="1" class="btn btn-sm btn-primary">{{ translate('It was sent') }}</button>
                                <button name="was_sent" value="0" class="btn btn-sm btn-outline-primary">{{ translate('It must be sent again') }}</button>
                            </div>
                        </form>
                    @endif
                @endcan
            </div>
        </div>

        <details class="mt-3">
            <summary class="fs-12 text-muted" style="cursor: pointer">{{ translate('Every step') }} ({{ $r->events->count() }})</summary>
            <div class="d-flex flex-column gap-1 fs-12 mt-2">
                @foreach($r->events as $e)
                    <div class="d-flex flex-wrap gap-2">
                        <span class="text-muted" style="min-width: 96px">{{ $e->created_at?->format('d M, H:i') }}</span>
                        <span><b>{{ translate($who[$e->who] ?? $e->who) }}</b>{{ $e->user && in_array($e->who, ['eride', 'store'], true) ? ' (' . $e->user->first_name . ')' : '' }}: {{ $e->label() }}{{ $e->amount ? ' · ' . getCurrencyFormat($e->amount) : '' }}{{ $e->words ? ' · ' . $e->words : '' }}</span>
                    </div>
                @endforeach
            </div>
        </details>
    </div>
</div>
