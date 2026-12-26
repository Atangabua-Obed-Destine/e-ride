@extends('marketmanagement::site._layout', ['nav' => 'cart'])

@section('title', $t['checkout_title'])

@section('body')
<h1>{{ $t['checkout_title'] }}</h1>
@if($errors->any())<div class="flash err" role="alert">{{ $errors->first() }}</div>@endif
@if($ownShop)
    <div class="box"><p class="notice" style="margin:0">{{ $t['own_shop'] }}</p></div>
@else
<form method="post" action="{{ $link('checkout') }}" class="co" id="co">@csrf
    <div class="box">
        <h2>{{ $t['how_get'] }}</h2>
        {{-- A buyer in a city it sends to: sending is what they came for. --}}
        @php($ful = old('fulfilment', collect($sendCities)->contains('id', $myCity) ? 'send' : $fulfilments[0]))
        @foreach($fulfilments as $f)
            <label class="opt">
                <input type="radio" name="fulfilment" value="{{ $f }}" @checked($ful === $f) required>
                <span><b>{{ $t['ful_' . $f] }}</b><br><span class="muted">{{ $f === 'pickup' ? trim(($shop->venueLabel() ?: $shop->area_label ?: '') . '. ' . $t['ful_pickup_hint'], '. ') : $t['ful_' . $f . '_hint'] }}</span></span>
            </label>
        @endforeach
        @if($sendCities)
            <label class="opt">
                <input type="radio" name="fulfilment" value="send" @checked($ful === 'send') required>
                <span><b>{{ $t['ful_send'] }}</b><br><span class="muted">{{ str_replace(':city', $shopCity ?: $shop->name, $t['ful_send_hint']) }}</span></span>
            </label>
            <div id="send" style="margin-top:12px">
                <label class="f" for="city">{{ $t['send_city'] }}</label>
                <select id="city" name="city">
                    <option value="">{{ $t['choose'] }}</option>
                    @foreach($sendCities as $c)<option value="{{ $c['id'] }}" data-fee="{{ $c['collect'] ? 0 : $c['price'] }}" data-line="{{ $c['line'] }}" @selected((string)old('city', $myCity) === (string)$c['id'])>{{ $c['name'] }}: {{ $c['line'] }}</option>@endforeach
                </select>
                <label class="f" for="sendaddr">{{ $t['send_area'] }}</label>
                <input id="sendaddr" type="text" name="send_address" value="{{ old('send_address') }}" maxlength="191">
                <p class="notice" style="margin-top:12px">{{ $t['send_warning'] }}</p>
            </div>
        @endif
        <div id="drop" style="margin-top:12px">
            <h2>{{ $t['where_deliver'] }}</h2>
            <input type="hidden" name="drop_lat" id="lat" value="{{ old('drop_lat') }}">
            <input type="hidden" name="drop_lng" id="lng" value="{{ old('drop_lng') }}">
            <button class="btn light" type="button" id="locate">&#9678; {{ $t['use_location'] }}</button>
            <p class="muted" id="loc-msg" role="status" style="margin:8px 0 0">{{ old('drop_lat') ? $t['location_set'] : '' }}</p>
            <label class="f" for="addr">{{ $t['address'] }}</label>
            <input id="addr" type="text" name="drop_address" value="{{ old('drop_address') }}" maxlength="191" placeholder="{{ $t['address_hint'] }}">
        </div>
        <h2 style="margin-top:18px">{{ $t['how_pay'] }}</h2>
        @if($sendCities)
        <div id="pay-send">
            @foreach($sendPay as $p)
                <label class="opt">
                    <input type="radio" name="send_pay" value="{{ $p }}" @checked(old('send_pay', $sendPay[0]) === $p)>
                    <span><b>{{ $t['pay_send_' . $p] }}</b></span>
                </label>
            @endforeach
        </div>
        @endif
        <div id="pay-here">
        @php($pay = old('pay_method', in_array('momo_delivery', $payMethods, true) ? 'momo_delivery' : $payMethods[0]))
        @foreach($payMethods as $p)
            <label class="opt">
                <input type="radio" name="pay_method" value="{{ $p }}" @checked($pay === $p) required>
                <span><b>{{ $t['pay_' . $p] }}</b>@if($p === 'before')<br><span class="muted">{{ $t['pay_before_warning'] }}</span>@endif</span>
            </label>
        @endforeach
        </div>
        <label class="f" for="note">{{ $t['note'] }}</label>
        <textarea id="note" name="note" rows="3" maxlength="500">{{ old('note') }}</textarea>
    </div>
    <div class="box">
        @foreach($lines as $l)
            <div style="display:flex;justify-content:space-between;gap:10px;margin-bottom:6px">
                <span>{{ $l['qty'] }} × {{ $l['model']?->title ?? $l['item'] }}@if($l['colour'] || $l['size'])<span class="muted"> · {{ implode(' · ', array_filter([$l['colour'], $l['size']])) }}</span>@endif</span>
                <span>{{ $l['ok'] ? getCurrencyFormat($l['unit'] * $l['qty']) : '' }}</span>
            </div>
        @endforeach
        <div style="display:flex;justify-content:space-between;font-size:18px;border-top:1px solid #E3E7E6;padding-top:10px;margin-top:6px"><span>{{ $t['total'] }}</span><span class="price">{{ getCurrencyFormat($cartTotal) }}</span></div>
        @if($sendCities)<div id="fee" class="muted" style="display:none"></div>@endif
        @if($belowMin)<p class="notice">{{ str_replace(':amount', getCurrencyFormat($shop->min_order), $t['min_order']) }}</p>@endif
        <p class="muted">{{ $t['pay_note'] }}</p>
        <button class="btn wide" type="submit" @disabled($blocked)>{{ $t['send_order'] }}</button>
        <p style="text-align:center;margin-bottom:0"><a href="{{ $link('cart') }}">{{ $t['nav_cart'] }}</a></p>
    </div>
