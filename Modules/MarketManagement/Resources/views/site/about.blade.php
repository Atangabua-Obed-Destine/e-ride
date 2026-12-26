@extends('marketmanagement::site._layout', ['nav' => 'about'])

@section('title', str_replace(':shop', $shop->name, $t['about_title']))
@if($shop->shopfrontUrl())
@section('og_image', $shop->shopfrontUrl())
@endif

@section('body')
@php
    $now = now();
    $minutes = (int)$shop->reply_minutes;
    $reply = $minutes ? ($minutes < 60 ? str_replace(':n', $minutes, $t['minutes']) : str_replace(':n', (int)round($minutes / 60), $t['hours_n'])) : null;
@endphp
<div class="about">
    <div class="box">
        <h1>{{ str_replace(':shop', $shop->name, $t['about_title']) }}</h1>
        @if($shop->isVerified())<div class="badge" style="margin-bottom:8px">&#10003; {{ $t['verified'] }}</div>@endif
        @if($shop->about)<p style="white-space:pre-line">{{ $shop->about }}</p>@endif
        <div class="chips" style="margin:10px 0">
            @foreach($shop->sellsList() as $s)<span class="chip">{{ $s }}</span>@endforeach
        </div>
        <ul class="facts">
            <li>{{ str_replace(':date', $shop->created_at->translatedFormat('M Y'), $t['since']) }}</li>
            @if($shop->rating_count)<li>&#9733; {{ str_replace([':rating', ':n'], [number_format($shop->rating, 1), $shop->rating_count], $t['rating']) }}</li>@endif
            @if($shop->orders_completed)<li>{{ str_replace(':n', $shop->orders_completed, $t['orders_done']) }}</li>@endif
            @if($reply)<li>{{ str_replace(':time', $reply, $t['reply_time']) }}</li>@endif
        </ul>
        <h2 style="margin-top:16px">{{ $t['hours'] }}</h2>
        @if($shop->open_from && $shop->open_to)
            <p style="margin:0">{{ $shop->open_from }} – {{ $shop->open_to }} ·
                <b>{{ $shop->isOpenAt($now) ? $t['open_now'] : str_replace(':time', $shop->open_from, $t['closed_now']) }}</b></p>
        @else
            <p style="margin:0">{{ $t['always_open'] }}</p>
        @endif
        @unless($shop->acceptsOrders())<p class="notice" style="margin-top:10px">{{ $t['not_taking_orders'] }}</p>@endunless
        <h2 style="margin-top:16px">{{ $t['how_get'] }}</h2>
        <div class="chips">@foreach($shop->fulfilmentList() as $f)<span class="chip">{{ $t['ful_' . $f] }}</span>@endforeach</div>
        @if($far = \Modules\MarketManagement\Lib\OtherCities::line($shop, $t, null, 20))<p class="muted" style="margin:10px 0 0">&#128230; {{ $far }}</p>@endif
    </div>
    <div class="box">
        <h2>{{ $t['where'] }}</h2>
        @if($shop->inVenue() && $shop->venue)
            @if($shop->shopfrontUrl())<img src="{{ $shop->shopfrontUrl() }}" alt="" style="width:100%;aspect-ratio:16/9;object-fit:cover;border-radius:6px;display:block;margin-bottom:10px">@endif
            <div style="font-weight:800;font-size:16px">{{ $shop->venue->name }}</div>
            <div style="color:#B45309;font-weight:700">{{ $shop->shedLabel() }}</div>
            @if($shop->isVerified())<div class="badge">&#10003; {{ $t['shed_checked'] }}</div>@endif
            @if($shop->address_note)<p class="muted" style="margin:6px 0 0">{{ $shop->address_note }}</p>@endif
            <p style="margin-top:12px"><a class="btn light" href="{{ $openApp }}">{{ $t['shed_walk'] }}</a></p>
        @else
            @if($shop->area_label)<p style="margin:0 0 6px;font-weight:700">{{ $shop->area_label }}</p>@endif
            @if($shop->address_note)<p class="muted" style="margin:0 0 6px">{{ $shop->address_note }}</p>@endif
            @if($shop->onMap())
                <p><a class="btn light" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&amp;query={{ $shop->pickup_lat }},{{ $shop->pickup_lng }}">{{ $t['map'] }}</a></p>
            @endif
        @endif
        <p class="muted" style="margin-top:14px">{{ $t['contact_inside'] }}</p>
        <div class="notice">{{ $t['scam_notice'] }}</div>
    </div>
</div>
<style>
.about{display:grid;grid-template-columns:1fr;gap:16px}
@media(min-width:820px){.about{grid-template-columns:1.3fr 1fr;align-items:start}}
.facts{margin:0;padding-left:18px}
.facts li{margin:2px 0}
</style>
@endsection
