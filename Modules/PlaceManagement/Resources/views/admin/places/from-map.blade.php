@extends('adminmodule::layouts.master')

@section('title', translate('Places from the map'))

@section('content')
    @php($link = fn($with) => route('admin.place.from-map', array_filter(array_merge(['city' => $city['id'] ?? null, 'state' => $state, 'kind' => $kind, 'search' => $search], $with), fn($v) => $v !== null && $v !== '' && $v !== 'all')))
    <div class="main-content">
        <div class="container-fluid">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
                <div>
                    <h2 class="fs-22 mb-1">{{ translate('Places from the map') }}</h2>
                    <p class="fs-12 text-muted mb-0">{{ translate('Hotels, pharmacies, hospitals and sights from OpenStreetMap. Customers see only the ones you say yes to, marked as not verified by E-Ride.') }}</p>
                </div>
                @if($city)
                    @can('place_edit')
                        <form method="POST" action="{{ route('admin.place.from-map.draw') }}" onsubmit="this.querySelector('button').disabled=true">@csrf
                            <input type="hidden" name="city" value="{{ $city['id'] }}">
                            <button class="btn btn-outline-primary">{{ translate(key: 'Bring the places of {city}', replace: ['city' => $city['name']]) }}</button>
                        </form>
                    @endcan
                @endif
            </div>
            @include('placemanagement::admin.places._nav', ['active' => 'from-map'])

            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <form method="GET" class="d-flex flex-wrap gap-2">
                    <input type="hidden" name="state" value="{{ $state }}">
                    <select name="city" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()" aria-label="{{ translate('City') }}">
                        @foreach($cities as $c)<option value="{{ $c['id'] }}" {{ ($city['id'] ?? null) === $c['id'] ? 'selected' : '' }}>{{ $c['name'] }}{{ $c['n'] ? ' (' . number_format($c['n']) . ')' : '' }}</option>@endforeach
                    </select>
                    <input type="search" name="search" value="{{ $search }}" class="form-control form-control-sm" style="width:200px" placeholder="{{ translate('Search') }}" aria-label="{{ translate('Search') }}">
                    <button class="btn btn-sm btn-outline-secondary">{{ translate('Search') }}</button>
                </form>
                <div class="btn-group btn-group-sm">
                    @foreach(['waiting' => 'To check', 'shown' => 'Shown in Explore', 'refused' => 'Refused'] as $k => $l)
                        <a class="btn {{ $state === $k ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ $link(['state' => $k, 'kind' => null]) }}">{{ translate($l) }}</a>
                    @endforeach
                </div>
            </div>
            @if($kinds->count() > 1)
                <ul class="nav nav--tabs p-1 rounded bg-white mb-3 flex-wrap">
                    <li class="nav-item"><a class="nav-link {{ $kind === 'all' ? 'active' : '' }}" href="{{ $link(['kind' => null]) }}">{{ translate('all') }} ({{ number_format($kinds->sum()) }})</a></li>
                    @foreach($kinds as $key => $n)
                        <li class="nav-item"><a class="nav-link {{ $kind === $key ? 'active' : '' }}" href="{{ $link(['kind' => $key]) }}">{{ $categories->firstWhere('key', $key)?->localName(app()->getLocale()) ?? $key }} ({{ number_format($n) }})</a></li>
                    @endforeach
                </ul>
            @endif

            @if($places->isEmpty())
                <div class="card"><div class="card-body text-center text-muted py-5">
                    @if($state === 'waiting')
                        {{ translate(key: 'Nothing to check in {city}. Bring its places from the map with the button above.', replace: ['city' => $city['name'] ?? '']) }}
                    @else
                        {{ translate('Nothing here.') }}
                    @endif
                </div></div>
            @else
                <form method="POST" action="{{ route('admin.place.from-map.decide') }}" id="map-form">@csrf
                    <input type="hidden" name="chosen"><input type="hidden" name="names"><input type="hidden" name="decision">
                    @can('place_edit')
                        <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="map-all">{{ translate('Tick all') }}</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="map-none">{{ translate('Untick all') }}</button>
                            <span class="fs-12 text-muted"><span id="map-n">0</span> {{ translate('ticked') }}</span>
                            @if($state !== 'shown')<button class="btn btn-sm btn-primary" data-say="show">{{ translate('Show in Explore') }}</button>@endif
                            @if($state !== 'refused')<button class="btn btn-sm btn-outline-danger" data-say="refuse">{{ translate('Refuse') }}</button>@endif
                            @if($state !== 'waiting')<button class="btn btn-sm btn-outline-secondary" data-say="wait">{{ translate('Back to check') }}</button>@endif
                        </div>
                    @endcan
                    <div class="card"><div class="card-body p-0"><div class="table-responsive">
                        <table class="table align-middle fs-14 mb-0">
                            <thead class="table-light"><tr><th style="width:40px"></th><th>{{ translate('Name') }}</th><th>{{ translate('What') }}</th><th>{{ translate('Address') }}</th><th>{{ translate('Phone') }}</th><th></th></tr></thead>
                            <tbody>
                            @foreach($places as $p)
                                <tr>
                                    <td><input type="checkbox" class="form-check-input" data-id="{{ $p->id }}" aria-label="{{ $p->name }}"></td>
                                    <td><span contenteditable="{{ auth()->user()->can('place_edit') ? 'true' : 'false' }}" data-name="{{ $p->name }}">{{ $p->name }}</span></td>
                                    <td class="text-nowrap">{{ translate($p->category) }}</td>
                                    <td>{{ $p->address }}</td>
                                    <td class="text-nowrap">{{ $p->phone ?: '–' }}</td>
                                    <td class="text-end text-nowrap">
                                        <a target="_blank" rel="noopener" class="fs-12" href="https://www.openstreetmap.org/?mlat={{ $p->latitude }}&mlon={{ $p->longitude }}#map=17/{{ $p->latitude }}/{{ $p->longitude }}">{{ translate('See it on the map') }}</a>
                                        @can('place_edit') · <a class="fs-12" href="{{ route('admin.place.edit', $p) }}">{{ translate('edit') }}</a>@endcan
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div></div></div>
                </form>
                <div class="d-flex justify-content-between align-items-center flex-wrap mt-2">
                    <p class="fs-12 text-muted mb-0">{{ translate('Click on a name to correct it. To give a place photos and the Verified mark, edit it.') }} © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap contributors</a></p>
                    {!! $places->links() !!}
                </div>
            @endif
        </div>
    </div>
