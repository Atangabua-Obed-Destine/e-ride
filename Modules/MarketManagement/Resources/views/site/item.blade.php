@extends('marketmanagement::site._layout', ['nav' => 'shop'])

@php
    $service = $item->isService();
    $price = $auction ? getCurrencyFormat($auction->current_bid ?? $auction->start_price)
        : ($service
            ? ($item->isQuoteOnly() || $item->price === null ? $t['ask_quote']
                : str_replace(':price', getCurrencyFormat($item->price), $t['price_' . ($item->price_type ?: 'fixed')] ?? ':price'))
            : ($item->price !== null ? getCurrencyFormat($item->price) : $t['ask_price']));
    $photos = $item->photos->where('preview', false)->values();
    $previews = $item->photos->where('preview', true)->values();
@endphp
@section('title', $item->title . ' · ' . $price)
@section('description', \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/', ' ', (string)$item->description)) ?: $shop->name, 200))
@section('og_type', 'product')
@if($cover)
@section('og_image', $cover->ogUrl())
@endif
@section('head')
<script type="application/ld+json">{!! json_encode(array_filter([
    '@context' => 'https://schema.org', '@type' => 'Product', 'name' => $item->title,
    'description' => \Illuminate\Support\Str::limit((string)$item->description, 500) ?: null,
    'image' => $photos->map(fn($p) => $p->url())->values()->all() ?: null,
    'brand' => ['@type' => 'Brand', 'name' => $shop->name],
    'offers' => $item->price !== null && !$auction ? [
        '@type' => 'Offer', 'price' => (string)$item->price, 'priceCurrency' => 'XAF', 'url' => $canonical,
        'availability' => $item->status === 'live' ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
    ] : null,
]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endsection

@section('body')
<p style="margin:0 0 12px"><a href="{{ $link('') }}" class="muted">&lsaquo; {{ $t['all_items'] }}</a></p>
@if(session('site_added'))<div class="flash ok" role="status">{{ $t['added'] }} <a href="{{ $link('cart') }}"><b>{{ $t['nav_cart'] }} ({{ $cartCount }})</b></a></div>@endif
@if($errors->any())<div class="flash err" role="alert">{{ $errors->first() }}</div>@endif
<div class="item">
    <div class="gallery">
        @if($photos->isNotEmpty())
            <img id="big" src="{{ $photos[0]->url() }}" alt="{{ $item->title }}" class="big">
            @if($photos->count() > 1)
                <div class="thumbs">
                    @foreach($photos as $p)
                        <button type="button" onclick="document.getElementById('big').src='{{ $p->url() }}'" aria-label="{{ $t['photo'] }} {{ $loop->iteration }}"><img src="{{ $p->url() }}" alt="" loading="lazy"></button>
                    @endforeach
                </div>
            @endif
        @else
            <div class="big ph"></div>
        @endif
    </div>
    <div class="info">
        <h1>{{ $item->title }}</h1>
        @if($auction)<div class="muted">&#9878; {{ $t['auction'] }} · {{ $auction->bid_count ? $t['current_bid'] : $t['starting_price'] }}</div>@endif
        <div class="price" style="font-size:26px">{{ $price }}</div>
        @if($auction)
            <div class="muted">{{ $auction->bid_count == 1 ? $t['one_bid'] : str_replace(':n', $auction->bid_count, $t['bids']) }}
                · {{ $auction->isLive() ? str_replace(':time', $auction->ends_at?->timezone(date_default_timezone_get())->format('d/m H:i'), $t['ends']) : $t['auction_ended'] }}</div>
        @elseif($item->negotiable && $item->price !== null)<div class="muted">{{ $t['negotiable'] }}</div>@endif
        @if($item->wholesale_price !== null && $item->wholesale_min && $item->wholesale_price < $item->price)
            <div class="muted">{{ $t['wholesale'] }}: {{ getCurrencyFormat($item->wholesale_price) }} (≥ {{ $item->wholesale_min }})</div>
        @endif
        <div class="chips" style="margin:10px 0">
            @if($service)
                <span class="chip" style="background:#ECFDF5;color:#047857">{{ $t['service'] }}</span>
                @if($item->service_kind)<span class="chip">{{ $t['sk_' . $item->service_kind] ?? $item->service_kind }}</span>@endif
                @foreach($item->whereList() as $w)<span class="chip">{{ $t['where_' . $w] ?? $w }}</span>@endforeach
            @else
                <span class="chip">{{ $t[$item->condition] ?? $item->condition }}@if($item->condition === 'used' && $item->used_grade) · {{ $t['grade_' . $item->used_grade] ?? '' }}@endif</span>
                @if($item->status === 'sold_out')<span class="chip">{{ $t['sold_out'] }}</span>
                @elseif(!$item->isDigital() && !$auction && !$item->hasOptions())<span class="chip">{{ str_replace(':n', $item->quantity, $t['left']) }}</span>@endif
                @if($item->pickup)<span class="chip">{{ $shop->area_label ? str_replace(':area', $shop->area_label, $t['pickup']) : $t['pickup_plain'] }}</span>@endif
                @if($item->eride_delivery)<span class="chip">{{ $t['eride_delivery'] }}</span>@endif
                @if($item->seller_delivers)<span class="chip">{{ $t['seller_delivers'] }}</span>@endif
            @endif
        </div>

        @if($far = \Modules\MarketManagement\Lib\OtherCities::line($shop, $t, $item))<div class="muted">&#128230; {{ $far }}</div>@endif
        @if($ownShop)
            <p class="notice">{{ $t['own_shop'] }}</p>
        @elseif($canOrder)
            <form method="post" action="{{ $link('cart/add') }}" class="buy">@csrf
                <input type="hidden" name="item" value="{{ $item->code }}">
                @if($item->colours())
                    <label class="f" for="colour">{{ $t['colour'] }}</label>
                    <select id="colour" name="colour" required>
                        <option value="">{{ $t['choose'] }}</option>
                        @foreach($item->colours() as $c)<option value="{{ $c['name'] }}" @selected(old('colour') === $c['name'])>{{ $c['name'] }}</option>@endforeach
                    </select>
                @endif
                @if($item->sizes())
                    <label class="f" for="size">{{ $t['size'] }}</label>
                    <select id="size" name="size" required>
                        <option value="">{{ $t['choose'] }}</option>
                        @foreach($item->sizes() as $s)<option value="{{ $s }}" @selected(old('size') === $s)>{{ $s }}</option>@endforeach
                    </select>
                @endif
                <label class="f" for="qty">{{ $t['qty'] }}</label>
                <input id="qty" type="number" name="qty" value="{{ old('qty', 1) }}" min="1" max="{{ $item->hasOptions() ? 999 : max(1, (int)$item->quantity) }}" style="max-width:120px">
                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:14px">
                    <button class="btn" type="submit">{{ $t['add_to_cart'] }}</button>
                </div>
            </form>
        @elseif($auction && $auction->isLive())
            <p><a class="btn" href="{{ $openApp }}">{{ $t['bid_in_app'] }}</a></p>
        @elseif($service)
            <p><a class="btn" href="{{ $openApp }}">{{ $item->isQuoteOnly() ? $t['quote_in_app'] : $t['book_in_app'] }}</a></p>
        @elseif($item->status === 'live' && !$shop->acceptsOrders())
            <p class="notice">{{ $t['not_taking_orders'] }}</p>
        @else
            <p class="muted">{{ $t['chat_to_buy'] }}</p>
        @endif

        @if($ownShop)
        @elseif($user)
            <form method="post" action="{{ $link('chat/' . $item->code) }}" style="margin-top:10px">@csrf
                <button class="btn light" type="submit">{{ $t['chat_shop'] }}</button>
            </form>
        @else
            <p style="margin-top:10px"><a class="btn light" href="{{ $link('signin', ['next' => '/i/' . $item->code]) }}">{{ $t['signin_to_chat'] }}</a></p>
        @endif

        @if($item->description)<div style="white-space:pre-line;margin-top:16px">{{ $item->description }}</div>@endif
        @if($strongWarning)
            <div class="danger" style="margin-top:14px"><b>{{ $t['digital_warning_title'] }}</b>{{ $t['digital_warning'] }}</div>
        @else
            <div class="notice" style="margin-top:14px">{{ $service ? $t['stay_safe_service'] : $t['stay_safe'] }}</div>
        @endif
    </div>
</div>
@if($previews->isNotEmpty())
    <h2 style="margin-top:22px">{{ $t['preview'] }}</h2>
    <div style="display:flex;gap:8px;overflow-x:auto">
        @foreach($previews as $p)<img src="{{ $p->url() }}" alt="{{ $t['preview'] }}" loading="lazy" style="height:200px;border-radius:6px;border:1px solid #E3E7E6">@endforeach
    </div>
@endif
@if($more->isNotEmpty())
    <h2 style="margin-top:26px">{{ str_replace(':shop', $shop->name, $t['more_items']) }}</h2>
    <div class="grid">@foreach($more as $it)@include('marketmanagement::site._card', ['it' => $it])@endforeach</div>
@endif
<style>
.item{display:grid;grid-template-columns:1fr;gap:20px}
@media(min-width:820px){.item{grid-template-columns:1.1fr 1fr;align-items:start}}
.gallery .big{width:100%;aspect-ratio:1/1;object-fit:cover;border-radius:6px;background:#EEF1F0;display:block;border:1px solid #E3E7E6}
.thumbs{display:flex;gap:8px;margin-top:8px;overflow-x:auto}
.thumbs button{padding:0;border:1px solid #E3E7E6;border-radius:6px;background:none;cursor:pointer;flex:none}
.thumbs img{width:64px;height:64px;object-fit:cover;border-radius:6px;display:block}
.info{background:#fff;border:1px solid #E3E7E6;border-radius:6px;padding:18px}
</style>
@endsection
