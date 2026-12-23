@extends('adminmodule::layouts.master')

@section('title', translate('Driver papers'))

@section('content')
    <div class="main-content">
        <div class="container-fluid">
            <h2 class="fs-22 mb-1">{{ translate('Driver papers') }}</h2>
            <p class="fs-12 text-muted mb-3">{{ translate('Drivers who want to work in a city that asks for its own papers. They get requests there once you accept them.') }}</p>
            @if ($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
            <div class="d-flex gap-2 mb-3">
                @foreach(['waiting' => 'To check', 'approved' => 'Accepted', 'refused' => 'Refused'] as $k => $l)
                    <a class="btn btn-sm {{ $status === $k ? 'btn-primary' : 'btn-outline-secondary' }}" href="{{ route('admin.cities.papers', ['status' => $k]) }}">{{ translate($l) }}</a>
                @endforeach
            </div>
            @forelse($rows as $r)
                @php($papers = json_decode((string)$r->papers, true) ?: [])
                @php($names = collect(\Modules\ZoneManagement\Lib\Cities::get($r->city_id)['papers'] ?? [])->pluck('name', 'key'))
                <div class="card mb-2"><div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between gap-3">
                        <div>
                            <a href="{{ route('admin.driver.show', ['id' => $r->driver_id]) }}" class="fw-semibold">{{ $r->first_name }} {{ $r->last_name }}</a> <span class="text-muted">{{ $r->phone }}</span>
                            <div class="fs-12 text-muted">{{ $r->city }} · {{ \Carbon\Carbon::parse($r->updated_at)->diffForHumans() }}@if($r->valid_until) · {{ translate('valid until') }} {{ $r->valid_until }}@endif</div>
                            <div class="mt-2 d-flex flex-wrap gap-2">
                                @foreach($papers as $key => $p)
                                    <a target="_blank" class="btn btn-sm btn-outline-primary" href="{{ route('admin.cities.paper', ['permit' => $r->id, 'key' => $key]) }}"><i class="bi bi-file-earmark"></i> {{ $names[$key] ?? $key }}@if(!empty($p['number'])) · {{ $p['number'] }}@endif</a>
                                @endforeach
                            </div>
                            @if($r->note)<div class="fs-12 mt-2">{{ $r->note }}</div>@endif
                        </div>
                        @can('zone_edit')
                            <form method="POST" action="{{ route('admin.cities.papers.decide', ['permit' => $r->id]) }}" class="d-flex flex-wrap gap-2 align-items-end">@csrf
                                <div><div class="fs-11 text-muted">{{ translate('Valid until (optional)') }}</div><input type="date" name="valid_until" class="form-control form-control-sm" style="width:auto" value="{{ $r->valid_until }}"></div>
                                <div><div class="fs-11 text-muted">{{ translate('Why, if you refuse') }}</div><input name="note" class="form-control form-control-sm" style="width:220px" maxlength="300"></div>
                                <button name="decision" value="approved" class="btn btn-sm btn-success">{{ translate('Accept') }}</button>
                                <button name="decision" value="refused" class="btn btn-sm btn-outline-danger">{{ translate('Refuse') }}</button>
                            </form>
                        @endcan
                    </div>
                </div></div>
            @empty
                <div class="card"><div class="card-body text-center text-muted py-4">{{ translate('Nothing here.') }}</div></div>
            @endforelse
            {{ $rows->links() }}
        </div>
    </div>
@endsection
