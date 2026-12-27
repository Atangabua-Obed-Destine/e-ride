@extends('adminmodule::layouts.master')

@section('title', translate('Cities'))

@section('content')
    @php($wait = fn($s) => $s === null ? '–' : ($s < 60 ? $s . ' s' : floor($s / 60) . ' min ' . ($s % 60) . ' s'))
    @php($pct = fn($v) => $v === null ? '–' : $v . '%')
    <div class="main-content">
        <div class="container-fluid">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
                <div>
                    <h2 class="fs-22 mb-1">{{ translate('Cities') }}</h2>
                    <p class="fs-12 text-muted mb-0">{{ translate('Each city side by side. Open a city to see what is missing, where drivers are needed, and its own settings.') }}</p>
                </div>
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    @if($permits)
                        <a href="{{ route('admin.cities.papers') }}" class="btn btn-sm btn-warning">{{ translate(key: '{count} driver papers to check', replace: ['count' => $permits]) }}</a>
                    @else
                        <a href="{{ route('admin.cities.papers') }}" class="btn btn-sm btn-outline-secondary">{{ translate('Driver papers') }}</a>
                    @endif
                    <form method="GET"><select name="days" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                        @foreach([1 => 'Today and yesterday', 7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'] as $d => $l)<option value="{{ $d }}" {{ $days === $d ? 'selected' : '' }}>{{ translate($l) }}</option>@endforeach
                    </select></form>
                    <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.cities.index', ['days' => $days, 'export' => 'csv']) }}"><i class="bi bi-download"></i> CSV</a>
                </div>
            </div>

            <div class="card mb-3"><div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table align-middle fs-14 mb-0">
                        <thead class="table-light">
                        <tr>
                            <th>{{ translate('City') }}</th>
                            <th class="text-end">{{ translate('Requests') }}</th>
                            <th class="text-end">{{ translate('Got a driver') }}</th>
                            <th class="text-end">{{ translate('Typical wait') }}</th>
                            <th class="text-end">{{ translate('Fares') }}</th>
                            <th class="text-end">{{ translate('E-Ride earned') }}</th>
                            <th class="text-end">{{ translate('Riders who came back (30 days)') }}</th>
                            <th class="text-end">{{ translate('No driver found') }}</th>
                            <th class="text-end">{{ translate('Drivers: ready / this week / online') }}</th>
                            <th class="text-end">{{ translate('Customers') }}</th>
                            <th class="text-end">{{ translate('Waiting for E-Ride') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @forelse($rows as $r)
                            <tr>
                                <td><a href="{{ route('admin.cities.show', ['city' => $r['id']]) }}" class="fw-semibold">{{ $r['name'] }}</a> @include('zonemanagement::admin.city._state', ['state' => $r['status']])
                                    @if($r['with'])<div class="fs-11 text-muted">{{ translate('with') }} {{ implode(', ', $r['with']) }}</div>@endif</td>
                                <td class="text-end">{{ number_format($r['asked']) }}</td>
                                <td class="text-end {{ $r['served'] !== null && $r['served'] < 70 ? 'text-danger fw-semibold' : '' }}">{{ $pct($r['served']) }}</td>
                                <td class="text-end">{{ $wait($r['wait']) }}</td>
                                <td class="text-end">{{ getCurrencyFormat($r['money']) }}</td>
                                <td class="text-end">{{ getCurrencyFormat($r['earned']) }}</td>
                                <td class="text-end">{{ $pct($r['back']) }}@if($r['riders'])<div class="fs-11 text-muted">{{ translate(key: 'of {count}', replace: ['count' => $r['riders']]) }}</div>@endif</td>
                                <td class="text-end">{{ $r['no_driver'] }}@if($r['not_open'])<div class="fs-11 text-muted">{{ translate(key: '{count} where not open', replace: ['count' => $r['not_open']]) }}</div>@endif</td>
                                <td class="text-end">{{ $r['drivers']['ready'] }} / {{ $r['drivers']['seen'] }} / {{ $r['drivers']['online'] }}</td>
                                <td class="text-end">{{ number_format($r['customers']) }}</td>
                                <td class="text-end">{{ $r['waiting'] ?: '–' }}@if($r['waiting_drivers'])<div class="fs-11 text-muted">{{ translate(key: '{count} drivers', replace: ['count' => $r['waiting_drivers']]) }}</div>@endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="11" class="text-center text-muted py-4">{{ translate('No city yet.') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div></div>

            @if($head)
                @can('zone_edit')
                    <div class="card mb-3" id="look"><div class="card-body">
                        <h5 class="mb-1">{{ translate('Looking at other cities') }}</h5>
                        <p class="fs-12 text-muted">{{ translate('A customer in Bamenda can see what Douala has before going there. Their own city, rides and pickup do not change.') }}</p>
                        <form method="POST" action="{{ route('admin.cities.look') }}">@csrf
                            <div class="row g-3">
                                @foreach([
                                    'explore' => ['Explore, hotels and buses', 'Hotels to write to, places to visit, pharmacies and hospitals, and the buses that go there.'],
                                    'homes' => ['Homes', 'Rooms and houses in another city, for somebody who moves.'],
                                    'jobs' => ['Jobs', 'Jobs in other cities, and alerts for a city one wants to move to.'],
                                    'food' => ['Food & Shops for somebody there', 'Order and pay here, delivered to somebody in another city where E-Ride delivers.'],
                                ] as $key => [$title, $about])
                                    <div class="col-md-6 col-xl-3">
                                        <div class="d-flex justify-content-between gap-3 h-100 border rounded p-3">
                                            <div><div class="fw-semibold">{{ translate($title) }}</div><div class="fs-12 text-muted">{{ translate($about) }}</div></div>
                                            <label class="switcher"><input class="switcher_input" type="checkbox" name="{{ $key }}" value="1" {{ $look[$key] ? 'checked' : '' }} aria-label="{{ translate($title) }}"><span class="switcher_control"></span></label>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                            <div class="d-flex justify-content-end mt-3"><button class="btn btn-primary">{{ translate('Save') }}</button></div>
                        </form>
                    </div></div>
                @endcan
            @endif

            @if($others->isNotEmpty())
                @can('zone_edit')
                    <div class="row g-3">
                        <div class="col-lg-6"><div class="card h-100"><div class="card-body">
                            <h5 class="mb-1">{{ translate('Start another city') }}</h5>
                            <p class="fs-12 text-muted">{{ translate('Nothing changes for customers until you announce or open it.') }}</p>
                            <div class="d-flex gap-2">
                                <select id="city-start" class="form-select js-select">@foreach($others as $c)<option value="{{ route('admin.cities.show', ['city' => $c['id']]) }}">{{ $c['name'] }}</option>@endforeach</select>
                                <button type="button" class="btn btn-primary text-nowrap" onclick="location.href=document.getElementById('city-start').value">{{ translate('Open its page') }}</button>
                            </div>
                        </div></div></div>
                        <div class="col-lg-6"><div class="card h-100"><div class="card-body">
                            <h5 class="mb-1">{{ translate('A town that is not in the list') }}</h5>
                            <form method="POST" action="{{ route('admin.cities.store') }}" class="row g-2">@csrf
                                <div class="col-sm-6"><label class="fs-12 mb-1" style="text-transform:none">{{ translate('Name') }}</label><input name="name" required maxlength="80" class="form-control form-control-sm"></div>
                                <div class="col-sm-6"><label class="fs-12 mb-1" style="text-transform:none">{{ translate('Region') }}</label><select name="region" class="form-select form-select-sm">@foreach(\Modules\BusManagement\Lib\CameroonRegions::REGIONS as $k => $l)<option value="{{ $k }}">{{ translate($l) }}</option>@endforeach</select></div>
                                <div class="col-4"><label class="fs-12 mb-1" style="text-transform:none">{{ translate('Latitude') }}</label><input name="latitude" required inputmode="decimal" class="form-control form-control-sm"></div>
                                <div class="col-4"><label class="fs-12 mb-1" style="text-transform:none">{{ translate('Longitude') }}</label><input name="longitude" required inputmode="decimal" class="form-control form-control-sm"></div>
                                <div class="col-4 d-flex align-items-end"><button class="btn btn-sm btn-outline-primary w-100">{{ translate('Add') }}</button></div>
                            </form>
                        </div></div></div>
                    </div>
                @endcan
            @endif
        </div>
    </div>
@endsection
