@php
    $band = $look['color'] ?? '#141417';
    $bandInk = $look['ink'] ?? '#FFFFFF';
    // Sections given inline are escaped already: back to plain text, escaped once below.
    $title = html_entity_decode(trim($__env->yieldContent('title')), ENT_QUOTES | ENT_HTML5);
    $fullTitle = $title !== '' && $title !== $shop->name ? $title . ' · ' . $shop->name : $shop->name;
    $description = html_entity_decode(trim($__env->yieldContent('description')), ENT_QUOTES | ENT_HTML5) ?: trim(($shop->about ?: '') . ($shop->area_label ? ' · ' . $shop->area_label : ''));
@endphp
<!doctype html>
<html lang="{{ $t['lang'] }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $fullTitle }}</title>
<meta name="description" content="{{ \Illuminate\Support\Str::limit($description ?: $shop->name, 160) }}">
@if(!empty($noindex))<meta name="robots" content="noindex">@endif
@isset($canonical)<link rel="canonical" href="{{ $canonical }}">@endisset
<meta property="og:site_name" content="{{ $shop->name }}">
<meta property="og:type" content="@yield('og_type', 'website')">
<meta property="og:title" content="{{ $title !== '' ? $title : $shop->name }}">
<meta property="og:description" content="{{ \Illuminate\Support\Str::limit($description ?: $shop->name, 200) }}">
@isset($canonical)<meta property="og:url" content="{{ $canonical }}">@endisset
@hasSection('og_image')
<meta property="og:image" content="@yield('og_image')">
<meta name="twitter:card" content="summary_large_image">
@endif
@if($shop->logoUrl())<link rel="icon" href="{{ $shop->logoUrl() }}">@endif
<meta name="theme-color" content="{{ $band }}">
<meta name="csrf-token" content="{{ csrf_token() }}">
@yield('head')
<style>
*{box-sizing:border-box}
html{-webkit-text-size-adjust:100%}
body{margin:0;background:#F5F6F6;color:#17201F;font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
a{color:inherit}
img{max-width:100%}
.wrap{max-width:1120px;margin:0 auto;padding:0 16px}
.top{background:{{ $band }};color:{{ $bandInk }}}
.top .wrap{display:flex;align-items:center;gap:12px;min-height:64px;flex-wrap:wrap;padding-top:8px;padding-bottom:8px}
.logo{display:flex;align-items:center;gap:10px;text-decoration:none;min-width:0;flex:1}
.logo img,.logo .ini{width:44px;height:44px;border-radius:6px;object-fit:cover;background:#fff;flex:none}
.logo .ini{display:flex;align-items:center;justify-content:center;color:#141417;font-weight:800;font-size:18px}
.logo b{font-size:18px;line-height:1.2;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.logo small{display:block;font-size:12px;opacity:.85;font-weight:600}
.nav{display:flex;gap:4px;align-items:center;flex-wrap:wrap}
.nav a,.nav button{color:inherit;text-decoration:none;font:inherit;font-size:14px;font-weight:600;padding:8px 10px;border-radius:6px;background:none;border:0;cursor:pointer}
.nav a:hover,.nav button:hover,.nav a.on{background:rgba(255,255,255,.16)}
.nav .count{display:inline-block;min-width:20px;padding:0 6px;border-radius:10px;background:#fff;color:#141417;font-size:12px;text-align:center;margin-left:4px}
.main{padding:20px 0 32px}
.box{background:#fff;border:1px solid #E3E7E6;border-radius:6px;padding:16px}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:46px;padding:0 18px;border-radius:6px;background:#141417;color:#fff;font:inherit;font-weight:700;text-decoration:none;border:0;cursor:pointer}
.btn.light{background:#fff;color:#141417;border:1px solid #C9D0CF}
.btn.wide{width:100%}
.btn[disabled]{opacity:.45;cursor:not-allowed}
.muted{color:#5F6B69;font-size:13px}
.price{font-weight:800}
.badge{display:inline-flex;align-items:center;gap:4px;color:#1D4ED8;font-size:13px;font-weight:700}
.top .badge{color:inherit}
.chips{display:flex;flex-wrap:wrap;gap:6px}
.chip{background:#EEF1F0;border-radius:6px;padding:4px 9px;font-size:12px}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:14px}
@media(max-width:640px){.logo{flex:1 1 100%}.nav{width:100%;flex-wrap:nowrap;overflow-x:auto;scrollbar-width:none;margin:0 -6px}.nav::-webkit-scrollbar{display:none}.nav a,.nav button{white-space:nowrap}}
@media(max-width:520px){.grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.logo b{font-size:16px}.nav a,.nav button{padding:6px 8px;font-size:13px}}
.card{background:#fff;border:1px solid #E3E7E6;border-radius:6px;overflow:hidden;text-decoration:none;display:flex;flex-direction:column}
.card:hover{border-color:#B9C2C0}
.card img,.card .ph{width:100%;aspect-ratio:1/1;object-fit:cover;background:#EEF1F0;display:block}
.card .in{padding:8px 10px 10px}
.card .t{font-size:14px;font-weight:600;overflow:hidden;text-overflow:ellipsis;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;min-height:2.6em;line-height:1.3}
.flash{border-radius:6px;padding:10px 12px;margin-bottom:14px;font-size:14px}
.flash.ok{background:#E7F6EC;color:#14532D;border:1px solid #B7E1C3}
.flash.err{background:#FDECEC;color:#7F1D1D;border:1px solid #F5B5B5}
.notice{background:#FFF6E8;color:#6B3A0B;border-radius:6px;padding:10px 12px;font-size:13px}
.danger{background:#FDECEC;border:1px solid #F5B5B5;color:#7F1D1D;border-radius:6px;padding:12px 14px;font-size:13px}
.danger b{display:block;margin-bottom:4px}
input[type=text],input[type=tel],input[type=password],input[type=search],input[type=number],select,textarea{width:100%;border:1px solid #C9D0CF;border-radius:6px;padding:10px 12px;font:inherit;background:#fff;color:#17201F}
input:focus,select:focus,textarea:focus{outline:2px solid #141417;outline-offset:-1px}
label.f{display:block;font-weight:700;font-size:14px;margin:12px 0 6px}
h1{font-size:24px;line-height:1.25;margin:0 0 6px}
h2{font-size:18px;margin:0 0 10px}
.foot{border-top:1px solid #E3E7E6;background:#fff}
.foot .wrap{display:flex;flex-wrap:wrap;gap:8px 20px;justify-content:space-between;align-items:center;padding-top:16px;padding-bottom:22px}
.foot a{color:#5F6B69;font-size:13px}
.skip{position:absolute;left:-9999px}.skip:focus{left:8px;top:8px;background:#fff;color:#141417;padding:8px;z-index:9}
</style>
</head>
<body>
<a class="skip" href="#main">{{ $t['nav_shop'] }}</a>
<header class="top">
    <div class="wrap">
        <a class="logo" href="{{ $link('') }}">
            @if($shop->logoUrl())
                <img src="{{ $shop->logoUrl() }}" alt="">
            @else
                <span class="ini" aria-hidden="true">{{ mb_strtoupper(mb_substr($shop->name, 0, 1)) }}</span>
            @endif
            <span style="min-width:0"><b>{{ $shop->name }}</b>
                @if($shop->isVerified())<small>&#10003; {{ $t['verified'] }}</small>@elseif($shop->area_label)<small>{{ $shop->area_label }}</small>@endif</span>
        </a>
        <nav class="nav" aria-label="{{ $t['menu'] }}">
            <a href="{{ $link('') }}" class="{{ ($nav ?? '') === 'shop' ? 'on' : '' }}">{{ $t['nav_shop'] }}</a>
            <a href="{{ $link('about') }}" class="{{ ($nav ?? '') === 'about' ? 'on' : '' }}">{{ $t['nav_about'] }}</a>
            <a href="{{ $link('cart') }}" class="{{ ($nav ?? '') === 'cart' ? 'on' : '' }}">{{ $t['nav_cart'] }}@if($cartCount)<span class="count">{{ $cartCount }}</span>@endif</a>
            @if($user)
                <a href="{{ $link('orders') }}" class="{{ ($nav ?? '') === 'orders' ? 'on' : '' }}">{{ $t['nav_orders'] }}</a>
                <a href="{{ $link('messages') }}" class="{{ ($nav ?? '') === 'chats' ? 'on' : '' }}">{{ $t['nav_chats'] }}@if($unread)<span class="count">{{ $unread }}</span>@endif</a>
                <form method="post" action="{{ $link('signout') }}" style="margin:0">@csrf<button type="submit">{{ $t['sign_out'] }}</button></form>
            @else
                <a href="{{ $link('signin', ['next' => '/' . ltrim(substr(request()->path(), strlen(\Modules\MarketManagement\Lib\MarketSite::PREFIX)), '/')]) }}">{{ $t['sign_in'] }}</a>
            @endif
        </nav>
    </div>
</header>
<main id="main" class="main">
    <div class="wrap">
        @yield('body')
    </div>
</main>
<footer class="foot">
    <div class="wrap">
        <span class="muted">{{ $t['contact_inside'] }}</span>
        <a href="{{ \App\Lib\PartnerAddresses::mainUrl() }}/" rel="noopener">{{ $t['runs_on'] }}</a>
    </div>
</footer>
</body>
</html>
