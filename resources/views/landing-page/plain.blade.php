{{-- The quiet layout of the website: policies, closing an account. Same colours and look as the home page. $t, $theme, $pages --}}
@php
    $img = fn(string $f) => dynamicAsset(path: 'public/assets/landing/' . $f);
    $langUrl = fn(string $l) => request()->isMethod('get') ? request()->fullUrlWithQuery(['lang' => $l]) : url()->current() . '?lang=' . $l;
    $light = '--bg:#FAF7F4;--ink:#141416;--muted:#55565F;--surface:#FFFFFF;--line:#E6E0DA;--link:#C41A1A;--toggle:rgba(20,20,22,.06);--on:#141416;--on-ink:#FFFFFF;--mark:#FFE58A;--mark-ink:#141416;--warn:#FFF4D6;--warn-ink:#5B4300;--bad:#FDE8E7;--bad-ink:#8F1414;--field:#FFFFFF;--fieldline:#A79F97';
@endphp
<!doctype html>
<html lang="{{ $t->lang }}" data-theme="{{ $theme }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title') | E-Ride</title>
@hasSection('noindex')<meta name="robots" content="noindex">@endif
<link rel="icon" href="{{ $favicon }}">
<link rel="alternate" hreflang="en" href="{{ url()->current() }}?lang=en">
<link rel="alternate" hreflang="fr" href="{{ url()->current() }}?lang=fr">
<style>
*{box-sizing:border-box}
:root{--bg:#141416;--ink:#FFFFFF;--muted:#B9B9C2;--surface:#1F1F24;--line:rgba(255,255,255,.12);--link:#FF8A82;--toggle:rgba(255,255,255,.08);--on:#FFFFFF;--on-ink:#141416;--mark:#6B5200;--mark-ink:#FFF3C4;--warn:#3A2E08;--warn-ink:#FFE9A8;--bad:#3A1517;--bad-ink:#FFC9C5;--field:#17171B;--fieldline:rgba(255,255,255,.4)}
:root[data-theme=light]{ {!! $light !!} }
@media (prefers-color-scheme:light){:root[data-theme=auto]{ {!! $light !!} }}
.logo-light{display:none}
:root[data-theme=light] .logo-dark{display:none}:root[data-theme=light] .logo-light{display:block}
@media (prefers-color-scheme:light){:root[data-theme=auto] .logo-dark{display:none}:root[data-theme=auto] .logo-light{display:block}}
html{-webkit-text-size-adjust:100%;scroll-behavior:smooth;scroll-padding-top:16px}
@media (prefers-reduced-motion:reduce){html{scroll-behavior:auto}}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.6 Inter,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;overflow-wrap:break-word}
a{color:var(--link)}a:focus-visible,button:focus-visible,input:focus-visible{outline:3px solid var(--link);outline-offset:2px}
.wrap{max-width:1080px;margin:0 auto;padding:0 20px}
.top{display:flex;align-items:center;justify-content:space-between;gap:16px;padding-top:18px;padding-bottom:18px}
.top img{height:28px;width:auto}
.lang{display:flex;border-radius:6px;background:var(--toggle);padding:3px}
.lang a{min-height:38px;min-width:46px;padding:0 10px;border-radius:4px;font-size:13px;font-weight:800;display:flex;align-items:center;justify-content:center;color:var(--muted);text-decoration:none}
.lang a.on{background:var(--on);color:var(--on-ink)}
h1{margin:22px 0 8px;font-size:clamp(28px,6vw,42px);line-height:1.12;letter-spacing:-.02em}
.note{color:var(--muted);margin:0 0 18px}
.flash{border-radius:6px;padding:12px 14px;margin:14px 0;background:var(--warn);color:var(--warn-ink)}
.flash.bad{background:var(--bad);color:var(--bad-ink)}.flash a{color:inherit}
.card{background:var(--surface);border:1px solid var(--line);border-radius:6px;padding:20px;margin:16px 0}
.text{max-width:760px}
.text h2{margin:38px 0 8px;font-size:22px;line-height:1.25;letter-spacing:-.01em}.text h3{margin:24px 0 6px;font-size:17px}
.text p{margin:0 0 12px}.text ul,.text ol{margin:0 0 14px;padding-left:22px}.text li{margin:0 0 7px}
.text table{border-collapse:collapse;width:100%;font-size:15px;display:block;overflow-x:auto}.text td,.text th{border:1px solid var(--line);padding:8px 10px;text-align:left;vertical-align:top}
.text img{max-width:100%;height:auto}
mark{background:var(--mark);color:var(--mark-ink);padding:0 3px;border-radius:3px}
.cols{display:grid;grid-template-columns:240px minmax(0,1fr);gap:44px;align-items:start}
.toc{position:sticky;top:16px;font-size:14px;max-height:calc(100vh - 32px);overflow:auto}
.toc b{display:block;margin-bottom:6px}.toc a{display:block;padding:6px 0;color:var(--muted);text-decoration:none;line-height:1.35}.toc a:hover{color:var(--ink)}
@media (max-width:860px){.cols{display:block}.toc{position:static;max-height:none;background:var(--surface);border:1px solid var(--line);border-radius:6px;padding:14px 16px}}
label.f{display:block;font-weight:700;margin:14px 0 6px}
input[type=tel],input[type=password]{width:100%;min-height:50px;border-radius:6px;border:1px solid var(--fieldline);background:var(--field);color:var(--ink);font:inherit;padding:0 14px}
.pick{display:flex;gap:10px;align-items:center;min-height:46px;cursor:pointer}.pick input{width:20px;height:20px;accent-color:#E02020}
.btn{display:inline-flex;align-items:center;justify-content:center;min-height:50px;padding:0 22px;border-radius:6px;border:0;background:#D11C1C;color:#fff;font:inherit;font-weight:700;cursor:pointer;text-decoration:none}
.btn.line{background:transparent;color:var(--ink);border:1.5px solid var(--fieldline)}
.row{display:flex;gap:12px;flex-wrap:wrap;margin-top:18px}
footer{border-top:1px solid var(--line);margin-top:60px;padding:22px 0 40px;font-size:14px;color:var(--muted)}
footer .wrap{display:flex;gap:4px 20px;flex-wrap:wrap}footer a,footer span{color:inherit;padding:8px 0}
</style>
</head>
<body>
<header class="wrap top">
    <a href="{{ url('/') }}" aria-label="E-Ride"><img class="logo-dark" src="{{ $img('logo-on-dark.png') }}" alt="E-Ride"><img class="logo-light" src="{{ $img('logo-on-light.png') }}" alt="E-Ride"></a>
    <span class="lang"><a href="{{ $langUrl('en') }}" hreflang="en" @class(['on' => $t->lang === 'en']) @if($t->lang === 'en') aria-current="true" @endif>EN</a><a href="{{ $langUrl('fr') }}" hreflang="fr" @class(['on' => $t->lang === 'fr']) @if($t->lang === 'fr') aria-current="true" @endif>FR</a></span>
</header>
<main class="wrap">@yield('body')</main>
<footer><div class="wrap">
    <a href="{{ url('/') }}">{{ $t('home') }}</a>
    @foreach($pages as $path => $name)<a href="{{ url($path) }}">{{ $t($name) }}</a>@endforeach
    <a href="{{ route('close-account') }}">{{ $t('close') }}</a>
    <a href="{{ route('contact-us') }}">{{ $t('contact') }}</a>
    <span>&copy; {{ date('Y') }} E-Ride. {{ $t('rights') }}</span>
</div></footer>
</body>
</html>
