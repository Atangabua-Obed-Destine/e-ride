@extends('marketmanagement::site._layout', ['nav' => 'cart'])

@section('title', $t['cart_title'])

@section('body')
<h1>{{ $t['cart_title'] }}</h1>
@if($lines === [])
    <div class="box"><p style="margin-top:0">{{ $t['cart_empty'] }}</p><a class="btn" href="{{ $link('') }}">{{ $t['keep_shopping'] }}</a></div>
@else
<div class="cart">
    <div class="box" style="padding:0">
        @foreach($lines as $l)
            @php($m = $l['model'])
            <div class="line">
                @php($c = $m?->cover())
                @if($c)<img src="{{ $c->url() }}" alt="">@else<div class="ph"></div>@endif
                <div style="flex:1;min-width:0">
                    <a href="{{ $link('i/' . $l['item']) }}" style="font-weight:700;text-decoration:none">{{ $m?->title ?? $l['item'] }}</a>
                    @if($l['colour'] || $l['size'])<div class="muted">{{ implode(' · ', array_filter([$l['colour'], $l['size']])) }}</div>@endif
                    @if($l['ok'])
                        <div class="muted">{{ str_replace(':price', getCurrencyFormat($l['unit']), $t['each']) }}@if($l['wholesale']) · {{ $t['wholesale'] }}@endif</div>
                    @else
                        <div style="color:#B91C1C;font-size:13px">{{ $m && $m->orderable() && $l['left'] > 0 ? str_replace(':n', $l['left'], $t['left']) : $t['gone_line'] }}</div>
                    @endif
                    <form method="post" action="{{ $link('cart') }}" class="qty">@csrf
                        <input type="hidden" name="line" value="{{ $l['index'] }}">
                        <label class="muted" for="q{{ $l['index'] }}">{{ $t['qty'] }}</label>
                        <input id="q{{ $l['index'] }}" type="number" name="qty" value="{{ $l['qty'] }}" min="0" max="999" onchange="this.form.submit()">
                        <button class="linkish" type="submit" name="remove" value="1">{{ $t['remove'] }}</button>
                    </form>
                </div>
                <div class="price" style="white-space:nowrap">{{ $l['ok'] ? getCurrencyFormat($l['unit'] * $l['qty']) : '' }}</div>
            </div>
        @endforeach
    </div>
    <div class="box">
        <div style="display:flex;justify-content:space-between;font-size:18px"><span>{{ $t['total'] }}</span><span class="price">{{ getCurrencyFormat($cartTotal) }}</span></div>
        @if($belowMin)<p class="notice">{{ str_replace(':amount', getCurrencyFormat($shop->min_order), $t['min_order']) }}</p>@endif
        @unless($shop->acceptsOrders())<p class="notice">{{ $t['not_taking_orders'] }}</p>@endunless
        <p class="muted">{{ $t['pay_note'] }}</p>
        @if($blocked)
            <button class="btn wide" disabled>{{ $t['go_checkout'] }}</button>
        @else
            <a class="btn wide" href="{{ $user ? $link('checkout') : $link('signin', ['next' => '/checkout']) }}">{{ $user ? $t['go_checkout'] : $t['signin_to_order'] }}</a>
        @endif
        <p style="text-align:center;margin-bottom:0"><a href="{{ $link('') }}">{{ $t['keep_shopping'] }}</a></p>
    </div>
</div>
@endif
<style>
.cart{display:grid;grid-template-columns:1fr;gap:16px}
@media(min-width:820px){.cart{grid-template-columns:1.6fr 1fr;align-items:start}}
.line{display:flex;gap:12px;padding:14px 16px;border-bottom:1px solid #E3E7E6;align-items:flex-start}
.line:last-child{border-bottom:0}
.line img,.line .ph{width:72px;height:72px;border-radius:6px;object-fit:cover;background:#EEF1F0;flex:none}
.qty{display:flex;gap:8px;align-items:center;margin-top:6px}
.qty input{width:80px;padding:6px 8px}
.linkish{background:none;border:0;color:#B91C1C;font:inherit;font-size:13px;cursor:pointer;text-decoration:underline}
</style>
@endsection
