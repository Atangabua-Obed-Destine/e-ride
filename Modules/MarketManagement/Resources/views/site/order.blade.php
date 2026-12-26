@extends('marketmanagement::site._layout', ['nav' => 'orders'])

@section('title', str_replace(':code', $order->code, $t['order']))

@section('body')
@php
    $tz = date_default_timezone_get();
    $s = $order->status;
    $answered = $order->answered_at !== null || in_array($s, ['changes', 'confirmed', 'ready', 'on_the_way', 'completed'], true);
    $total = $order->payable();
    $far = $order->isSent();
    $farCity = $far ? \Modules\ZoneManagement\Lib\Cities::label(\Modules\ZoneManagement\Lib\Cities::get($order->send_city_id), $t['lang']) : null;
    $title = $far && $s === 'on_the_way' ? str_replace(':city', $farCity, $t['st_sent']) : ($t['st_' . $s] ?? $s);
    $text = match (true) {
        $far && $s === 'on_the_way' => str_replace(':date', $order->arrive_by?->timezone($tz)->format('d/m') ?? '', $t['st_sent_body']),
        $far && $s === 'confirmed' => $t[$order->pay_method === 'before' ? 'st_send_confirmed_before' : 'st_send_confirmed_after'],
        default => $t['st_' . $s . '_body'] ?? '',
    };
@endphp
<p style="margin:0 0 12px"><a href="{{ $link('orders') }}" class="muted">&lsaquo; {{ $t['nav_orders'] }}</a></p>
@if(session('site_sent'))
    @php($left = max(1, (int)ceil(now()->diffInMinutes($order->respond_by, false))))
    <div class="flash ok" role="status">{{ str_replace(':time', $left < 60 ? str_replace(':n', $left, $t['minutes']) : str_replace(':n', (int)round($left / 60), $t['hours_n']), $t['order_sent']) }}</div>
