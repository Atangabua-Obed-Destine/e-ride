@extends('adminmodule::layouts.master')

@section('title', translate('Revenue share') . ' · ' . $statement->label())

@php
    use Modules\TransactionManagement\Entities\RevenueShareLine;
    use Modules\TransactionManagement\Entities\RevenueShareStatement;
    $partner = $settings['partner_name'];
    $serviceNames = ['transport' => translate('Rides, parcels and deliveries'), 'services' => translate('Other services'), 'food' => translate('E-Ride\'s part of food and shop orders'), 'bus' => translate('Bus booking charges')];
    $kindNames = [
        'ride' => translate('Ride'), 'scheduled_ride' => translate('Scheduled ride'), 'parcel' => translate('Parcel'),
        'delivery' => translate('Food & shop delivery'), 'move' => translate('Move'), 'emergency_ride' => translate('Emergency ride'),
        'booking_fee' => translate('Booking fee'), 'deposit_commission' => translate('Deposit kept'), 'move_booking_fee' => translate('Move booking fee'),
        'return_time_exceed_fee' => translate('Late return fee'), 'own_delivery' => translate('Shop\'s own delivery'),
        'listing_reservation_fee' => translate('Homes reservation fee'), 'bus_charge' => translate('Bus booking charges'),
        'food_commission' => translate('E-Ride\'s part of an order'), 'food_refund' => translate('Refunded order'),
        'refund' => translate('Refunded parcel'), 'carried' => translate('Flagged earlier, now paid'), 'adjustment' => translate('Adjustment'),
    ];
    $issued = $statement->status === RevenueShareStatement::ISSUED;
    $paid = $statement->status === RevenueShareStatement::PAID;
    $flagOpen = $statement->flagWindowOpen();
@endphp

