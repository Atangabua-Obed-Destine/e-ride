@extends('marketmanagement::site._layout', ['nav' => 'shop'])

@section('title', $shop->name)
@if($ogImage)
@section('og_image', $ogImage)
@endif

@section('body')
@php($keep = fn(array $change) => $link('', array_merge(['q' => $q, 'cat' => $cat, 'sort' => $sort === 'new' ? null : $sort, 'stock' => $inStock ? 1 : null], $change)))
@if(!$filtered && $pageNo === 1)
    <section class="hero">
        @if($shop->shopfrontUrl())
            <img src="{{ $shop->shopfrontUrl() }}" alt="{{ $shop->name }}" class="hero-img">
        @endif
        <div class="hero-in">
            <h1>{{ $shop->name }}</h1>
            @if($shop->about)<p style="margin:0 0 8px">{{ \Illuminate\Support\Str::limit($shop->about, 280) }}</p>@endif
            <div class="chips">
                @if($shop->isVerified())<span class="chip" style="background:#E8EEFE;color:#1D4ED8;font-weight:700">&#10003; {{ $t['verified'] }}</span>@endif
                @if($shop->venueLabel())<span class="chip">{{ $shop->venueLabel() }}</span>@elseif($shop->area_label)<span class="chip">{{ $shop->area_label }}</span>@endif
                @if($shop->rating_count)<span class="chip">&#9733; {{ str_replace([':rating', ':n'], [number_format($shop->rating, 1), $shop->rating_count], $t['rating']) }}</span>@endif
                @foreach(array_slice($shop->sellsList(), 0, 6) as $s)<span class="chip">{{ $s }}</span>@endforeach
            </div>
            @unless($shop->acceptsOrders())<p class="notice" style="margin:10px 0 0">{{ $t['not_taking_orders'] }}</p>@endunless
        </div>
    </section>
@endif

@if($total > 1)
<form method="get" action="{{ $link('') }}" class="tools" role="search">
    <input type="search" name="q" value="{{ $q }}" placeholder="{{ $t['search_shop'] }}" aria-label="{{ $t['search_shop'] }}" maxlength="80" autocomplete="off">
    @if($cat)<input type="hidden" name="cat" value="{{ $cat }}">@endif
    <select name="sort" aria-label="{{ $t['sort_new'] }}" onchange="this.form.submit()">
        @foreach(['new', 'low', 'high'] as $s)<option value="{{ $s }}" @selected($sort === $s)>{{ $t['sort_' . $s] }}</option>@endforeach
    </select>
    <label class="stock"><input type="checkbox" name="stock" value="1" @checked($inStock) onchange="this.form.submit()"> {{ $t['in_stock'] }}</label>
    <button class="btn" type="submit">{{ $t['search'] }}</button>
</form>
@if(count($categories) > 1)
<nav class="cats" aria-label="{{ $t['all'] }}">
    <a href="{{ $keep(['cat' => null, 'page' => null]) }}" class="{{ $cat ? '' : 'on' }}">{{ $t['all'] }} <span>{{ $total }}</span></a>
    @foreach($categories as $key => $n)
        <a href="{{ $keep(['cat' => $key, 'page' => null]) }}" class="{{ $cat === $key ? 'on' : '' }}">{{ $t['cat_' . $key] ?? ucfirst($key) }} <span>{{ $n }}</span></a>
    @endforeach
</nav>
@endif
@endif

<h2 style="margin-top:6px">{{ $filtered ? str_replace(':n', $found, $t['found']) : ($total === 1 ? $t['one_item'] : str_replace(':n', $total, $t['items'])) }}</h2>
@if($items->isEmpty())
    <p class="muted">{{ $filtered ? ($q !== '' ? str_replace(':q', $q, $t['no_match']) : $t['no_filter_match']) : $t['no_items'] }}</p>
    @if($filtered)<p><a href="{{ $link('') }}">{{ $t['show_all'] }}</a></p>@endif
@else
<div class="grid">
    @foreach($items as $it)
        @include('marketmanagement::site._card', ['it' => $it])
    @endforeach
</div>
@if($more)
    <p style="text-align:center;margin-top:18px"><a class="btn light" href="{{ $keep(['page' => $pageNo + 1]) }}">{{ $t['all_items'] }} &rsaquo;</a></p>
@endif
@endif

<style>
.hero{background:#fff;border:1px solid #E3E7E6;border-radius:6px;overflow:hidden;margin-bottom:18px;display:grid;grid-template-columns:1fr}
.hero-img{width:100%;aspect-ratio:16/6;object-fit:cover;display:block;background:#EEF1F0}
.hero-in{padding:16px}
@media(min-width:800px){.hero:has(.hero-img){grid-template-columns:1.2fr 1fr}.hero-img{aspect-ratio:auto;height:100%;min-height:240px}.hero-in{padding:24px}}
.tools{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:10px}
.tools input[type=search]{flex:1 1 240px;width:auto}
.tools select{width:auto}
.tools .stock{display:flex;gap:6px;align-items:center;font-size:14px}
.cats{display:flex;gap:8px;overflow-x:auto;padding:2px 0 12px;scrollbar-width:none}
.cats::-webkit-scrollbar{display:none}
.cats a{flex:none;border:1px solid #C9D0CF;border-radius:6px;padding:6px 10px;font-size:14px;text-decoration:none;background:#fff}
.cats a span{color:#5F6B69;font-size:12px}
.cats a.on{background:#141417;border-color:#141417;color:#fff}
.cats a.on span{color:#cfd6d5}
</style>
@endsection
