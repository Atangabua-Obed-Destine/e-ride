@extends('adminmodule::layouts.master')

@section('title', translate('Closing an account'))

@section('content')
    <div class="main-content">
        <div class="container-fluid" style="max-width: 860px">
            <h2 class="fs-22 mb-3">{{ translate('Closed accounts') }}</h2>
            @include('usermanagement::admin.closed-account._nav', ['active' => 'settings'])
            @if ($errors->any())
                <div class="alert alert-danger"><ul class="mb-0 ps-3">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif
            <form action="{{ route('admin.closed-accounts.settings.update') }}" method="POST">
                @csrf @method('PUT')
                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="mb-1">{{ translate('When an account is closed') }}</h5>
                        <p class="fs-12 text-muted">{{ translate('By the person in the app or on the website, or by staff in the customer and driver lists. Either way, the person is signed out at once and their shop, homes and jobs leave the public pages.') }}</p>
                        <div class="d-flex flex-column gap-3">
                            <div class="position-relative">
                                <input type="radio" name="mode" value="erase" id="mode-erase" {{ old('mode', $settings['mode']) === 'erase' ? 'checked' : '' }}>
                                <label for="mode-erase" style="text-transform: none"><b>{{ translate('Remove completely (recommended)') }}</b><br>
                                    <span class="fs-12 text-muted">{{ translate('Name, number, email, photos, papers, addresses, positions, voice notes, messages, shop and Work Card are deleted for good. Trips, orders and payments stay in the accounts, without saying whose they were. The number can be used for a new account. Google Play and the data protection law ask for this.') }}</span></label>
                            </div>
                            <div class="position-relative">
                                <input type="radio" name="mode" value="hide" id="mode-hide" {{ old('mode', $settings['mode']) === 'hide' ? 'checked' : '' }}>
                                <label for="mode-hide" style="text-transform: none"><b>{{ translate('Hide only') }}</b><br>
                                    <span class="fs-12 text-muted">{{ translate('Nobody sees the person any more, but their details stay in the system and staff can open the account again. The number stays taken. You can still remove one person completely from the Hidden list.') }}</span></label>
                            </div>
                        </div>
                        <p class="fs-12 text-warning mb-0 mt-3">{{ translate('Before you choose Hide only: Google Play refuses apps that do not delete the account when the person asks for it, and the privacy policy says that we erase it.') }}</p>
                    </div>
                </div>
                <div class="card mb-3">
                    <div class="card-body">
                        <label class="form-label" for="closing-days" style="text-transform: none">{{ translate('Days before it is removed') }}</label>
                        <input type="number" name="days" id="closing-days" class="form-control" style="max-width: 160px" required min="0" max="30" value="{{ old('days', $settings['days']) }}">
                        <div class="fs-12 text-muted mt-1">{{ translate('Time to change their mind: until then you can open the account again. 0 removes it within the hour. Never more than 30: the privacy policy promises it.') }}</div>
                        <div class="fs-12 text-muted mt-1">{{ translate('Removing waits by itself while money is still to be sent, a bus has not left, or a report is not settled.') }}</div>
                    </div>
                </div>
                <p class="fs-12 text-muted">{{ translate('A change applies to accounts closed from now on.') }}
                    @if ($waiting) {{ translate(key: '{count} accounts are already waiting to be removed.', replace: ['count' => $waiting]) }} @endif</p>
                <div class="d-flex justify-content-end">
                    <button type="submit" class="btn btn-primary">{{ translate('Save') }}</button>
                </div>
            </form>
        </div>
    </div>
@endsection