@section('content')
<div class="main-content">
    <div class="container-fluid">
        <a href="{{ route('admin.revenue-share.index') }}" class="fs-13">&larr; {{ translate('Revenue share') }}</a>
        <div class="d-flex flex-wrap align-items-center gap-2 mt-2 mb-3">
            <h2 class="fs-22 mb-0 flex-grow-1">{{ translate(key: '{partner} share · {month}', replace: ['partner' => $partner, 'month' => $statement->label()]) }}</h2>
            @if($paid)
                <span class="badge bg-success-subtle text-success-emphasis">{{ translate('Paid') }} {{ $statement->paid_at?->format('d M Y') }}</span>
            @elseif($issued)
                <span class="badge {{ $statement->isLate() ? 'bg-danger-subtle text-danger-emphasis' : 'bg-info-subtle text-info-emphasis' }}">
                    {{ $statement->isLate() ? translate('Late') : translate('Issued') }} · {{ translate(key: 'due {date}', replace: ['date' => $statement->due_on?->format('d M Y')]) }}
                </span>
            @else
                <span class="badge bg-secondary-subtle text-secondary-emphasis">{{ translate('Draft: worked out again until issued') }}</span>
            @endif
            <a href="{{ route('admin.revenue-share.csv', $statement->id) }}" class="btn btn-sm btn-outline-primary">{{ translate('Download CSV') }}</a>
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.print()">{{ translate('Print') }}</button>
        </div>

        @if ($errors->any())
            <div class="alert alert-danger"><ul class="mb-0 ps-3">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        @endif

        <div class="row g-3">
            <div class="col-lg-8">
                <div class="card mb-3">
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-2">
                                <thead><tr>
                                    <th>{{ translate('Service') }}</th>
                                    <th class="text-end">{{ translate('E-Ride earned (no VAT)') }}</th>
                                    <th class="text-end">{{ $partner }}</th>
                                    <th class="text-end">E-Ride</th>
                                </tr></thead>
                                <tbody>
                                @foreach($byService as $service => $p)
                                    <tr>
                                        <td>{{ $serviceNames[$service] }} <span class="text-muted fs-12">· {{ $p['count'] }}</span></td>
                                        <td class="text-end">{{ getCurrencyFormat($p['base']) }}</td>
                                        <td class="text-end">{{ getCurrencyFormat($p['partner']) }}</td>
                                        <td class="text-end">{{ getCurrencyFormat($p['eride']) }}</td>
                                    </tr>
                                @endforeach
                                <tr class="fw-semibold">
                                    <td>{{ translate('Total') }}</td>
                                    <td class="text-end">{{ getCurrencyFormat($statement->base_total) }}</td>
                                    <td class="text-end">{{ getCurrencyFormat($statement->partner_total) }}</td>
                                    <td class="text-end">{{ getCurrencyFormat($statement->eride_total) }}</td>
                                </tr>
                                @if($statement->held_total != 0)
                                <tr class="text-warning-emphasis">
                                    <td>{{ translate('Held back: flagged lines not answered yet') }}</td>
                                    <td></td>
                                    <td class="text-end">-{{ getCurrencyFormat($statement->held_total) }}</td>
                                    <td></td>
                                </tr>
                                @endif
                                <tr class="fw-bold fs-16">
                                    <td>{{ translate(key: 'E-Ride pays {partner}', replace: ['partner' => $partner]) }}</td>
                                    <td></td>
                                    <td class="text-end">{{ getCurrencyFormat($statement->payable) }}</td>
                                    <td></td>
                                </tr>
                                </tbody>
                            </table>
                        </div>
                        @if($statement->rates)
                            <div class="fs-12 text-muted">
                                {{ translate(key: 'Rates: rides, parcels and deliveries {tp}% in the pilot, {t}% after; other services {s}%; bus booking charges {b}%.', replace: [
                                    'tp' => $statement->rates['transport_pilot_percent'] ?? '-', 't' => $statement->rates['transport_percent'] ?? '-',
                                    's' => $statement->rates['services_percent'] ?? '-', 'b' => $statement->rates['bus_percent'] ?? '-']) }}
                                @if(!empty($statement->rates['food_counts'])){{ translate(key: 'Food and shop orders {f}%.', replace: ['f' => $statement->rates['food_percent'] ?? '-']) }}@endif
                                @if(!empty($statement->rates['pilot_ends']))
                                    {{ translate(key: 'Pilot until {date}.', replace: ['date' => \Carbon\Carbon::parse($statement->rates['pilot_ends'])->format('d M Y')]) }}
                                @else
                                    {{ translate('No launch date yet: the pilot rate.') }}
                                @endif
                            </div>
                        @endif
                    </div>
                </div>

                <div class="card">
                    <div class="card-header d-flex flex-wrap align-items-center gap-2">
                        <h5 class="mb-0 flex-grow-1">{{ translate('Lines') }} <span class="text-muted fs-13">· {{ $statement->lines_count }}</span></h5>
                        <form method="GET" class="d-flex gap-2">
                            <select name="service" class="form-select form-select-sm" onchange="this.form.submit()">
                                <option value="">{{ translate('All services') }}</option>
                                @foreach($serviceNames as $k => $v)<option value="{{ $k }}" @selected(request('service') === $k)>{{ $v }}</option>@endforeach
                            </select>
                            <select name="show" class="form-select form-select-sm" onchange="this.form.submit()">
                                <option value="">{{ translate('All lines') }}</option>
                                <option value="flagged" @selected(request('show') === 'flagged')>{{ translate('Flagged') }}{{ $openFlags ? ' (' . $openFlags . ')' : '' }}</option>
                            </select>
                        </form>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0 fs-13">
                                <thead><tr>
                                    <th>{{ translate('Date') }}</th>
                                    <th>{{ translate('What') }}</th>
                                    <th>{{ translate('Reference') }}</th>
                                    <th class="text-end">{{ translate('E-Ride earned') }}</th>
                                    <th class="text-end">%</th>
                                    <th class="text-end">{{ $partner }}</th>
                                    <th></th>
                                </tr></thead>
                                <tbody>
                                @forelse($lines as $l)
                                    <tr class="{{ $l->flag === RevenueShareLine::FLAG_UPHELD ? 'text-decoration-line-through text-muted' : '' }}">
                                        <td class="text-nowrap">{{ $l->earned_at?->format('d M H:i') }}</td>
                                        <td>{{ $kindNames[$l->kind] ?? $l->kind }}@if($l->note)<div class="text-muted fs-12">{{ $l->note }}</div>@endif</td>
                                        <td>
                                            {{ $l->reference }}
                                            @if($l->payment_ref)<div class="text-muted fs-12">{{ $l->method === 'fapshi' ? 'Fapshi ' : '' }}{{ $l->payment_ref }}</div>
                                            @elseif($l->method)<div class="text-muted fs-12">{{ $l->method }}</div>@endif
                                        </td>
                                        <td class="text-end text-nowrap">{{ getCurrencyFormat($l->base) }}</td>
                                        <td class="text-end">{{ rtrim(rtrim(number_format($l->share_percent, 2), '0'), '.') }}</td>
                                        <td class="text-end text-nowrap">{{ getCurrencyFormat($l->partner_amount) }}</td>
                                        <td class="text-nowrap">
                                            @if($l->flag === RevenueShareLine::FLAG_OPEN)
                                                <span class="badge bg-warning-subtle text-warning-emphasis" title="{{ $l->flag_note }}">{{ translate('Flagged') }}</span>
                                            @elseif($l->flag === RevenueShareLine::FLAG_UPHELD)
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis" title="{{ $l->answer }}">{{ translate('Removed') }}</span>
                                            @elseif($l->flag === RevenueShareLine::FLAG_DISMISSED)
                                                <span class="badge bg-success-subtle text-success-emphasis" title="{{ $l->answer }}">{{ translate('Checked, counts') }}</span>
                                            @endif
                                            @if($l->source_type === 'manual' && !$paid)
                                                <form method="POST" action="{{ route('admin.revenue-share.remove', $l->id) }}" class="d-inline">@csrf
                                                    <button class="btn btn-link btn-sm p-0 text-danger" onclick="return confirm('{{ translate('Remove this adjustment?') }}')">{{ translate('Remove') }}</button>
                                                </form>
                                            @endif
                                            @if($flagOpen && $l->flag === null)
                                                <button class="btn btn-link btn-sm p-0" type="button" data-bs-toggle="collapse" data-bs-target="#flag-{{ $l->id }}">{{ translate('Flag') }}</button>
                                            @endif
                                            @if($l->flag === RevenueShareLine::FLAG_OPEN)
                                                <button class="btn btn-link btn-sm p-0" type="button" data-bs-toggle="collapse" data-bs-target="#answer-{{ $l->id }}">{{ translate('Answer') }}</button>
                                            @endif
                                        </td>
                                    </tr>
                                    @if($l->flag_note || $l->answer)
                                        <tr class="bg-light"><td></td><td colspan="6" class="fs-12">
                                            @if($l->flag_note)<div><b>{{ translate('Flag') }}:</b> {{ $l->flag_note }}</div>@endif
                                            @if($l->answer)<div><b>{{ translate('Answer') }}:</b> {{ $l->answer }}</div>@endif
                                        </td></tr>
                                    @endif
                                    @if($flagOpen && $l->flag === null)
                                        <tr class="collapse" id="flag-{{ $l->id }}"><td></td><td colspan="6">
                                            <form method="POST" action="{{ route('admin.revenue-share.flag', $l->id) }}" class="d-flex gap-2">@csrf
                                                <input name="note" class="form-control form-control-sm" maxlength="500" placeholder="{{ translate('What is wrong with this line?') }}" required>
                                                <button class="btn btn-sm btn-warning">{{ translate('Flag') }}</button>
                                            </form>
                                        </td></tr>
                                    @endif
                                    @if($l->flag === RevenueShareLine::FLAG_OPEN)
                                        <tr class="collapse" id="answer-{{ $l->id }}"><td></td><td colspan="6">
                                            <form method="POST" action="{{ route('admin.revenue-share.answer', $l->id) }}" class="d-flex flex-wrap gap-2">@csrf
                                                <input name="answer" class="form-control form-control-sm flex-grow-1" style="min-width: 220px" maxlength="500" placeholder="{{ translate('What the check against Fapshi\'s records found') }}">
                                                <button name="decision" value="upheld" class="btn btn-sm btn-outline-secondary">{{ translate('Right: remove the line') }}</button>
                                                <button name="decision" value="dismissed" class="btn btn-sm btn-outline-success">{{ translate('The line is correct') }}</button>
                                            </form>
                                        </td></tr>
                                    @endif
                                @empty
                                    <tr><td colspan="7" class="text-muted p-3">{{ translate('No earnings this month.') }}</td></tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                    @if($lines->hasPages())<div class="card-footer">{{ $lines->links() }}</div>@endif
                </div>
            </div>

            <div class="col-lg-4">
                @if($canIssue)
                    <div class="card mb-3">
                        <div class="card-body">
                            <h5 class="mb-2">{{ translate('Issue the statement') }}</h5>
                            <p class="fs-13 text-muted">{{ translate(key: 'The lines are worked out once more, then fixed. E-Ride can flag lines until the {flag} and pays by the {pay}. Issued automatically on the {day} when statements are on.', replace: ['flag' => $settings['flag_day'], 'pay' => $settings['pay_day'], 'day' => $settings['statement_day']]) }}</p>
                            <form method="POST" action="{{ route('admin.revenue-share.issue', $statement->id) }}">@csrf
                                <button class="btn btn-primary" onclick="return confirm('{{ translate('Issue this statement? Its lines will not change any more.') }}')">{{ translate('Issue now') }}</button>
                            </form>
                        </div>
                    </div>
                @endif

                @if($issued)
                    <div class="card mb-3">
                        <div class="card-body">
                            <h5 class="mb-2">{{ translate('Flags') }}</h5>
                            <p class="fs-13 text-muted mb-0">
                                @if($flagOpen)
                                    {{ translate(key: 'E-Ride can flag any line until {date}. A flagged line is held back until it is checked against Fapshi\'s records.', replace: ['date' => $statement->flag_until?->format('d M Y')]) }}
                                @else
                                    {{ translate('The flag window is closed. Open flags can still be answered.') }}
                                @endif
                            </p>
                        </div>
                    </div>
                    <div class="card mb-3">
                        <div class="card-body">
                            <h5 class="mb-2">{{ translate('Mark paid') }}</h5>
                            <form method="POST" action="{{ route('admin.revenue-share.paid', $statement->id) }}">@csrf
                                <label class="form-label fs-13">{{ translate('Amount paid') }}</label>
                                <input type="number" step="0.01" min="0" name="amount" class="form-control mb-2" value="{{ old('amount', $statement->payable) }}" required>
                                <label class="form-label fs-13">{{ translate('Payment reference') }}</label>
                                <input name="reference" maxlength="120" class="form-control mb-2" value="{{ old('reference') }}" required>
                                <label class="form-label fs-13">{{ translate('Paid on') }}</label>
                                <input type="date" name="paid_on" max="{{ now()->toDateString() }}" class="form-control mb-3" value="{{ old('paid_on', now()->toDateString()) }}">
                                <button class="btn btn-success">{{ translate('Mark paid') }}</button>
                            </form>
                        </div>
                    </div>
                @endif

                @if($paid)
                    <div class="card mb-3">
                        <div class="card-body fs-13">
                            <h5 class="mb-2">{{ translate('Payment') }}</h5>
                            <div>{{ translate('Amount') }}: <b>{{ getCurrencyFormat($statement->paid_amount) }}</b></div>
                            <div>{{ translate('Reference') }}: {{ $statement->paid_reference }}</div>
                            <div>{{ translate('Paid on') }}: {{ $statement->paid_at?->format('d M Y') }}</div>
                            @if($openFlags)<div class="mt-2 text-muted">{{ translate('Flags answered "correct" after payment are paid with the next statement.') }}</div>@endif
                        </div>
                    </div>
                @endif

                @if(!$paid)
                    <div class="card mb-3">
                        <div class="card-body">
                            <h5 class="mb-2">{{ translate('Add an adjustment') }}</h5>
                            <p class="fs-13 text-muted">{{ translate('An agreed cost or correction to E-Ride\'s earning, split at the service\'s rate. A cost is a negative amount.') }}</p>
                            <form method="POST" action="{{ route('admin.revenue-share.adjustment', $statement->id) }}">@csrf
                                <select name="service" class="form-select mb-2" required>
                                    @foreach($serviceNames as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach
                                </select>
                                <input type="number" step="0.01" name="amount" class="form-control mb-2" placeholder="{{ translate('Amount, e.g. -5000') }}" required>
                                <input name="note" maxlength="300" class="form-control mb-2" placeholder="{{ translate('What it is for') }}" required>
                                <button class="btn btn-outline-primary">{{ translate('Add') }}</button>
                            </form>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
