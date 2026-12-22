{{--
    The partner's own app (App\Lib\PartnerAddresses, posinnova's pwa_head + pwa_install).

    part = head:   on the partner's own address, the manifest, icons and the offline worker.
    part = button: "Install the app". On the partner's address it opens the phone's install prompt
                   (or says how, on an iPhone). On E-Ride's own address it opens the partner's address,
                   where the app installs. Hidden when addresses are off or the app is already open
                   as an app. Params: $kind + $owner (the portal's partner), $style (icon | wide).
--}}
@php
    $onHost = !empty($hostPartner);
@endphp
@if(($part ?? 'button') === 'head')
    @if($onHost)
        <link rel="manifest" href="{{ url('app.webmanifest') }}">
        <link rel="apple-touch-icon" href="{{ url('app-icon/192.png') }}">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-title" content="{{ $hostPartner['short'] }}">
        <script>
            if ('serviceWorker' in navigator) {
                window.addEventListener('load', function () { navigator.serviceWorker.register(@json(url('partner-sw.js')), {scope: '/'}).catch(function () {}); });
            }
        </script>
    @endif
@else
    @php
        $target = null;
        if (!$onHost && isset($kind, $owner) && $owner && \App\Lib\PartnerAddresses::on()) {
            $address = \App\Lib\PartnerAddresses::for($kind, $owner);
            $target = $address && \App\Lib\PartnerAddresses::covered($address) ? \App\Lib\PartnerAddresses::url($address, 'login?install=1') : null;
            $targetHost = $address ? \App\Lib\PartnerAddresses::hostOf($address) : null;
        }
        $style ??= 'icon';
    @endphp
    @if($onHost)
        @if($style === 'wide')
            <button type="button" class="pi-install-wide" data-pi-install hidden>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="6" y="2.5" width="12" height="19" rx="2"/><path d="M12 7v7M9 11l3 3 3-3"/></svg>
                {{ translate('Install the app on this device') }}
            </button>
        @else
            <button type="button" class="btn btn-sm text-white-50 px-1" data-pi-install hidden title="{{ translate('Install the app') }}" aria-label="{{ translate('Install the app') }}"><i class="bi bi-phone fs-5" aria-hidden="true"></i></button>
        @endif
        @once
            <script>
                (function () {
                    var standalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
                    var ios = /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
                    var prompt = null;
                    var howIos = @json(translate('On this iPhone or iPad: open this page in Safari, tap Share, then Add to Home Screen.'));
                    var howOther = @json(translate('Open the browser menu (the three dots) and choose Install app or Add to Home screen.'));
                    function buttons() { return document.querySelectorAll('[data-pi-install]'); }
                    function show() { if (!standalone) buttons().forEach(function (b) { b.hidden = false; }); }
                    window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); prompt = e; show(); });
                    window.addEventListener('appinstalled', function () { buttons().forEach(function (b) { b.hidden = true; }); });
                    document.addEventListener('click', function (e) {
                        var b = e.target.closest('[data-pi-install]');
                        if (!b) return;
                        if (prompt) { prompt.prompt(); prompt.userChoice.finally(function () { prompt = null; }); return; }
                        alert(ios ? howIos : howOther);
                    });
                    document.addEventListener('DOMContentLoaded', function () {
                        if (ios) show();
                        // Sent here to install (?install=1): the button stands out, and says how when the browser has no prompt.
                        if (/[?&]install=1/.test(location.search) && !standalone) {
                            setTimeout(function () {
                                show();
                                buttons().forEach(function (b) { b.classList.add('pi-install-ask'); });
                            }, 1500);
                        }
                    });
                })();
            </script>
            <style>
                [data-pi-install][hidden] { display: none !important; }
                .pi-install-wide { width: 100%; display: inline-flex; align-items: center; justify-content: center; gap: 8px; height: 44px; margin-top: 12px; border: 1px solid #cfd5da; border-radius: 6px; background: #fff; color: #17191c; font: inherit; font-weight: 700; font-size: 14px; cursor: pointer; }
                .pi-install-wide:hover { border-color: #17191c; }
                .pi-install-ask { animation: pi-install-pulse 1.2s ease-in-out 3; }
                @keyframes pi-install-pulse { 50% { box-shadow: 0 0 0 4px rgba(224, 32, 32, .35); } }
            </style>
        @endonce
    @elseif($target)
        <a href="{{ $target }}" target="_blank" rel="noopener" class="btn btn-sm text-white-50 px-1"
           title="{{ translate('Your own address: :host. Open it to install your app.', ['host' => $targetHost]) }}"
           aria-label="{{ translate('Install the app') }}"><i class="bi bi-phone fs-5" aria-hidden="true"></i></a>
    @endif
@endif
