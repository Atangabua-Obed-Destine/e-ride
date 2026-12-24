{{-- An offer goes only to the people who said yes to offers; a service message to everyone. $kind --}}
@php($yes = \Illuminate\Support\Facades\DB::table('users')->whereIn('user_type', [CUSTOMER, DRIVER])->whereNull('deleted_at')->where('offers_ok', 1)->count())
@php($place = isset($kind) ? 'edit' : 'new')
<label class="mb-2 form-label">{{ translate('What kind of message') }}</label>
<div class="d-flex flex-column gap-2">
    <div class="position-relative">
        <input type="radio" name="kind" value="offer" id="kind-offer-{{ $place }}" {{ ($kind ?? 'offer') === 'offer' ? 'checked' : '' }}>
        <label for="kind-offer-{{ $place }}" style="text-transform: none"><b>{{ translate('An offer or news') }}</b><br><small class="text-muted">{{ translate(key: 'Only the people who said yes to offers get it: {n} today.', replace: ['n' => number_format($yes)]) }}</small></label>
    </div>
    <div class="position-relative">
        <input type="radio" name="kind" value="service" id="kind-service-{{ $place }}" {{ ($kind ?? 'offer') === 'service' ? 'checked' : '' }}>
        <label for="kind-service-{{ $place }}" style="text-transform: none"><b>{{ translate('A service message') }}</b><br><small class="text-muted">{{ translate('Everyone gets it. Only for what people need to know to use E-Ride: a stop of the service, a change of the terms, safety. Never an offer.') }}</small></label>
    </div>
</div>
