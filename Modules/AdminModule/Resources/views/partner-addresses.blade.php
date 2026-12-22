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
