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
                @php($ask = $S::ask())
                <div class="card mb-3"><div class="card-body">
                    <div class="d-flex justify-content-between align-items-start gap-3">
                        <div><h5 class="mb-1">{{ translate('Ask E-Ride, for staff') }}</h5>
                            <p class="fs-12 text-muted mb-0" style="max-width: 640px">{{ translate('The ready questions in the button always work: E-Ride answers them from its own numbers. With this on, staff can also write a question in their own words. It uses the same AI as the assistant in the app, which never gets a customer\'s name or phone, and only knows what that person may see.') }}</p></div>
                        <label class="switcher flex-shrink-0"><input class="switcher_input" type="checkbox" name="ask" value="1" {{ $ask['on'] ? 'checked' : '' }} aria-label="{{ translate('Ask E-Ride, for staff') }}"><span class="switcher_control"></span></label>
                    </div>
                    <div class="row g-3 mt-1" style="max-width: 640px">
                        <div class="col-sm-6"><label class="form-label fw-semibold" for="ask-person">{{ translate('Own questions a day, for each person') }}</label>
                            <input id="ask-person" type="number" name="ask_person" class="form-control" min="1" max="200" required value="{{ $ask['person'] }}"></div>
                        <div class="col-sm-6"><label class="form-label fw-semibold" for="ask-day">{{ translate('Own questions a day, all teams together') }}</label>
                            <input id="ask-day" type="number" name="ask_day" class="form-control" min="1" max="5000" required value="{{ $ask['day'] }}"></div>
                    </div>
                </div></div>
                @can('business_edit')
                    <div class="d-flex justify-content-end"><button class="btn btn-primary">{{ translate('Save') }}</button></div>
                @endcan
            </form>
        </div>
    </div>
@endsection
