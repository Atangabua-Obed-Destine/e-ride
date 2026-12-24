@extends('adminmodule::layouts.master')

@section('title', translate('Deposits to decide'))

@section('content')
    @php
        use Modules\TripManagement\Entities\DepositCase;
        $when = fn($at) => $at ? \Carbon\Carbon::parse($at)->format('d M, H:i:s') : null;
    @endphp
    <div class="main-content">
        <div class="container-fluid">
            <h2 class="fs-22 mb-3">{{ translate('Booking_Deposits') }}</h2>
            @include('tripmanagement::admin.booking-deposit._nav', ['active' => 'cases'])

            <div class="card mb-3">
                <div class="card-body d-flex flex-wrap justify-content-between align-items-start gap-3">
                    <div style="max-width: 720px">
                        <div class="fs-20 fw-semibold">{{ getCurrencyFormat($counts['held']) }}</div>
                        <div class="fs-12 text-muted mb-2">{{ translate('held by E-Ride until you decide') }}</div>
                        <p class="fs-12 text-muted mb-0">{{ translate('These customers paid a deposit and the ride did not take place. Nothing goes back, nor to the driver, by itself. Read what happened, call them if you need to, then decide: back to the customer when the complaint is fair, shared with the driver when they did their part, or kept.') }}</p>
                    </div>
                    <div class="btn-group">
                        <a class="btn btn-sm {{ $tab === 'asked' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.booking-deposit.cases') }}">{{ translate('Asked for') }} ({{ $counts['asked'] }})</a>
                        <a class="btn btn-sm {{ $tab === 'quiet' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.booking-deposit.cases', ['tab' => 'quiet']) }}">{{ translate('Nobody asked') }} ({{ $counts['quiet'] }})</a>
                        <a class="btn btn-sm {{ $tab === 'decided' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.booking-deposit.cases', ['tab' => 'decided']) }}">{{ translate('Decided') }}</a>
                    </div>
                </div>
            </div>

            @forelse ($cases as $case)
                @php
                    $f = $case->facts ?? [];
                    [$toCustomer, $toDriver] = $case->isOpen() ? $service->suggest($case) : [$case->to_customer, $case->to_driver];
                    $driverPart = $service->driverPart($case);
                    $history = $service->history($case);
                    $came = isset($f['km_paid'], $f['km_closed']) ? round($f['km_paid'] - $f['km_closed'], 2) : null;
                    $waited = isset($f['paid_at'], $f['closed_at']) ? (int)round(\Carbon\Carbon::parse($f['paid_at'])->diffInMinutes(\Carbon\Carbon::parse($f['closed_at']), true)) : null;
                @endphp
                <div class="card mb-3">
                    <div class="card-body">
                        <div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
                            <div>
                                <div class="fs-16 fw-semibold">{{ getCurrencyFormat($case->amount) }} · {{ translate(DepositCase::SITUATIONS[$case->situation] ?? $case->situation) }}</div>
                                <div class="fs-12 text-muted">
                                    @if ($case->trip)
                                        <a href="{{ route('admin.trip.show', ['id' => $case->trip_request_id, 'page' => 'summary']) }}">{{ translate('Trip') }} #{{ $case->trip->ref_id }}</a> ·
                                    @endif
                                    {{ $case->created_at->format('d M Y, H:i') }}
                                </div>
                            </div>
                            <div class="d-flex flex-wrap gap-1 align-items-start">
                                @if ($case->hint)
                                    <span class="badge badge-info">{{ translate(DepositCase::HINTS[$case->hint] ?? $case->hint) }}</span>
                                @endif
                                @if ($case->asked_at)
                                    <span class="badge badge-warning">{{ translate('The customer asked') }} {{ $case->asked_at->format('d M, H:i') }}</span>
                                @endif
                            </div>
                        </div>

                        <div class="row g-3">
                            <div class="col-lg-4">
                                <h6 class="mb-2">{{ translate('What happened') }}</h6>
                                <div class="d-flex flex-column gap-1 fs-12">
                                    @foreach ([
                                        ['Driver accepted', $when($f['accepted_at'] ?? null)],
                                        ['Deposit paid, the driver was told to go', $when($f['paid_at'] ?? null)],
                                        ['Trip closed', $when($f['closed_at'] ?? null)],
                                        ['Arrival promised', isset($f['promised_minutes']) ? translate(key: '{minutes} min', replace: ['minutes' => $f['promised_minutes']]) : null],
                                        ['The customer waited after paying', $waited !== null ? translate(key: '{minutes} min', replace: ['minutes' => $waited]) : null],
                                        ['Reason written on the trip', $f['cancel_reason'] ?? null],
                                    ] as [$label, $value])
                                        @if ($value !== null)
                                            <div class="d-flex justify-content-between gap-3"><span class="text-muted">{{ translate($label) }}</span><span class="fw-semibold text-end">{{ $value }}</span></div>
                                        @endif
                                    @endforeach
                                    @if ($came !== null)
                                        <div class="mt-1 {{ $came >= 0.1 || $f['km_closed'] <= 0.2 ? 'text-success' : 'text-danger' }} fw-semibold">
                                            @if ($f['km_closed'] <= 0.2)
                                                {{ translate('The driver was at the pickup.') }}
                                            @elseif ($came >= 0.1)
                                                {{ translate(key: 'The driver was coming: {from} km away when paid, {to} km at the end.', replace: ['from' => $f['km_paid'], 'to' => $f['km_closed']]) }}
                                            @else
                                                {{ translate(key: 'The driver did not come closer: {from} km away when paid, {to} km at the end.', replace: ['from' => $f['km_paid'], 'to' => $f['km_closed']]) }}
                                            @endif
                                        </div>
                                    @endif
                                    @if (!empty($f['before']))
                                        <div class="mt-1">{{ translate(key: 'Before that, {driver} had this ride and cancelled it', replace: ['driver' => $f['before']['driver'] ?? translate('another driver')]) }}
                                            (<a href="{{ route('admin.trip.show', ['id' => $f['before']['trip_id'], 'page' => 'summary']) }}">#{{ $f['before']['trip'] }}</a>{{ !empty($f['before']['reason']) ? ': ' . $f['before']['reason'] : '' }}).</div>
                                    @endif
                                </div>
                            </div>

                            <div class="col-lg-4">
                                <h6 class="mb-2">{{ translate('The customer') }}</h6>
                                <div class="fs-12">
                                    <div class="fw-semibold">{{ trim($case->customer?->first_name . ' ' . $case->customer?->last_name) }} · {{ $case->customer?->phone }}</div>
                                    @if ($case->asked_at)
                                        <div class="bg-light rounded p-2 my-2">
                                            <div class="fw-semibold">{{ translate(DepositCase::REASONS[$case->reason] ?? $case->reason) }}</div>
                                            @if ($case->comment)<div>"{{ $case->comment }}"</div>@endif
                                            <div class="text-muted mt-1">{{ translate('Send to') }}: {{ $case->phone }}</div>
                                        </div>
                                    @elseif ($case->isOpen())
                                        <div class="text-muted my-2">{{ $service->askUntil($case)->isFuture()
                                            ? translate(key: 'Has not asked for it. Can ask until {date}.', replace: ['date' => $service->askUntil($case)->format('d M, H:i')])
                                            : translate('Did not ask for it, and the time to ask is over.') }}</div>
                                    @endif
                                    <div class="text-muted">{{ translate(key: 'Last 90 days: asked {asked} other times, given back {given}.', replace: ['asked' => $history['customer_asked'], 'given' => $history['customer_given']]) }}</div>
                                    @if ($case->driver)
                                        <h6 class="mb-2 mt-3">{{ translate('The driver') }}</h6>
                                        <div class="fw-semibold"><a href="{{ route('admin.driver.show', ['id' => $case->driver_id]) }}">{{ trim($case->driver->first_name . ' ' . $case->driver->last_name) }}</a> · {{ $case->driver->phone }}</div>
                                        <div class="text-muted">{{ translate(key: 'Last 90 days: {cases} other deposits held, {blamed} given back to the customer.', replace: ['cases' => $history['driver_cases'], 'blamed' => $history['driver_blamed']]) }}</div>
                                    @endif
                                </div>
                            </div>

                            <div class="col-lg-4">
                                <h6 class="mb-2">{{ translate('The decision of E-Ride') }}</h6>
                                @if (!$case->isOpen())
                                    <div class="d-flex flex-column gap-1 fs-12">
                                        <div class="d-flex justify-content-between"><span>{{ translate('Back to the customer') }}</span><span class="fw-semibold">{{ getCurrencyFormat($case->to_customer) }}</span></div>
                                        <div class="d-flex justify-content-between"><span>{{ translate('To_the_driver') }}</span><span class="fw-semibold">{{ getCurrencyFormat($case->to_driver) }}</span></div>
                                        <div class="d-flex justify-content-between"><span>{{ translate('Kept by E-Ride') }}</span><span class="fw-semibold">{{ getCurrencyFormat($case->to_eride) }}</span></div>
                                        @if ($case->note)<div class="text-muted mt-1">"{{ $case->note }}"</div>@endif
                                        <div class="text-muted mt-1">{{ $case->decider?->first_name }}, {{ $case->decided_at?->format('d M Y, H:i') }}</div>
                                    </div>
                                @else
                                    @can('trip_edit')
                                        <form action="{{ route('admin.booking-deposit.cases.decide', $case->id) }}" method="POST" class="deposit-decision" data-total="{{ round($case->amount, 2) }}">
                                            @csrf @method('PUT')
                                            <div class="d-flex flex-wrap gap-1 mb-2">
                                                <button type="button" class="btn btn-sm btn-outline-primary" data-c="{{ round($case->amount, 2) }}" data-d="0">{{ translate('Give it back') }}</button>
                                                @if ($driverPart > 0)
                                                    <button type="button" class="btn btn-sm btn-outline-primary" data-c="0" data-d="{{ $driverPart }}">{{ translate('Share with the driver') }}</button>
                                                @endif
                                                <button type="button" class="btn btn-sm btn-outline-primary" data-c="0" data-d="0">{{ translate('E-Ride keeps it') }}</button>
                                            </div>
                                            <div class="row g-2">
                                                <div class="col-6">
                                                    <label class="fs-12">{{ translate('Back to the customer') }}</label>
                                                    <input type="number" step="1" min="0" max="{{ round($case->amount, 2) }}" name="to_customer" class="form-control form-control-sm" value="{{ $toCustomer }}" required>
                                                </div>
                                                <div class="col-6">
                                                    <label class="fs-12">{{ translate('To_the_driver') }}</label>
                                                    <input type="number" step="1" min="0" max="{{ round($case->amount, 2) }}" name="to_driver" class="form-control form-control-sm" value="{{ $toDriver }}" {{ $case->driver_id && !$case->payment_request_id ? '' : 'readonly' }}>
                                                </div>
                                            </div>
                                            <div class="fs-12 text-muted my-1">{{ translate('Kept by E-Ride') }}: <b class="deposit-rest"></b></div>
                                            <label class="fs-12">{{ translate('What the customer is told (needed when you refuse)') }}</label>
                                            <textarea name="note" rows="2" maxlength="500" class="form-control form-control-sm fs-12 mb-2"></textarea>
                                            <button class="btn btn-sm btn-primary">{{ translate('Decide') }}</button>
                                        </form>
                                    @endcan
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            @empty
                <div class="card"><div class="card-body text-center text-muted py-5">{{ $tab === 'asked' ? translate('No customer is waiting for an answer.') : translate('Nothing here.') }}</div></div>
            @endforelse
            {{ $cases->links() }}
        </div>
    </div>
@endsection

@push('script')
    <script>
        "use strict";
        document.querySelectorAll('.deposit-decision').forEach(function (form) {
            const total = parseFloat(form.dataset.total), c = form.elements['to_customer'], d = form.elements['to_driver'], rest = form.querySelector('.deposit-rest');
            const show = function () {
                const left = Math.round((total - (parseFloat(c.value) || 0) - (parseFloat(d.value) || 0)) * 100) / 100;
                rest.textContent = left.toLocaleString();
                rest.classList.toggle('text-danger', left < 0);
            };
            form.querySelectorAll('button[data-c]').forEach(function (b) {
                b.addEventListener('click', function () { c.value = b.dataset.c; d.value = b.dataset.d; show(); });
            });
            c.addEventListener('input', show);
            d.addEventListener('input', show);
            show();
        });
    </script>
@endpush