@endif
@if($errors->any())<div class="flash err" role="alert">{{ $errors->first() }}</div>@endif
<div class="od">
    <div class="box">
        <h1>{{ str_replace(':code', $order->code, $t['order']) }}</h1>
        <h2 style="margin-bottom:4px">{{ str_replace(':shop', $shop->name, $title) }}</h2>
        <p style="margin-top:0">{{ str_replace(':shop', $shop->name, $text) }}</p>
        @if($far && $order->sent_at)
            <p style="margin-top:0">@if($order->send_agency){{ str_replace(':agency', $order->send_agency, $t['sent_with']) }}<br>@endif
            @if($order->parcel_ref)<b>{{ str_replace(':ref', $order->parcel_ref, $t['parcel_ref']) }}</b>@endif</p>
        @endif
        @if($order->missing_at && $order->isOpen())<div class="notice" role="status">{{ $t['missing_told'] }}</div>@endif
        @if($far && $s === 'on_the_way')
            <form method="post" action="{{ $link('orders/' . $order->code . '/received') }}" style="margin:10px 0">@csrf<button class="btn" type="submit">{{ $t['i_have_it'] }}</button></form>
        @endif
        @if($order->canSayMissing())
            <details style="margin-bottom:10px"><summary style="cursor:pointer;color:#B91C1C">{{ $t['not_arrived'] }}</summary>
                <form method="post" action="{{ $link('orders/' . $order->code . '/missing') }}" style="margin-top:8px">@csrf
                    <label class="f" for="mnote">{{ $t['not_arrived_say'] }}</label>
                    <textarea id="mnote" name="note" rows="2" maxlength="300"></textarea>
                    <button class="btn light" type="submit" style="margin-top:8px;color:#B91C1C">{{ $t['not_arrived'] }}</button>
                </form>
            </details>
        @endif
        @if($s === 'requested' && $order->respond_by)<p class="muted">{{ str_replace(':time', $order->respond_by->timezone($tz)->format('d/m H:i'), $t['answer_by']) }}</p>@endif
        @if($s === 'changes' && $order->agree_by)<p class="muted">{{ str_replace(':time', $order->agree_by->timezone($tz)->format('d/m H:i'), $t['agree_by']) }}</p>@endif
        @if($s === 'declined' && $order->decline_reason)<p class="muted">{{ $t['reason'] }}: {{ translate('market_decline_' . $order->decline_reason) }}@if($order->decline_note) · {{ $order->decline_note }}@endif</p>@endif
        @if($s === 'cancelled' && $order->cancel_reason)<p class="muted">{{ $t['reason'] }}: {{ $order->cancel_reason }}</p>@endif

        @if(in_array($s, ['confirmed', 'ready', 'on_the_way'], true) && $order->receive_code && !$far)
            <div class="code">
                <div class="muted">{{ $t['receive_code'] }}</div>
                <div style="font-size:34px;font-weight:900;letter-spacing:6px">{{ $order->receive_code }}</div>
                <div class="muted">{{ $t['receive_hint'] }}</div>
            </div>
        @endif

        <div style="margin-top:14px">
            @foreach($order->lines as $line)
                <div class="ln">
                    @if($line->photo)<img src="{{ $line->photo }}" alt="">@else<div class="ph"></div>@endif
                    <div style="flex:1;min-width:0">
                        <div style="font-weight:700">{{ $line->title }}</div>
                        @if($line->colour || $line->size)<div class="muted">{{ implode(' · ', array_filter([$line->colour, $line->size])) }}</div>@endif
                        <div class="muted">{{ str_replace(':n', $line->qty, $t['asked']) }}@if($answered && $line->qty_confirmed !== null && (int)$line->qty_confirmed !== (int)$line->qty) · <b style="color:#B45309">{{ (int)$line->qty_confirmed === 0 ? $t['not_available'] : str_replace(':n', $line->qty_confirmed, $t['got']) }}</b>@endif</div>
                        @if($line->seller_note)<div class="muted">“{{ $line->seller_note }}”</div>@endif
                    </div>
                    <div style="white-space:nowrap">{{ getCurrencyFormat($line->unit_price * ($answered && $line->qty_confirmed !== null ? $line->qty_confirmed : $line->qty)) }}</div>
                </div>
            @endforeach
            @if($far)
                <div style="display:flex;justify-content:space-between;margin-top:10px"><span>{{ str_replace(':city', $farCity, $t['send_fee']) }}@if($order->send_collect) <span class="muted">({{ $t['at_agency'] }})</span>@endif</span><span>{{ $order->send_fee > 0 ? getCurrencyFormat($order->send_fee) : $t['send_free'] }}</span></div>
            @endif
            <div style="display:flex;justify-content:space-between;font-size:18px;margin-top:10px"><span>{{ $s === 'changes' ? $t['new_total'] : $t['total'] }}</span><span class="price">{{ getCurrencyFormat($total) }}</span></div>
        </div>
    </div>
    <div class="box">
        <div class="chips" style="margin-bottom:10px">
            <span class="chip">{{ $t['ful_' . $order->fulfilment] ?? $order->fulfilment }}</span>
            <span class="chip">{{ $t[($far ? 'pay_send_' : 'pay_') . $order->pay_method] ?? $order->pay_method }}</span>
        </div>
        @if($order->drop_address)<p class="muted" style="margin-top:0">{{ $t['where_deliver'] }}: {{ $order->drop_address }}</p>@endif
        @if($order->note)<p class="muted">{{ $t['note'] }}: {{ $order->note }}</p>@endif
        @if($s === 'changes')
            <form method="post" action="{{ $link('orders/' . $order->code . '/agree') }}" style="margin-bottom:10px">@csrf
                <button class="btn wide" type="submit">{{ $t['agree'] }}</button>
            </form>
        @endif
        @if($order->conversation_id)
            <p><a class="btn light wide" href="{{ $link('messages/' . $order->conversation_id) }}">{{ $t['chat_shop'] }}</a></p>
        @endif
        @if(in_array($s, ['requested', 'changes', 'confirmed', 'ready', 'on_the_way'], true) && !($far && $s === 'on_the_way'))
            <details style="margin-top:12px">
                <summary style="cursor:pointer;color:#B91C1C">{{ $t['cancel_order'] }}</summary>
                <form method="post" action="{{ $link('orders/' . $order->code . '/cancel') }}" style="margin-top:8px">@csrf
                    <label class="f" for="reason">{{ $t['cancel_reason'] }}</label>
                    <textarea id="reason" name="reason" rows="2" maxlength="300" @if(in_array($s, ['confirmed', 'ready', 'on_the_way'], true)) required @endif></textarea>
                    <button class="btn light wide" type="submit" style="margin-top:8px;color:#B91C1C">{{ $t['cancel_order'] }}</button>
                </form>
            </details>
        @endif
        <div class="notice" style="margin-top:14px">{{ $t[$far ? 'pay_note_send' : 'pay_note'] }}</div>
    </div>
</div>
@if(in_array($s, ['requested', 'changes', 'confirmed', 'ready', 'on_the_way'], true))
<script>
(function () {
    var at = {{ (int)$order->updated_at?->timestamp }}, status = @json($s), url = @json($link('orders/' . $order->code . '/state'));
    setInterval(function () {
        if (document.hidden) return;
        fetch(url, {headers: {'Accept': 'application/json'}, credentials: 'same-origin'}).then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) { if (d && (d.status !== status || d.at !== at)) location.reload(); }).catch(function () {});
    }, 15000);
})();
</script>
@endif
<style>
.od{display:grid;grid-template-columns:1fr;gap:16px}
@media(min-width:820px){.od{grid-template-columns:1.6fr 1fr;align-items:start}}
.ln{display:flex;gap:12px;padding:10px 0;border-bottom:1px solid #E3E7E6;align-items:flex-start}
.ln img,.ln .ph{width:56px;height:56px;border-radius:6px;object-fit:cover;background:#EEF1F0;flex:none}
.code{border:2px dashed #141417;border-radius:6px;padding:14px;text-align:center;margin-top:12px}
</style>
@endsection