</form>
<script>
(function () {
    var form = document.getElementById('co'), drop = document.getElementById('drop'), msg = document.getElementById('loc-msg');
    function sync() {
        var f = form.querySelector('input[name=fulfilment]:checked');
        var far = !!f && f.value === 'send', send = document.getElementById('send');
        drop.style.display = f && f.value !== 'pickup' && !far ? '' : 'none';
        document.getElementById('pay-here').style.display = far ? 'none' : '';
        if (!send) return;
        send.style.display = document.getElementById('pay-send').style.display = far ? '' : 'none';
        var city = document.getElementById('city'), o = city.options[city.selectedIndex], fee = document.getElementById('fee');
        city.required = far;
        fee.style.display = far && city.value ? '' : 'none';
        fee.textContent = far && city.value ? o.text : '';
    }
    if (document.getElementById('city')) document.getElementById('city').addEventListener('change', function () { sync(); });
    form.querySelectorAll('input[name=fulfilment]').forEach(function (r) { r.addEventListener('change', sync); });
    sync();
    document.getElementById('locate').addEventListener('click', function () {
        if (!navigator.geolocation) { msg.textContent = @json($t['location_fail']); return; }
        msg.textContent = '…';
        navigator.geolocation.getCurrentPosition(function (p) {
            document.getElementById('lat').value = p.coords.latitude.toFixed(6);
            document.getElementById('lng').value = p.coords.longitude.toFixed(6);
            msg.textContent = @json($t['location_set']);
        }, function () { msg.textContent = @json($t['location_fail']); }, {enableHighAccuracy: true, timeout: 15000, maximumAge: 60000});
    });
    form.addEventListener('submit', function (e) {
        var f = form.querySelector('input[name=fulfilment]:checked');
        if (f && f.value !== 'pickup' && f.value !== 'send' && !document.getElementById('lat').value) {
            e.preventDefault();
            msg.textContent = @json($t['location_fail']);
            document.getElementById('locate').focus();
            return;
        }
        form.querySelector('button[type=submit]').disabled = true;
    });
})();
</script>
@endif
<style>
.co{display:grid;grid-template-columns:1fr;gap:16px}
@media(min-width:820px){.co{grid-template-columns:1.6fr 1fr;align-items:start}}
.opt{display:flex;gap:10px;align-items:flex-start;border:1px solid #E3E7E6;border-radius:6px;padding:10px 12px;margin-bottom:8px;cursor:pointer}
.opt input{margin-top:4px}
</style>
@endsection
