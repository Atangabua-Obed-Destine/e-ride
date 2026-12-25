{{-- What stands between this partner and its own money: held, near its limit, or no own Fapshi while one is required. $brand. --}}
@php
    $M = \Modules\StoreManagement\Lib\StoreMoney::class;
    $rules = \Modules\StoreManagement\Lib\StoreSettings::all();
    $held = $M::heldFor($brand);
    $refusal = $M::refusal($brand);
    $limit = $M::limit($brand);
    $owes = $brand->connected() || $held ? $M::owed($brand)['total'] : 0;
    $near = !$held && $limit && $owes >= $limit * $rules['owed_warn_percent'] / 100;
@endphp
@if($held)
    <div class="alert {{ $refusal === 'held' ? 'alert-danger' : 'alert-warning' }}" role="alert" style="border-radius:6px">
        <div class="fw-bold">{{ collect($held)->map(fn($h) => translate(['statement' => 'An E-Ride statement is late', 'limit' => 'You owe E-Ride more than your limit', 'refund' => 'You did not send a refund in time'][$h]))->implode('. ') }}.</div>
        <div style="font-size:14px">{{ translate(['fallback' => 'For now your customers pay E-Ride, and E-Ride pays you out. It goes back to your own Fapshi by itself as soon as this is settled.', 'pause' => 'Customers cannot order from you in the app until this is settled. It then opens again by itself.', 'nothing' => 'Please settle it soon.'][$rules['late_action']]) }}</div>
        @if(in_array('refund', $held, true))<a class="fw-bold" href="{{ route('partner.refunds') }}">{{ translate('See the refunds') }}</a> @endif
        @if(!$partnerStaff && array_intersect($held, ['statement', 'limit']))<a class="fw-bold" href="{{ route('partner.payments') }}#owed">{{ translate('See what you owe') }}</a>@endif
    </div>
@elseif($refusal === 'own_fapshi')
    <div class="alert alert-danger" role="alert" style="border-radius:6px">
        <div class="fw-bold">{{ translate('Connect your own Fapshi to take orders in the app.') }}</div>
        @if(!$partnerStaff)<a class="fw-bold" href="{{ route('partner.payments') }}">{{ translate('Connect it now') }}</a>@endif
    </div>
@elseif($near)
    <div class="alert alert-warning" role="alert" style="border-radius:6px">
        {{ translate(key: 'You owe E-Ride {owed}. At {limit}, your customers will no longer pay into your account.', replace: ['owed' => getCurrencyFormat($owes), 'limit' => getCurrencyFormat($limit)]) }}
        @if(!$partnerStaff)<a class="fw-bold" href="{{ route('partner.payments') }}#owed">{{ translate('Pay it now') }}</a>@endif
    </div>
@endif
