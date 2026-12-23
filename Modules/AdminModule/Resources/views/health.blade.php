@extends('adminmodule::layouts.master')

@section('title', translate('System health'))

@section('content')
    <div class="main-content">
        <div class="container-fluid">
            <h2 class="fs-22 mb-1">{{ translate('System health') }}</h2>
            <p class="fs-12 text-muted mb-3">{{ translate('Everything E-Ride leans on, checked every minute. Orange: something is away and its fallback is at work. Red: it stops work, and head office is alerted after three minutes.') }}
                @if($health['at']) {{ translate('Last check') }}: {{ now()->setTimestamp($health['at'])->diffForHumans() }}.@endif</p>
            @if($health['stale'])
                <div class="alert alert-danger">{{ translate('The checks have stopped: the scheduled tasks are not running on the server. Trips, payments and searches in rounds depend on them.') }}</div>
            @endif
            <div class="card"><div class="card-body p-0"><div class="table-responsive">
                <table class="table align-middle fs-14 mb-0"><tbody>
                @foreach($health['parts'] as $p)
                    <tr>
                        <td style="width:34px"><i class="bi {{ ['ok' => 'bi-check-circle-fill text-success', 'warn' => 'bi-exclamation-circle-fill text-warning', 'down' => 'bi-x-circle-fill text-danger'][$p['level']] ?? 'bi-circle' }} fs-5"></i></td>
                        <td class="fw-semibold">{{ translate($p['name']) }}</td>
                        <td class="text-muted">{{ $p['text'] }}</td>
                    </tr>
                @endforeach
                </tbody></table>
            </div></div></div>
            <p class="fs-12 text-muted mt-3">@foreach($details as $k => $v){{ $k }}: {{ $v }} &nbsp; @endforeach</p>
            <p class="fs-12 text-muted">{{ translate('For a watcher outside the server (it tells you when the whole server is down), give it this address:') }} <b>{{ url('/health') }}</b></p>
        </div>
    </div>
@endsection
