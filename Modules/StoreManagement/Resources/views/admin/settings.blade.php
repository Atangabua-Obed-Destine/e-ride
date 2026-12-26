@extends('adminmodule::layouts.master')

@section('title', translate('Food_&_Shops_Settings'))

@section('content')
    <div class="main-content">
        <div class="container-fluid" style="max-width: 860px">
            <h2 class="fs-22 mb-3">{{ translate('Food_&_Shops_Settings') }}</h2>
            @if ($errors->any())
                <div class="alert alert-danger"><ul class="mb-0 ps-3">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif
            <style>.food-settings .form-label { text-transform: none; }</style>
            <form action="{{ route('admin.store-setting.update') }}" method="POST" class="food-settings">
                @csrf @method('PUT')
                <div class="card mb-3">
                    <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
                        <div class="flex-grow-1" style="min-width: 240px">
                            <h5 class="mb-1">{{ translate('Food_&_Shops_in_the_customer_app') }}</h5>
                            <p class="fs-12 text-muted mb-0">{{ translate('When on, customers see the service on the home screen and can order from active, open stores. The store confirms each order, then the customer pays by Mobile Money. The customer pays food and delivery together; below you set whose Fapshi takes it and what E-Ride keeps.') }}</p>
                        </div>
                        <label class="switcher">
                            <input type="hidden" name="status" value="0">
                            <input class="switcher_input" type="checkbox" name="status" value="1" {{ $settings['status'] ? 'checked' : '' }}>
                            <span class="switcher_control"></span>
                        </label>
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('Name_shown_in_the_app') }}</label>
                                <input type="text" name="service_label" class="form-control" required maxlength="40" value="{{ $settings['service_label'] }}">
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('Partner_must_accept_within_(minutes)') }}</label>
                                <input type="number" name="partner_response_minutes" class="form-control" required min="2" max="60" value="{{ $settings['partner_response_minutes'] }}">
                                <div class="fs-12 text-muted mt-1">{{ translate('After this, the order is cancelled. The customer has not paid yet.') }}</div>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('Call_a_rider_before_food_is_ready_(minutes)') }}</label>
                                <input type="number" name="rider_lead_minutes" class="form-control" required min="0" max="60" value="{{ $settings['rider_lead_minutes'] }}">
                                <div class="fs-12 text-muted mt-1">{{ translate('A rider is requested automatically this long before the promised ready time, or as soon as the partner taps Ready.') }}</div>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('Weight_used_for_the_delivery_fare_(kg)') }}</label>
                                <input type="number" name="parcel_weight" class="form-control" required min="0.1" max="100" step="0.1" value="{{ $settings['parcel_weight'] }}">
                            </div>
                        </div>
                    </div>
                </div>

                @php
                    $switch = fn(string $key, string $label, string $hint) => view('storemanagement::admin._switch', ['key' => $key, 'on' => $settings[$key], 'label' => translate($label), 'hint' => translate($hint)]);
                @endphp
                <div class="card mb-3" id="refunds">
                    <div class="card-body">
                        <h5 class="mb-1">{{ translate('Refunds') }}</h5>
                        <p class="fs-12 text-muted mb-3">{{ translate('A paid order that is stopped always gives the money back, by Mobile Money. These rules are for the rest: when a customer may ask, how long everybody has, and who pays.') }}
                            <a href="{{ route('admin.store-refund.index') }}">{{ translate('See the refunds') }}</a></p>
                        {{ $switch('refund_status', 'Customers can ask for their money in the app', 'Off: they write to support, and your team opens the refund from the order.') }}
                        <div class="row g-3 mt-0">
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('A customer can ask after delivery for (hours)') }}</label>
                                <input type="number" name="refund_ask_hours" class="form-control" required min="1" max="720" value="{{ $settings['refund_ask_hours'] }}">
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('Not delivered: a customer can ask this long after it was ready (minutes)') }}</label>
                                <input type="number" name="refund_late_minutes" class="form-control" required min="15" max="600" value="{{ $settings['refund_late_minutes'] }}">
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('The store must answer within (hours)') }}</label>
                                <input type="number" name="refund_answer_hours" class="form-control" required min="1" max="168" value="{{ $settings['refund_answer_hours'] }}">
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('When the store does not answer') }}</label>
                                <select name="refund_no_answer" class="form-select">
                                    <option value="eride" @selected($settings['refund_no_answer'] === 'eride')>{{ translate('E-Ride decides') }}</option>
                                    <option value="accept" @selected($settings['refund_no_answer'] === 'accept')>{{ translate('The refund is accepted, at the store\'s cost') }}</option>
                                </select>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('An agreed refund must be sent within (hours)') }}</label>
                                <input type="number" name="refund_send_hours" class="form-control" required min="1" max="336" value="{{ $settings['refund_send_hours'] }}">
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('Closed when the customer says nothing for (days)') }}</label>
                                <input type="number" name="refund_close_days" class="form-control" required min="1" max="30" value="{{ $settings['refund_close_days'] }}">
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('Photos of what was received') }}</label>
                                <select name="refund_photo" class="form-select">
                                    <option value="optional" @selected($settings['refund_photo'] === 'optional')>{{ translate('The customer may add them') }}</option>
                                    <option value="required" @selected($settings['refund_photo'] === 'required')>{{ translate('At least one is needed') }}</option>
                                    <option value="off" @selected($settings['refund_photo'] === 'off')>{{ translate('Not asked') }}</option>
                                </select>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('A rider at fault pays (% of the refund, suggested)') }}</label>
                                <input type="number" name="refund_rider_percent" class="form-control" required min="0" max="100" step="1" value="{{ $settings['refund_rider_percent'] }}">
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('No rider came: who pays for the food already made') }}</label>
                                <select name="no_rider_bearer" class="form-select">
                                    <option value="store" @selected($settings['no_rider_bearer'] === 'store')>{{ translate('The store') }}</option>
                                    <option value="eride" @selected($settings['no_rider_bearer'] === 'eride')>E-Ride</option>
                                </select>
                            </div>
                        </div>
                        {{ $switch('store_cancels_paid', 'A store may stop a paid order it can no longer make', 'Off: a store accepts only what it can make, so a paid order goes ahead. If something still happens, it calls E-Ride, or the customer asks for the money back. On: the store can stop it and gives all the money back.') }}
                        {{ $switch('failed_fee_on_store', 'A delivery that fails through the store\'s fault: the store also pays the rider who came', 'Off: E-Ride pays the rider.') }}
                        {{ $switch('refund_fee_back', 'Give the Mobile Money fee back too', 'Off: the customer gets back the price of the order. Fapshi keeps its fee in every case.') }}
                    </div>
                </div>

                <div class="card mb-3" id="money">
                    <div class="card-body">
                        <h5 class="mb-1">{{ translate('What E-Ride and Mobile Money take') }}</h5>
                        <p class="fs-12 text-muted mb-3">{{ translate('E-Ride\'s percentage counts on the food only, from the next order. A store can have its own on its page. Its commission on deliveries is set with the parcel fares.') }}
                            <a href="{{ route('admin.store-money.index') }}">{{ translate('See the money') }}</a></p>
                        <div class="row g-3">
                            <div class="col-sm-4">
                                <label class="form-label">{{ translate('E-Ride\'s part of the food (%)') }}</label>
                                <input type="number" name="commission_percent" class="form-control" required min="0" max="100" step="0.5" value="{{ $settings['commission_percent'] }}">
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label">{{ translate('Mobile Money fee at a store\'s own Fapshi (%)') }}</label>
                                <input type="number" name="fee_percent" class="form-control" required min="0" max="20" step="0.1" value="{{ $settings['fee_percent'] }}">
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label">{{ translate('Who pays that fee') }}</label>
                                <select name="fee_payer" class="form-select">
                                    <option value="customer" @selected($settings['fee_payer'] === 'customer')>{{ translate('The customer, on top of the order') }}</option>
                                    <option value="store" @selected($settings['fee_payer'] === 'store')>{{ translate('The store, out of what it receives') }}</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-body">
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
                            <div class="flex-grow-1" style="min-width: 240px">
                                <h5 class="mb-1">{{ translate('The_shop_brings_it') }}</h5>
                                <p class="fs-12 text-muted mb-0">{{ translate('When on, a store can choose to send its own staff to a customer close by instead of an E-Ride rider. The store sets its own fee (never more than a rider would cost), the customer pays it with the order, and gives a code at the door.') }}</p>
                            </div>
                            <label class="switcher">
                                <input type="hidden" name="own_delivery_status" value="0">
                                <input class="switcher_input" type="checkbox" name="own_delivery_status" value="1" {{ $settings['own_delivery_status'] ? 'checked' : '' }}>
                                <span class="switcher_control"></span>
                            </label>
                        </div>
                        <div class="row g-3">
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('Farthest_a_store_may_go_(km)') }}</label>
                                <input type="number" name="own_delivery_max_km" class="form-control" required min="0.1" max="20" step="0.1" value="{{ $settings['own_delivery_max_km'] }}">
                                <div class="fs-12 text-muted mt-1">{{ translate('By road, from the store to the customer. Beyond this, only riders deliver.') }}</div>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('E-Ride_share_of_the_store_fee_(%)') }}</label>
                                <input type="number" name="own_delivery_share_percent" class="form-control" required min="0" max="100" step="0.5" value="{{ $settings['own_delivery_share_percent'] }}">
                                <div class="fs-12 text-muted mt-1">{{ translate('0 = the store keeps its whole delivery fee.') }}</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-body">
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
                            <div class="flex-grow-1" style="min-width: 240px">
                                <h5 class="mb-1">{{ translate('My_riders') }}</h5>
                                <p class="fs-12 text-muted mb-0">{{ translate('When on, a store can keep a list of the E-Ride riders it trusts. Its deliveries call them first, or only them if the store chooses so. A store adds riders who already delivered for it, or by phone number; the rider is told and can leave.') }}</p>
                            </div>
                            <label class="switcher">
                                <input type="hidden" name="my_riders_status" value="0">
                                <input class="switcher_input" type="checkbox" name="my_riders_status" value="1" {{ $settings['my_riders_status'] ? 'checked' : '' }}>
                                <span class="switcher_control"></span>
                            </label>
                        </div>
                        <div class="row g-3">
                            <div class="col-sm-6">
                                <label class="form-label">{{ translate('Call_the_store_riders_alone_for_(seconds)') }}</label>
                                <input type="number" name="my_riders_first_seconds" class="form-control" required min="20" max="600" value="{{ $settings['my_riders_first_seconds'] }}">
                                <div class="fs-12 text-muted mt-1">{{ translate('For "my riders first": after this, every rider nearby is called. It can take up to a minute more.') }}</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-body">
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
                            <div class="flex-grow-1" style="min-width: 240px">
                                <h5 class="mb-1">{{ translate('Resellers') }}</h5>
                                <p class="fs-12 text-muted mb-0">{{ translate('People who do not own a shop share a store\'s link with their code. When a customer who tapped it orders from that store, the reseller earns the store\'s rate on the items (never the delivery) once the order is delivered. It comes out of the store\'s earning, and E-Ride pays resellers by Mobile Money.') }}</p>
                            </div>
                            <label class="switcher">
                                <input type="hidden" name="reseller_status" value="0">
                                <input class="switcher_input" type="checkbox" name="reseller_status" value="1" {{ $settings['reseller_status'] ? 'checked' : '' }}>
                                <span class="switcher_control"></span>
                            </label>
                        </div>
                        <div class="row g-3">
                            <div class="col-sm-3">
                                <label class="form-label">{{ translate('Lowest_rate_(%)') }}</label>
                                <input type="number" name="reseller_min_percent" class="form-control" required min="0" max="100" step="0.5" value="{{ $settings['reseller_min_percent'] }}">
                            </div>
                            <div class="col-sm-3">
                                <label class="form-label">{{ translate('Highest_rate_(%)') }}</label>
                                <input type="number" name="reseller_max_percent" class="form-control" required min="1" max="100" step="0.5" value="{{ $settings['reseller_max_percent'] }}">
                            </div>
                            <div class="col-sm-3">
                                <label class="form-label">{{ translate('A_link_counts_for_(days)') }}</label>
                                <input type="number" name="reseller_window_days" class="form-control" required min="1" max="60" value="{{ $settings['reseller_window_days'] }}">
                            </div>
                            <div class="col-sm-3">
                                <label class="form-label">{{ translate('Pay_from_(FCFA)') }}</label>
                                <input type="number" name="reseller_min_payout" class="form-control" required min="0" step="100" value="{{ (int)$settings['reseller_min_payout'] }}">
                            </div>
                        </div>
                        <div class="fs-12 text-muted mt-2">{{ translate('The last link a customer tapped wins. No commission on a reseller\'s own orders. Stores choose their rate between the lowest and highest.') }}
                            <a href="{{ route('admin.store-reseller.index') }}">{{ translate('Resellers_and_payouts') }}</a></div>
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-body">
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
                            <div class="flex-grow-1" style="min-width: 240px">
                                <h5 class="mb-1">{{ translate('Businesses with their own Fapshi') }}</h5>
                                <p class="fs-12 text-muted mb-0">{{ translate('A business can connect its own Fapshi account in its portal (Earnings, Mobile Money). Its customers then pay it directly, items and delivery, and E-Ride holds none of that money. Every Monday E-Ride makes a statement of what the business owes it for the past week (delivery fees of its riders, resellers, shares). Businesses without their own account use E-Ride\'s Fapshi, and E-Ride pays them out.') }}</p>
                            </div>
                            <label class="switcher">
                                <input type="hidden" name="own_payments_status" value="0">
                                <input class="switcher_input" type="checkbox" name="own_payments_status" value="1" {{ $settings['own_payments_status'] ? 'checked' : '' }}>
                                <span class="switcher_control"></span>
                            </label>
                        </div>
                        <div class="row g-3">
                            <div class="col-sm-4">
                                <label class="form-label">{{ translate('Days_to_pay_a_statement') }}</label>
                                <input type="number" name="statement_due_days" class="form-control" required min="1" max="14" value="{{ $settings['statement_due_days'] }}">
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label">{{ translate('Days late before the store is held') }}</label>
                                <input type="number" name="statement_pause_days" class="form-control" required min="1" max="30" value="{{ $settings['statement_pause_days'] }}">
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label">{{ translate('The most a store may owe E-Ride (FCFA, 0: no limit)') }}</label>
                                <input type="number" name="owed_limit" class="form-control" required min="0" step="1000" value="{{ (int)$settings['owed_limit'] }}">
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label">{{ translate('Warn the store from (% of its limit)') }}</label>
                                <input type="number" name="owed_warn_percent" class="form-control" required min="10" max="100" value="{{ $settings['owed_warn_percent'] }}">
                            </div>
                            <div class="col-sm-8">
                                <label class="form-label">{{ translate('A store that is late, over its limit, or did not send a refund') }}</label>
                                <select name="late_action" class="form-select">
                                    <option value="fallback" @selected($settings['late_action'] === 'fallback')>{{ translate('Its customers pay E-Ride\'s Fapshi until it has settled') }}</option>
                                    <option value="pause" @selected($settings['late_action'] === 'pause')>{{ translate('It takes no app orders until it has settled') }}</option>
                                    <option value="nothing" @selected($settings['late_action'] === 'nothing')>{{ translate('Nothing: only show it to E-Ride and the store') }}</option>
                                </select>
                            </div>
                        </div>
                        {{ $switch('own_payments_required', 'Every store must have its own Fapshi', 'On: a store without one takes no app orders (you can exempt a store on its page). Off: it uses E-Ride\'s Fapshi.') }}
                        {{ $switch('statement_from_balance', 'Take a statement out of what E-Ride holds for the store', 'When E-Ride holds enough of its money, the statement is paid by itself.') }}
                        {{ $switch('payment_check', 'Check the stores\' payments with Fapshi every night', 'E-Ride reads them again at each store\'s Fapshi and tells you when something is not the same.') }}
                        <div class="row g-3 mt-0"><div class="col-sm-4">
                            <label class="form-label">{{ translate('Check the payments of the last (days)') }}</label>
                            <input type="number" name="payment_check_days" class="form-control" required min="1" max="30" value="{{ $settings['payment_check_days'] }}">
                        </div></div>
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="mb-1">{{ translate('Delivery_fee') }}</h5>
                        <p class="fs-12 text-muted mb-2">
                            {{ translate('The delivery fee uses the parcel fare of the category below, for the weight above, in the store zone. Set it in Parcel Delivery Fare Setup.') }}
                        </p>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="badge bg-light text-dark fs-12">{{ $category?->name ?? translate('Category_missing') }}</span>
                            @can('fare_view')
                                <a href="{{ route('admin.fare.parcel.index') }}" class="btn btn-sm btn-outline-primary">{{ translate('Open_parcel_fare_setup') }}</a>
                            @endcan
                        </div>
                    </div>
                </div>

                <div class="d-flex justify-content-end">
                    <button type="submit" class="btn btn-primary">{{ translate('Save') }}</button>
                </div>
            </form>
        </div>
    </div>
@endsection
