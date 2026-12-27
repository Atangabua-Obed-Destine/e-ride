@extends('adminmodule::layouts.master')

@section('title', translate('Activity button'))

@php($S = \App\StaffActivity\Settings::class)

@section('content')
    <div class="main-content">
        <div class="container-fluid">
            <h2 class="fs-22 mb-1">{{ translate('Activity button') }}</h2>
            <p class="text-muted mb-3" style="max-width: 720px">{{ translate('One button on every page: what waits right now, what is under way and what can wait. It rings for what is urgent until somebody takes it, and each person only sees what their role allows.') }}</p>
            <form method="POST" action="{{ route('admin.activity.settings.save') }}">@csrf
                <div class="card mb-3"><div class="card-body">
                    <h5 class="mb-3">{{ translate('Where it shows') }}</h5>
                    <div class="row g-3">
                        @foreach($S::PANELS as $key => $title)
                            @php($ready = in_array($key, $S::READY, true))
                            <div class="col-md-6 col-xl-4">
                                <div class="d-flex justify-content-between align-items-center gap-3 border rounded p-3 h-100">
                                    <div><div class="fw-semibold">{{ translate($title) }}</div>@if(!$ready)<div class="fs-12 text-muted">{{ translate('Coming next') }}</div>@endif</div>
                                    @if($ready)
                                        <label class="switcher"><input class="switcher_input" type="checkbox" name="panels[{{ $key }}]" value="1" {{ $S::on($key) ? 'checked' : '' }} aria-label="{{ translate($title) }}"><span class="switcher_control"></span></label>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div></div>
                <div class="card mb-3"><div class="card-body">
                    <label class="form-label fw-semibold" for="claim-minutes">{{ translate('How long "I am on it" counts, in minutes') }}</label>
                    <input id="claim-minutes" type="number" name="claim_minutes" class="form-control" style="max-width: 160px" min="2" max="120" required value="{{ $S::claimMinutes() }}">
                    <p class="fs-12 text-muted mt-2 mb-0">{{ translate('A line somebody took stops ringing for the others. If it is still there after this time, or its last minute and a half begins, it rings for everyone again.') }}</p>
                </div></div>
                @can('business_edit')
                    <div class="d-flex justify-content-end"><button class="btn btn-primary">{{ translate('Save') }}</button></div>
                @endcan
            </form>
        </div>
    </div>
@endsection
