@extends('adminmodule::layouts.master')

@section('title', translate('Partner addresses'))

@section('content')
    @php
        $kindNames = [
            'store' => translate('Food & Shops'),
            'bus' => translate('Bus agencies'),
            'company' => translate('Bus companies (head office)'),
            'hotel' => translate('Hotels and guest houses'),
            'market' => translate('Market shops (website)'),
        ];
    @endphp
    <div class="main-content">
        <div class="container-fluid" style="max-width: 1080px">
            <h2 class="fs-22 mb-1">{{ translate('Partner addresses') }}</h2>
            <p class="text-muted mb-3">{{ translate('Each partner has its own address. There, the sign-in page shows the partner, only its staff can sign in, the front page is its public page, and phones install it as an app with the partner name and logo.') }}</p>
            @if ($errors->any())
                <div class="alert alert-danger"><ul class="mb-0 ps-3">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif

            <form action="{{ route('admin.partner-addresses.save') }}" method="POST" class="card mb-3">@csrf
                <div class="card-body">
                    <h5 class="mb-2">{{ translate('Address base') }}</h5>
                    <div class="row g-2 align-items-end">
                        <div class="col-md-7">
                            <label class="form-label" for="base">{{ translate('Partners get name.base') }}</label>
                            <div class="input-group">
                                <span class="input-group-text">name.</span>
                                <input id="base" name="base" class="form-control" value="{{ old('base', $base) }}" placeholder="eride.innovakickstarter.com" autocomplete="off" spellcheck="false">
                            </div>
                            <div class="form-text">{{ translate('Leave empty to switch partner addresses off.') }}</div>
                        </div>
                        <div class="col-md-2"><button type="submit" class="btn btn-primary w-100">{{ translate('Save') }}</button></div>
                    </div>
                    @if($dns)
                        <div class="mt-3 p-2 rounded {{ $dns['ok'] ? 'bg-success bg-opacity-10' : 'bg-warning bg-opacity-10' }}" style="border-radius:6px">
                            @if($dns['ok'])
                                <i class="bi bi-check-circle text-success"></i> {{ translate('DNS ready: every name under :base reaches this server.', ['base' => $base]) }}
                            @else
                                <i class="bi bi-exclamation-triangle text-warning"></i>
                                {{ translate('DNS not ready. Add this record where the domain is managed:') }}
                                <code class="ms-1">*.{{ $base }}</code> A <code>{{ $dns['server'] }}</code>
                            @endif
                            <div class="fs-12 text-muted mt-1">{{ translate('The server also needs a certificate that covers the partner names. The E-Ride team sets it up once.') }}</div>
                        </div>
                    @endif
                </div>
            </form>

            @if($base !== '')
                @php
                    $statusNames = [
                        'not_allowed' => [translate('Not verified or not live'), 'secondary'],
                        'pay' => [translate('Waiting for payment'), 'warning'],
                        'dns' => [translate('Domain not pointing here'), 'warning'],
                        'certificate' => [translate('Certificate on its way'), 'info'],
                        'active' => [translate('Working'), 'success'],
                    ];
                @endphp
                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="mb-1">{{ translate('Own domains for Market shops') }}</h5>
                        <p class="text-muted fs-12 mb-3">{{ translate('An E-Ride Verified shop can open its website on a domain it bought (myshop.cm). It points the domain to :ip (A records for the domain and www), pays the fee in the app, and the certificate comes within about 10 minutes. Until then, and if it stops paying, visitors go to its free address.', ['ip' => $serverIp]) }}</p>
                        <form action="{{ route('admin.partner-addresses.domains') }}" method="POST" class="row g-2 align-items-end mb-3">@csrf
                            <div class="col-md-3">
                                <div class="form-check form-switch mb-2">
                                    <input class="form-check-input" type="checkbox" role="switch" id="domainsOn" name="on" value="1" @checked($domains['on'])>
                                    <label class="form-check-label" for="domainsOn">{{ translate('Shops can use their own domain') }}</label>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="domainFee">{{ translate('Fee (FCFA, 0 = free)') }}</label>
                                <input id="domainFee" name="fee" type="number" min="0" step="500" class="form-control" value="{{ old('fee', $domains['fee']) }}">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="domainMonths">{{ translate('One payment covers (months)') }}</label>
                                <input id="domainMonths" name="months" type="number" min="1" max="36" class="form-control" value="{{ old('months', $domains['months']) }}">
                            </div>
                            <div class="col-md-2"><button type="submit" class="btn btn-primary w-100">{{ translate('Save') }}</button></div>
                        </form>

                        <form action="{{ route('admin.partner-addresses.domain-set') }}" method="POST" class="row g-2 align-items-end mb-3">@csrf
                            <div class="col-md-5">
                                <label class="form-label" for="domainShop">{{ translate('Set a shop\'s domain for it') }}</label>
                                <select id="domainShop" name="shop" class="form-select">
                                    @foreach($marketShops as $id => $name)
                                        <option value="{{ $id }}" @selected(old('shop') == $id)>{{ $name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="domainName">{{ translate('Domain') }}</label>
                                <input id="domainName" name="domain" class="form-control" placeholder="myshop.cm" value="{{ old('domain') }}" autocomplete="off" spellcheck="false">
                            </div>
                            <div class="col-md-2"><button type="submit" class="btn btn-outline-primary w-100">{{ translate('Save') }}</button></div>
                        </form>

                        @if($domainRows->isNotEmpty())
                            <div class="table-responsive">
                                <table class="table align-middle mb-0">
                                    <thead><tr><th>{{ translate('Shop') }}</th><th>{{ translate('Domain') }}</th><th>{{ translate('Status') }}</th><th>{{ translate('Paid until') }}</th><th class="text-end">{{ translate('Actions') }}</th></tr></thead>
                                    <tbody>
                                    @foreach($domainRows as $d)
                                        @php($a = $d['address'])
                                        <tr>
                                            <td class="fw-semibold">{{ $d['name'] }}</td>
                                            <td>
                                                @if($d['status'] === 'active')
                                                    <a href="https://{{ $a->custom_domain }}/" target="_blank" rel="noopener">{{ $a->custom_domain }}</a>
                                                @else
                                                    {{ $a->custom_domain }}
                                                @endif
                                                @if($a->domain_checked_at)
                                                    <div class="fs-12 text-muted">{{ translate('Checked :time', ['time' => $a->domain_checked_at->diffForHumans()]) }}</div>
                                                @endif
                                            </td>
                                            <td><span class="badge bg-{{ $statusNames[$d['status']][1] ?? 'secondary' }}">{{ $statusNames[$d['status']][0] ?? $d['status'] }}</span></td>
                                            <td>
                                                @if($a->domain_free)
                                                    {{ translate('Free (given by E-Ride)') }}
                                                @elseif($a->domain_paid_until)
                                                    {{ $a->domain_paid_until->format('d M Y') }}
                                                @else
                                                    <span class="text-muted">{{ translate('Not paid') }}</span>
                                                @endif
                                            </td>
                                            <td class="text-end text-nowrap">
                                                <form action="{{ route('admin.partner-addresses.domain', $a->id) }}" method="POST" class="d-inline">@csrf
                                                    <button name="action" value="check" class="btn btn-sm btn-outline-secondary">{{ translate('Check DNS') }}</button>
                                                    @if($a->domain_free)
                                                        <button name="action" value="unfree" class="btn btn-sm btn-outline-secondary">{{ translate('Make it paid') }}</button>
                                                    @else
                                                        <button name="action" value="free" class="btn btn-sm btn-outline-primary">{{ translate('Give it free') }}</button>
                                                    @endif
                                                    <button name="action" value="remove" class="btn btn-sm btn-outline-danger"
                                                            onclick="return confirm(@json(translate('The domain stops opening the shop. Its free address keeps working.')))">{{ translate('Remove') }}</button>
                                                </form>
                                            </td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @else
                            <div class="text-muted fs-12">{{ translate('No shop has its own domain yet.') }}</div>
                        @endif
                    </div>
                </div>
            @endif

            <div class="card">
                <div class="card-body">
                    <form class="d-flex flex-wrap gap-2 mb-3" method="GET">
                        <select name="kind" class="form-select" style="max-width: 240px" onchange="this.form.submit()">
                            <option value="">{{ translate('All partners') }}</option>
                            @foreach($kindNames as $k => $label)
                                <option value="{{ $k }}" @selected($kind === $k)>{{ $label }} ({{ $counts[$k] ?? 0 }})</option>
                            @endforeach
                        </select>
                        <input type="search" name="q" value="{{ $q }}" class="form-control" style="max-width: 280px" placeholder="{{ translate('Search a partner') }}">
                        <button class="btn btn-outline-secondary">{{ translate('Search') }}</button>
                    </form>
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead><tr><th>{{ translate('Partner') }}</th><th>{{ translate('Kind') }}</th><th>{{ translate('Address') }}</th><th style="width: 320px">{{ translate('Change the name') }}</th></tr></thead>
                            <tbody>
                            @forelse($rows as $r)
                                @php($a = $r['address'])
                                <tr>
                                    <td class="fw-semibold">{{ $r['name'] }}</td>
                                    <td class="text-muted">{{ $kindNames[$a->kind] ?? $a->kind }}</td>
                                    <td>
                                        @if($base !== '')
                                            <a href="https://{{ $a->slug }}.{{ $base }}/{{ $a->kind === 'market' ? '' : 'login' }}" target="_blank" rel="noopener">{{ $a->slug }}.{{ $base }}</a>
                                            @unless(\App\Lib\PartnerAddresses::covered($a))
                                                <div class="fs-12 text-muted">{{ translate('Opens in a few minutes, once its certificate is ready.') }}</div>
                                            @endunless
                                        @else
                                            <span class="text-muted">{{ $a->slug }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        <form action="{{ route('admin.partner-addresses.rename', $a->id) }}" method="POST" class="d-flex gap-2"
                                              onsubmit="return confirm(@json(translate('The old address stops working, and staff who installed the app must install it again from the new one.')))">@csrf
                                            <input name="slug" value="{{ $a->slug }}" class="form-control form-control-sm" maxlength="40" pattern="[a-z0-9-]{3,40}" spellcheck="false" aria-label="{{ translate('New name for :name', ['name' => $r['name']]) }}">
                                            <button class="btn btn-sm btn-outline-primary">{{ translate('Save') }}</button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-muted text-center py-4">{{ translate('No partner found.') }}</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
