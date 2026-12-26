@extends('adminmodule::layouts.master')

@section('title', translate('Revenue share'))

@php
    use Modules\TransactionManagement\Entities\RevenueShareStatement;
    $serviceNames = ['transport' => translate('Rides, parcels and deliveries'), 'services' => translate('Other services'), 'food' => translate('E-Ride\'s part of food and shop orders'), 'bus' => translate('Bus booking charges')];
    $previewTotal = collect($preview)->sum('partner');
    $previewBase = collect($preview)->sum('base');
@endphp

@section('content')
<div class="main-content">
    <div class="container-fluid">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <h2 class="fs-22 mb-0 flex-grow-1">{{ translate('Revenue share') }}</h2>
            @if($settings['status'])
                <span class="badge bg-success-subtle text-success-emphasis">{{ translate('On: statements are issued every month') }}</span>
            @else
                <span class="badge bg-secondary-subtle text-secondary-emphasis">{{ translate('Off: no statement is issued') }}</span>
            @endif
        </div>
        <p class="fs-13 text-muted mb-3">{{ translate(key: "{partner}'s share of E-Ride's earnings on the platform, VAT excluded. A statement for each month on the {day} of the next month; E-Ride flags any line until the {flag}, and pays the undisputed amount by the {pay}.", replace: ['partner' => $settings['partner_name'], 'day' => $settings['statement_day'], 'flag' => $settings['flag_day'], 'pay' => $settings['pay_day']]) }}</p>

        @if ($errors->any())
            <div class="alert alert-danger"><ul class="mb-0 ps-3">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        @endif

        <div class="row g-3">
            <div class="col-lg-7">
                <div class="card mb-3">
                    <div class="card-header d-flex align-items-center gap-2">
                        <h5 class="mb-0 flex-grow-1">{{ translate(key: '{month} so far', replace: ['month' => $month->translatedFormat('F Y')]) }}</h5>
                        <form method="POST" action="{{ route('admin.revenue-share.generate') }}">@csrf
                            <input type="hidden" name="month" value="{{ $month->format('Y-m') }}">
                            <button class="btn btn-sm btn-outline-primary">{{ translate('See the lines') }}</button>
                        </form>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-2">
                                <thead><tr>
                                    <th>{{ translate('Service') }}</th>
                                    <th class="text-end">{{ translate('E-Ride earned') }}</th>
                                    <th class="text-end">{{ $settings['partner_name'] }}</th>
                                    <th class="text-end">E-Ride</th>
                                </tr></thead>
                                <tbody>
                                @foreach($preview as $service => $p)
                                    <tr>
                                        <td>{{ $serviceNames[$service] }} <span class="text-muted fs-12">· {{ $p['count'] }}</span></td>
                                        <td class="text-end">{{ getCurrencyFormat($p['base']) }}</td>
                                        <td class="text-end">{{ getCurrencyFormat($p['partner']) }}</td>
                                        <td class="text-end">{{ getCurrencyFormat($p['eride']) }}</td>
                                    </tr>
                                @endforeach
                                <tr class="fw-semibold">
                                    <td>{{ translate('Total') }}</td>
                                    <td class="text-end">{{ getCurrencyFormat($previewBase) }}</td>
                                    <td class="text-end">{{ getCurrencyFormat($previewTotal) }}</td>
                                    <td class="text-end">{{ getCurrencyFormat($previewBase - $previewTotal) }}</td>
                                </tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="fs-12 text-muted">{{ translate('Worked out now from the trips, fees and bus statements booked this month. It is fixed when the statement is issued.') }}</div>
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-header d-flex flex-wrap align-items-center gap-2">
                        <h5 class="mb-0 flex-grow-1">{{ translate('Statements') }}</h5>
                        <form method="POST" action="{{ route('admin.revenue-share.generate') }}" class="d-flex gap-2">@csrf
                            <input type="month" name="month" class="form-control form-control-sm" max="{{ now()->format('Y-m') }}" value="{{ now()->subMonthNoOverflow()->format('Y-m') }}" required>
                            <button class="btn btn-sm btn-outline-primary text-nowrap">{{ translate('Open a month') }}</button>
                        </form>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead><tr>
                                    <th>{{ translate('Month') }}</th>
                                    <th>{{ translate('Status') }}</th>
                                    <th class="text-end">{{ translate('E-Ride earned') }}</th>
                                    <th class="text-end">{{ translate('Payable') }}</th>
                                    <th>{{ translate('Due') }}</th>
                                </tr></thead>
                                <tbody>
                                @forelse($statements as $s)
                                    <tr>
                                        <td><a href="{{ route('admin.revenue-share.show', $s->id) }}" class="fw-semibold">{{ $s->label() }}</a></td>
                                        <td>
                                            @if($s->status === RevenueShareStatement::PAID)
                                                <span class="badge bg-success-subtle text-success-emphasis">{{ translate('Paid') }}</span>
                                            @elseif($s->status === RevenueShareStatement::ISSUED)
                                                <span class="badge {{ $s->isLate() ? 'bg-danger-subtle text-danger-emphasis' : 'bg-info-subtle text-info-emphasis' }}">{{ $s->isLate() ? translate('Late') : translate('Issued') }}</span>
                                            @else
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis">{{ translate('Draft') }}</span>
                                            @endif
                                        </td>
                                        <td class="text-end">{{ getCurrencyFormat($s->base_total) }}</td>
                                        <td class="text-end">{{ getCurrencyFormat($s->payable) }}</td>
                                        <td class="fs-13">{{ $s->due_on?->format('d M Y') ?? '-' }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="text-muted fs-13 p-3">{{ translate('No statement yet. Open a month to see its lines, or switch statements on.') }}</td></tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                    @if($statements->hasPages())<div class="card-footer">{{ $statements->links() }}</div>@endif
                </div>
            </div>

            <div class="col-lg-5">
                <div class="card mb-3">
                    <div class="card-header"><h5 class="mb-0">{{ translate('Agreement') }}</h5></div>
                    <div class="card-body">
                        <form method="POST" action="{{ route('admin.revenue-share.settings') }}">@csrf
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" role="switch" id="rs-status" name="status" value="1" {{ $settings['status'] ? 'checked' : '' }}>
                                <label class="form-check-label" for="rs-status">{{ translate('Issue a statement every month') }}</label>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="rs-partner">{{ translate('Technology partner') }}</label>
                                <input class="form-control" id="rs-partner" name="partner_name" maxlength="60" value="{{ old('partner_name', $settings['partner_name']) }}" required>
                            </div>
                            <div class="row g-2 mb-1">
                                <div class="col-7">
                                    <label class="form-label" for="rs-launch">{{ translate('Commercial launch') }}</label>
                                    <input type="date" class="form-control" id="rs-launch" name="launch_date" value="{{ old('launch_date', $settings['launch_date']) }}">
                                </div>
                                <div class="col-5">
                                    <label class="form-label" for="rs-pilot">{{ translate('Pilot (months)') }}</label>
                                    <input type="number" class="form-control" id="rs-pilot" name="pilot_months" min="0" max="36" value="{{ old('pilot_months', $settings['pilot_months']) }}" required>
                                </div>
                            </div>
                            <div class="fs-12 text-muted mb-3">
                                @if($pilotEnds)
                                    {{ translate(key: 'Pilot rate until {date}, then the rate after the pilot.', replace: ['date' => $pilotEnds->format('d M Y')]) }}
                                @else
                                    {{ translate('No launch date yet: rides, parcels and deliveries count at the pilot rate.') }}
                                @endif
                            </div>
                            <div class="fw-semibold fs-13 mb-2">{{ translate(key: "{partner}'s share, in % of E-Ride's earning", replace: ['partner' => $settings['partner_name']]) }}</div>
                            <div class="row g-2 mb-3">
                                <div class="col-6">
                                    <label class="form-label fs-13" for="rs-tp">{{ translate('Rides, parcels, deliveries: pilot') }}</label>
                                    <input type="number" step="0.01" min="0" max="100" class="form-control" id="rs-tp" name="transport_pilot_percent" value="{{ old('transport_pilot_percent', $settings['transport_pilot_percent']) }}" required>
                                </div>
                                <div class="col-6">
                                    <label class="form-label fs-13" for="rs-t">{{ translate('Rides, parcels, deliveries: after the pilot') }}</label>
                                    <input type="number" step="0.01" min="0" max="100" class="form-control" id="rs-t" name="transport_percent" value="{{ old('transport_percent', $settings['transport_percent']) }}" required>
                                </div>
                                <div class="col-6">
                                    <label class="form-label fs-13" for="rs-s">{{ translate('Other services') }}</label>
                                    <input type="number" step="0.01" min="0" max="100" class="form-control" id="rs-s" name="services_percent" value="{{ old('services_percent', $settings['services_percent']) }}" required>
                                </div>
                                <div class="col-6">
                                    <label class="form-label fs-13" for="rs-b">{{ translate('Bus booking charges') }}</label>
                                    <input type="number" step="0.01" min="0" max="100" class="form-control" id="rs-b" name="bus_percent" value="{{ old('bus_percent', $settings['bus_percent']) }}" required>
                                </div>
                                <div class="col-6">
                                    <label class="form-label fs-13" for="rs-f">{{ translate('E-Ride\'s part of food and shop orders') }}</label>
                                    <input type="number" step="0.01" min="0" max="100" class="form-control" id="rs-f" name="food_percent" value="{{ old('food_percent', $settings['food_percent']) }}" required>
                                </div>
                                <div class="col-6 d-flex align-items-end">
                                    <div class="form-check form-switch mb-2">
                                        <input class="form-check-input" type="checkbox" role="switch" id="rs-fc" name="food_counts" value="1" @checked(old('food_counts', $settings['food_counts']))>
                                        <label class="form-check-label fs-13" for="rs-fc">{{ translate('Count it in the share') }}</label>
                                    </div>
                                </div>
                            </div>
                            <div class="fw-semibold fs-13 mb-2">{{ translate('Days of the next month') }}</div>
                            <div class="row g-2 mb-3">
                                <div class="col-4">
                                    <label class="form-label fs-13" for="rs-d1">{{ translate('Statement') }}</label>
                                    <input type="number" min="1" max="28" class="form-control" id="rs-d1" name="statement_day" value="{{ old('statement_day', $settings['statement_day']) }}" required>
                                </div>
                                <div class="col-4">
                                    <label class="form-label fs-13" for="rs-d2">{{ translate('Flags until') }}</label>
                                    <input type="number" min="1" max="28" class="form-control" id="rs-d2" name="flag_day" value="{{ old('flag_day', $settings['flag_day']) }}" required>
                                </div>
                                <div class="col-4">
                                    <label class="form-label fs-13" for="rs-d3">{{ translate('Payment by') }}</label>
                                    <input type="number" min="1" max="28" class="form-control" id="rs-d3" name="pay_day" value="{{ old('pay_day', $settings['pay_day']) }}" required>
                                </div>
                            </div>
                            <button class="btn btn-primary">{{ translate('Save') }}</button>
                        </form>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header"><h5 class="mb-0">{{ translate('What counts') }}</h5></div>
                    <div class="card-body fs-13">
                        <ul class="ps-3 mb-0">
                            <li>{{ translate('Rides, scheduled rides, parcels, food and shop deliveries, moves and emergency rides: the commission on each trip, without VAT, when it is booked.') }}</li>
                            <li>{{ translate('Booking fees, deposit shares E-Ride keeps, move booking fees, late-return fees, and E-Ride\'s part of a shop\'s own delivery fee.') }}</li>
                            <li>{{ translate('Other services: Homes & spaces reservation fees.') }}</li>
                            <li>{{ $settings['food_counts'] ? translate('Food and shops: the percentage E-Ride takes of the items, from the orders delivered in the month. A refund given later comes off.') : translate('Food and shops: the percentage E-Ride takes of the items is not counted. The switch is in the settings.') }}</li>
                            <li>{{ translate('Bus: an agency\'s monthly booking-charge statement, in the month the agency pays it.') }}</li>
                            <li>{{ translate('A parcel cancelled while returning gives the customer the whole fare back, so its commission comes off.') }}</li>
                            <li>{{ translate('Coupons and discounts E-Ride offers stay E-Ride\'s cost. Driver, rider, merchant and agency earnings, VAT and the Mobile Money fee never count.') }}</li>
                            <li>{{ translate('Agreed costs or corrections: add them to a statement as adjustments.') }}</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
