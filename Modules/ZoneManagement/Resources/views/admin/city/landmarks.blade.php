@extends('adminmodule::layouts.master')

@section('title', $city->name . ': ' . translate('places people name'))

@section('content')
    <div class="main-content">
        <div class="container-fluid">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
                <div>
                    <h2 class="fs-22 mb-1">{{ $city->name }}: {{ translate('places people name') }}</h2>
                    <p class="fs-12 text-muted mb-0">{{ translate('From OpenStreetMap. Untick what is wrong or gone, correct a name by clicking on it, then add them. The search finds them first, and works without Google.') }}</p>
                </div>
                <div class="d-flex gap-2">
                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.cities.show', ['city' => $city->id]) }}">{{ translate('Back') }}</a>
                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.cities.map', ['city' => $city->id, 'again' => 1]) }}">{{ translate('Read the map again') }}</a>
                </div>
            </div>
            @if($error)
                <div class="alert alert-warning">{{ $error }}</div>
            @elseif(!$list)
                <div class="card"><div class="card-body text-center text-muted py-4">{{ translate('Nothing new on the map: all of it is already in E-Ride.') }}</div></div>
            @else
                <form method="POST" action="{{ route('admin.cities.map.add', ['city' => $city->id]) }}" id="osm-form">@csrf
                    <input type="hidden" name="chosen"><input type="hidden" name="names">
                    <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                        <i class="bi bi-search"></i><input type="search" id="osm-q" aria-label="{{ translate('Search') }}" class="form-control form-control-sm" style="width:220px" placeholder="{{ translate('Search') }}">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="osm-all">{{ translate('Tick all') }}</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="osm-none">{{ translate('Untick all') }}</button>
                        <button class="btn btn-sm btn-primary">{{ translate('Add the ticked ones') }} (<span id="osm-n">0</span>)</button>
                    </div>
                    <div class="card"><div class="card-body p-0"><div class="table-responsive" style="max-height:70vh">
                        <table class="table align-middle fs-14 mb-0">
                            <thead class="table-light" style="position:sticky;top:0"><tr><th style="width:40px"></th><th>{{ translate('Name') }}</th><th>{{ translate('What') }}</th><th>{{ translate('Quarter') }}</th><th></th></tr></thead>
                            <tbody>
                            @foreach($list as $row)
                                <tr>
                                    <td><input type="checkbox" class="form-check-input" data-ref="{{ $row['ref'] }}" {{ $row['good'] >= 2 ? 'checked' : '' }}></td>
                                    <td><span contenteditable="true" data-name="{{ $row['name'] }}">{{ $row['name'] }}</span>@if($row['aliases'])<div class="fs-11 text-muted">{{ implode(', ', $row['aliases']) }}</div>@endif</td>
                                    <td>{{ translate($row['what']) }}@if($row['care'] && !$row['known_place']) <span class="badge bg-light text-dark">{{ translate('for emergencies too') }}</span>@endif</td>
                                    <td>{{ $row['area'] }}</td>
                                    <td class="text-end"><a target="_blank" rel="noopener" class="fs-12" href="https://www.openstreetmap.org/?mlat={{ $row['lat'] }}&mlon={{ $row['lng'] }}#map=17/{{ $row['lat'] }}/{{ $row['lng'] }}">{{ translate('See it') }}</a></td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div></div></div>
                </form>
                <p class="fs-12 text-muted mt-2">© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap contributors</a></p>
            @endif
        </div>
    </div>
@endsection

@push('script')
    <script>
        (function () {
            const form = document.getElementById('osm-form');
            if (!form) return;
            const boxes = [...form.querySelectorAll('input[data-ref]')];
            const count = () => document.getElementById('osm-n').textContent = boxes.filter(b => b.checked).length;
            const shown = () => boxes.filter(b => b.closest('tr').style.display !== 'none');
            form.addEventListener('change', count);
            document.getElementById('osm-all').onclick = () => { shown().forEach(b => b.checked = true); count(); };
            document.getElementById('osm-none').onclick = () => { shown().forEach(b => b.checked = false); count(); };
            document.getElementById('osm-q').oninput = e => {
                const q = e.target.value.toLowerCase();
                boxes.forEach(b => { const r = b.closest('tr'); r.style.display = r.textContent.toLowerCase().includes(q) ? '' : 'none'; });
            };
            document.getElementById('osm-q').onkeydown = e => { if (e.key === 'Enter') e.preventDefault(); };
            form.addEventListener('submit', () => {
                const names = {};
                form.querySelectorAll('[data-name]').forEach(n => {
                    const text = n.textContent.trim();
                    if (text && text !== n.dataset.name) names[n.closest('tr').querySelector('[data-ref]').dataset.ref] = text;
                });
                form.chosen.value = JSON.stringify(boxes.filter(b => b.checked).map(b => b.dataset.ref));
                form.names.value = JSON.stringify(names);
            });
            count();
        })();
    </script>
@endpush
