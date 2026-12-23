@extends('adminmodule::layouts.master')

@section('title', $city->name)

@section('content')
    @php($set = $city->settings ?? [])
    @php($off = collect($city->services ?? [])->filter(fn($v) => $v === false)->keys()->all())
    @php($missing = collect($steps)->filter(fn($s) => $s['needed'] && !$s['ok'])->count())
    @php($test = $city->checklist['test'] ?? null)
    @php($running = $test && !empty($test['asked']) && (empty($test['at']) || $test['at'] < $test['asked']))
    @php($pct = fn($v) => $v === null ? '–' : $v . '%')
    @php($started = $city->opened_at !== null)
    <div class="main-content">
        <div class="container-fluid">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
                <div>
                    <a href="{{ route('admin.cities.index') }}" class="fs-12">{{ translate('Cities') }}</a>
                    <h2 class="fs-22 mb-1">{{ $city->name }} @include('zonemanagement::admin.city._state', ['state' => $city->status])</h2>
                    <p class="fs-12 text-muted mb-0">
                        {{ $parts->isNotEmpty() ? translate('With') . ' ' . $parts->pluck('name')->implode(', ') . '. ' : '' }}
                        {{ $started ? translate('Open since') . ' ' . $city->opened_at->format('d/m/Y') . '.' : '' }}
                    </p>
                </div>
                @if($head)
                    <div class="d-flex flex-wrap gap-2">
                        @php($moves = [
                            'listed' => [['preparing', 'Start preparing', 'btn-primary']],
                            'preparing' => [['soon', 'Announce: coming soon', 'btn-outline-primary'], ['open', 'Open the city', 'btn-success'], ['listed', 'Stop preparing', 'btn-outline-secondary']],
                            'soon' => [['open', 'Open the city', 'btn-success'], ['preparing', 'Take the announcement back', 'btn-outline-secondary']],
                            'open' => [['paused', 'Pause new bookings', 'btn-warning']],
                            'paused' => [['open', 'Start again', 'btn-success'], ['preparing', 'Back to preparing', 'btn-outline-secondary']],
                        ][$city->status] ?? [])
                        @foreach($moves as [$to, $label, $class])
                            <form method="POST" action="{{ route('admin.cities.status', ['city' => $city->id]) }}" onsubmit="return confirm(@js(translate($label) . ' · ' . $city->name . '?'))">@csrf
                                <input type="hidden" name="to" value="{{ $to }}">
                                <button class="btn btn-sm {{ $class }}" {{ $to === 'open' && $missing && !($city->status === 'paused' && $started) ? 'disabled' : '' }}>{{ translate($label) }}</button>
                            </form>
                        @endforeach
                    </div>
                @endif
            </div>
            @if ($errors->any())
                <div class="alert alert-danger"><ul class="mb-0 ps-3">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif

            <div class="row g-3">
                <div class="col-xl-7">
                    {{-- ---------------------------------------------------------- steps --}}
                    <div class="card mb-3"><div class="card-body">
                        <h5 class="mb-1">{{ $started ? translate('Is everything still in place?') : translate('Before it opens') }}</h5>
                        <p class="fs-12 text-muted">{{ $missing ? translate(key: '{count} steps to go. The city opens only when each one is green.', replace: ['count' => $missing]) : translate('Every needed step is done.') }}</p>
                        @foreach($steps as $s)
                            <div class="border-top py-2" id="step-{{ $s['key'] }}">
                                <div class="d-flex gap-2">
                                    <i class="bi {{ $s['ok'] ? 'bi-check-circle-fill text-success' : ($s['needed'] ? 'bi-circle text-danger' : 'bi-circle text-muted') }} fs-5"></i>
                                    <div class="flex-grow-1">
                                        <div class="fw-semibold">{{ translate($s['title']) }}</div>
                                        <div class="fs-12 text-muted">{{ $s['text'] }}</div>
                                        @can('zone_edit')
                                            <div class="mt-1">
                                                @if(in_array($s['key'], ['authorisation', 'papers'], true))
                                                    <form method="POST" action="{{ route('admin.cities.say', ['city' => $city->id, 'step' => $s['key']]) }}" class="d-flex flex-wrap gap-2 align-items-end">@csrf
                                                        @if($s['ok'])
                                                            <button name="undo" value="1" class="btn btn-sm btn-link p-0">{{ translate('Take it back') }}</button>
                                                        @else
                                                            <div style="min-width:340px"><div class="fs-11 text-muted">{{ $s['key'] === 'authorisation' ? translate('Reference and date of the authorisation') : translate('For example: QR code from the council, door number. Or: none') }}</div>
                                                                <input name="note" required maxlength="300" class="form-control form-control-sm"></div>
                                                            <button class="btn btn-sm btn-outline-primary">{{ translate('Confirm') }}</button>
                                                        @endif
                                                    </form>
                                                @elseif($s['key'] === 'area' && !$city->zone_id)
                                                    <form method="POST" action="{{ route('admin.cities.area', ['city' => $city->id]) }}" class="d-flex flex-wrap gap-2 align-items-center">@csrf
                                                        <span class="fs-12">{{ translate('Everything within') }}</span>
                                                        <input type="number" name="km" value="7" min="2" max="20" step="0.5" class="form-control form-control-sm" style="width:80px"> <span class="fs-12">{{ translate('km of each centre') }}</span>
                                                        <button class="btn btn-sm btn-outline-primary">{{ translate('Make the area') }}</button>
                                                        <a class="fs-12" href="{{ route('admin.zone.index') }}">{{ translate('or draw it by hand') }}</a>
                                                    </form>
                                                @elseif($s['key'] === 'area')
                                                    <a class="fs-12" href="{{ route('admin.zone.edit', ['id' => $city->zone_id]) }}">{{ translate('See it on the map') }}</a>
                                                @elseif($s['key'] === 'fares' && $city->zone_id)
                                                    @if(!$s['ok'] && $others->isNotEmpty())
                                                        <form method="POST" action="{{ route('admin.cities.fares', ['city' => $city->id]) }}" class="d-flex flex-wrap gap-2 align-items-center">@csrf
                                                            <span class="fs-12">{{ translate('Copy from') }}</span>
                                                            <select name="from" class="form-select form-select-sm" style="width:auto">@foreach($others as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach</select>
                                                            <input type="number" name="percent" value="0" min="-50" max="100" step="1" class="form-control form-control-sm" style="width:80px"><span class="fs-12">%</span>
                                                            <button class="btn btn-sm btn-outline-primary">{{ translate('Copy the prices') }}</button>
                                                        </form>
                                                    @endif
                                                    <a class="fs-12" href="{{ route('admin.fare.trip.index') }}">{{ translate('Trip fares') }}</a> · <a class="fs-12" href="{{ route('admin.fare.parcel.index') }}">{{ translate('Parcel fares') }}</a>
                                                @elseif($s['key'] === 'landmarks')
                                                    <a class="btn btn-sm btn-outline-primary d-inline-flex" href="{{ route('admin.cities.map', ['city' => $city->id]) }}">{{ translate('Bring them from the map') }}</a>
                                                @elseif($s['key'] === 'emergency')
                                                    <a class="fs-12" href="{{ route('admin.cities.map', ['city' => $city->id]) }}">{{ translate('Bring them from the map') }}</a> · <a class="fs-12" href="{{ route('admin.place.index') }}">{{ translate('Places') }}</a>
                                                @elseif($s['key'] === 'manager' && $head)
                                                    <a class="fs-12" href="{{ route('admin.employee.index') }}">{{ translate('Employees') }}</a>
                                                @elseif($s['key'] === 'drivers')
                                                    <a class="fs-12" href="{{ route('admin.driver.index') }}">{{ translate('Drivers') }}</a>
                                                @endif
                                            </div>
                                        @endcan
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div></div>

                    {{-- ---------------------------------------------------------- rehearsal --}}
                    <div class="card mb-3" id="rehearsal"><div class="card-body">
                        <div class="d-flex justify-content-between align-items-center gap-2">
                            <div><h5 class="mb-1">{{ translate('Rehearsal') }}</h5>
                                <p class="fs-12 text-muted mb-0">{{ translate('E-Ride does what a customer there would do: search, prices of every vehicle, a parcel, food, an emergency, a far town. Nothing it does is kept.') }}</p></div>
                            @can('zone_edit')
                                <form method="POST" action="{{ route('admin.cities.rehearse', ['city' => $city->id]) }}">@csrf<button class="btn btn-sm btn-outline-primary text-nowrap" {{ $running ? 'disabled' : '' }}>{{ $running ? translate('Running…') : translate('Rehearse') }}</button></form>
                            @endcan
                        </div>
                        @if(!empty($test['lines']))
                            <table class="table table-sm align-middle fs-14 mt-3 mb-0"><tbody>
                            @foreach($test['lines'] as $l)
                                <tr><td style="width:28px"><i class="bi {{ $l['ok'] ? 'bi-check-circle-fill text-success' : ($l['needed'] ? 'bi-x-circle-fill text-danger' : 'bi-exclamation-circle text-warning') }}"></i></td>
                                    <td>{{ translate($l['what']) }}</td><td class="text-muted">{{ $l['text'] }}</td><td class="text-end text-muted fs-12">{{ $l['ms'] !== null ? $l['ms'] . ' ms' : '' }}</td></tr>
                            @endforeach
                            </tbody></table>
                            <div class="fs-12 text-muted mt-2">{{ $test['at'] ?? '' }}</div>
                        @endif
                    </div></div>
                </div>

                <div class="col-xl-5">
                    {{-- ---------------------------------------------------------- numbers --}}
                    @if($numbers)
                        <div class="card mb-3"><div class="card-body">
                            <h5>{{ translate('Last 7 days') }}</h5>
                            <div class="row g-2 text-center">
                                @foreach([['Requests', $numbers['asked']], ['Got a driver', $pct($numbers['served'])], ['Typical wait', $numbers['wait'] === null ? '–' : round($numbers['wait'] / 60, 1) . ' min'], ['Riders who came back', $pct($numbers['back'])],
                                    ['Drivers online', $numbers['drivers']['online']], ['Waiting for E-Ride', $numbers['waiting'] + $numbers['waiting_drivers']]] as [$l, $v])
                                    <div class="col-4"><div class="border rounded p-2"><div class="fs-5 fw-semibold">{{ $v }}</div><div class="fs-11 text-muted">{{ translate($l) }}</div></div></div>
                                @endforeach
                            </div>
                        </div></div>
                    @endif
                    <div class="card mb-3"><div class="card-body">
                        <h5 class="mb-1">{{ translate('Where nobody came') }}</h5>
                        <p class="fs-12 text-muted">{{ translate(key: '{count} requests without a driver in 30 days: where, and at what time. Look for drivers there first.', replace: ['count' => $gaps['total']]) }}</p>
                        @foreach($gaps['places'] as $name => $n)
                            <div class="d-flex justify-content-between border-top py-1 fs-14"><span>{{ $name }}</span><b>{{ $n }}</b></div>
                        @endforeach
                        @if($gaps['total'])
                            @php($max = max(1, ...$gaps['hours']))
                            <div class="d-flex align-items-end gap-1 mt-3" style="height:70px" role="img" aria-label="{{ translate('By hour of the day') }}">
                                @foreach($gaps['hours'] as $h => $n)<div class="flex-fill bg-primary" style="height:{{ max(2, round(66 * $n / $max)) }}px;opacity:{{ $n ? 1 : .2 }};border-radius:2px" title="{{ $h }}h: {{ $n }}"></div>@endforeach
                            </div>
                            <div class="d-flex justify-content-between fs-11 text-muted"><span>0h</span><span>6h</span><span>12h</span><span>18h</span><span>23h</span></div>
                        @endif
                    </div></div>

                    {{-- ---------------------------------------------------------- settings --}}
                    @can('zone_edit')
                        @if(!\Modules\ZoneManagement\Lib\AdminCity::isManager())
                            <div class="card mb-3"><div class="card-body">
                                <h5 class="mb-1">{{ translate('How this city works') }}</h5>
                                <p class="fs-12 text-muted">{{ translate('Leave a field empty to do as everywhere else.') }}</p>
                                <form method="POST" action="{{ route('admin.cities.settings', ['city' => $city->id]) }}" class="row g-2">@csrf
                                    @php($field = fn($name, $label, $value, $type = 'text', $more = '') => '<div class="col-sm-6"><label class="fs-12 mb-1" style="text-transform:none">' . e(translate($label)) . '</label><input name="' . $name . '" type="' . $type . '" class="form-control form-control-sm" value="' . e($value) . '" ' . $more . '></div>')
                                    {!! $field('search_km', 'Drivers are searched up to (km)', $set['search_km'] ?? '', 'number', 'step="0.5" min="1" max="40"') !!}
                                    {!! $field('search_first_km', 'The first drivers within (km)', $set['search_first_km'] ?? '', 'number', 'step="0.5" min="0.5" max="10"') !!}
                                    {!! $field('food_max_km', 'Food and shops delivered up to (km)', $set['food_max_km'] ?? '', 'number', 'step="0.5" min="1" max="40"') !!}
                                    {!! $field('completion_radius_m', 'A ride ends within (metres of the destination)', $set['completion_radius_m'] ?? '', 'number', 'min="20" max="5000"') !!}
                                    {!! $field('explore_km', 'Explore looks within (km)', $set['explore_km'] ?? '', 'number', 'step="0.5" min="1" max="50"') !!}
                                    {!! $field('driver_target', 'Drivers needed before opening', $set['driver_target'] ?? '', 'number', 'min="1" placeholder="' . \Modules\ZoneManagement\Service\CityOpening::DRIVERS . '"') !!}
                                    {!! $field('support_phone', 'Support phone', $set['support_phone'] ?? '') !!}
                                    {!! $field('support_whatsapp', 'Support WhatsApp', $set['support_whatsapp'] ?? '') !!}
                                    {!! $field('landmark', 'Homes show their distance to', $set['landmark'] ?? '') !!}
                                    {!! $field('name_fr', 'Name in French', $city->name_fr) !!}
                                    {!! $field('aliases', 'Other names people write', implode(', ', $city->aliases ?? [])) !!}
                                    {!! $field('reach_km', 'The city reaches (km from its centre)', $city->reach_km, 'number', 'step="0.5" min="2" max="40"') !!}
                                    {!! $field('route_factor', 'Roads are longer than a straight line by', $city->route_factor, 'number', 'step="0.01" min="1" max="2.5" placeholder="1.36"') !!}
                                    {!! $field('speed_kmh', 'Usual speed (km/h)', $city->speed_kmh, 'number', 'step="0.5" min="5" max="90" placeholder="21"') !!}
                                    <div class="col-12"><label class="fs-12 mb-1" style="text-transform:none">{{ translate('Neighbourhoods, one per line') }}</label><textarea name="neighbourhoods" rows="4" class="form-control form-control-sm">{{ $set['neighbourhoods'] ?? '' }}</textarea></div>
                                    <div class="col-12"><label class="fs-12 mb-1" style="text-transform:none">{{ translate('What Explore says about emergencies') }}</label><textarea name="emergency_note" rows="2" class="form-control form-control-sm">{{ $set['emergency_note'] ?? '' }}</textarea></div>
                                    <div class="col-12"><div class="fs-12 mb-1">{{ translate('Services in this city') }}</div>
                                        @foreach(\Modules\ZoneManagement\Lib\CitySettings::SERVICES as $s)
                                            <label class="me-3 fs-14" style="text-transform:none"><input type="checkbox" class="form-check-input" name="services[]" value="{{ $s }}" {{ in_array($s, $off, true) ? '' : 'checked' }}> {{ translate(['ride' => 'Rides', 'parcel' => 'Parcels', 'move' => 'Moves', 'food' => 'Food and shops', 'emergency' => 'Emergency rides', 'market' => 'Market', 'jobs' => 'Jobs', 'bus' => 'Bus', 'hotels' => 'Hotels', 'homes' => 'Homes', 'explore' => 'Explore', 'tours' => 'Tours'][$s]) }}</label>
                                        @endforeach
                                    </div>
                                    <div class="col-12 border-top pt-2"><div class="fs-12 mb-1">{{ translate('Drivers from another city') }}</div>
                                        <select name="visiting_drivers" class="form-select form-select-sm" style="max-width:340px">
                                            <option value="allowed">{{ translate('May work here as they are') }}</option>
                                            <option value="approval" {{ ($set['visiting_drivers'] ?? '') === 'approval' ? 'selected' : '' }}>{{ translate('Only once we accept their papers for this city') }}</option>
                                        </select></div>
                                    <div class="col-12"><div class="fs-12 mb-1">{{ translate('Papers this city asks of drivers (they send a photo of each in the app)') }}</div>
                                        @foreach(array_pad(array_column($city->driver_papers ?? [], 'name'), max(3, count($city->driver_papers ?? []) + 1), '') as $n)
                                            <input name="paper_name[]" value="{{ $n }}" maxlength="80" class="form-control form-control-sm mb-1" placeholder="{{ translate('For example: city registration card (QR code)') }}">
                                        @endforeach
                                    </div>
                                    @if($near->isNotEmpty() || $parts->isNotEmpty())
                                        <div class="col-12 border-top pt-2"><input type="hidden" name="parts_shown" value="1"><div class="fs-12 mb-1">{{ translate('Towns served as one with this city (same rides, same opening)') }}</div>
                                            @foreach($parts->concat($near) as $p)
                                                <label class="me-3 fs-14" style="text-transform:none"><input type="checkbox" class="form-check-input" name="parts[]" value="{{ $p->id }}" {{ $p->parent_id === $city->id ? 'checked' : '' }}> {{ $p->name }}</label>
                                            @endforeach
                                        </div>
                                    @endif
                                    <div class="col-12"><button class="btn btn-sm btn-primary">{{ translate('Save') }}</button></div>
                                </form>
                            </div></div>
                        @endif
                    @endcan
                    @if(!empty($city->checklist['moves']))
                        <div class="card"><div class="card-body">
                            <h5>{{ translate('What changed') }}</h5>
                            @foreach($city->checklist['moves'] as $m)
                                <div class="border-top py-1 fs-12">{{ substr($m['at'], 0, 16) }} · {{ $m['by'] }}: @include('zonemanagement::admin.city._state', ['state' => $m['from']]) → @include('zonemanagement::admin.city._state', ['state' => $m['to']])</div>
                            @endforeach
                        </div></div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection

@if($running)
    @push('script')
        <script>setTimeout(() => location.reload(), 15000);</script>
    @endpush
@endif