@endsection

@push('script')
    <script>
        (function () {
            const form = document.getElementById('map-form');
            if (!form) return;
            const boxes = [...form.querySelectorAll('input[data-id]')];
            const count = () => { const n = document.getElementById('map-n'); if (n) n.textContent = boxes.filter(b => b.checked).length; };
            form.addEventListener('change', count);
            const all = document.getElementById('map-all'), none = document.getElementById('map-none');
            if (all) all.onclick = () => { boxes.forEach(b => b.checked = true); count(); };
            if (none) none.onclick = () => { boxes.forEach(b => b.checked = false); count(); };
            form.querySelectorAll('[data-name]').forEach(n => n.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); n.blur(); } }));
            form.querySelectorAll('[data-say]').forEach(b => b.addEventListener('click', () => {
                const names = {};
                form.querySelectorAll('[data-name]').forEach(n => {
                    const text = n.textContent.trim();
                    if (text && text !== n.dataset.name) names[n.closest('tr').querySelector('[data-id]').dataset.id] = text;
                });
                form.chosen.value = JSON.stringify(boxes.filter(x => x.checked).map(x => x.dataset.id));
                form.names.value = JSON.stringify(names);
                form.decision.value = b.dataset.say;
            }));
            count();
        })();
    </script>
@endpush
