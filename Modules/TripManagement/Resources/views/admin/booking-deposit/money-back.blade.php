@extends('adminmodule::layouts.master')

@section('title', translate('To send back'))

@section('content')
    <div class="main-content">
        <div class="container-fluid">
            <h2 class="fs-22 mb-3">{{ translate('Booking_Deposits') }}</h2>
            @include('tripmanagement::admin.booking-deposit._nav', ['active' => 'money-back'])

            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
                        <div>
                            <div class="fs-20 fw-semibold">{{ getCurrencyFormat($waiting['sum']) }}</div>
                            <div class="fs-12 text-muted">{{ translate(key: '{count} to send', replace: ['count' => $waiting['count']]) }}</div>
                        </div>
                        <div class="btn-group">
                            <a class="btn btn-sm {{ $status === 'pending' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.booking-deposit.money-back') }}">{{ translate('To send') }}</a>
                            <a class="btn btn-sm {{ $status === 'sent' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.booking-deposit.money-back', ['status' => 'sent']) }}">{{ translate('Sent') }}</a>
                        </div>
                    </div>
                    <p class="fs-12 text-muted">{{ translate('These customers paid a deposit and got no ride. Send each amount by Mobile Money to the number shown, then write the transaction reference. The customer is told, with the reference. Oldest first, the same day if you can.') }}</p>
                    <div class="table-responsive">
                        <table class="table table-borderless align-middle">
                            <thead class="table-light"><tr>
                                <th>{{ translate('Customer') }}</th><th>{{ translate('Send to') }}</th><th class="text-end">{{ translate('Amount') }}</th><th>{{ translate('Why') }}</th>
                                <th>{{ $status === 'pending' ? translate('Waiting since') : translate('Sent') }}</th><th class="text-center">{{ translate('Action') }}</th>
                            </tr></thead>
                            <tbody>
                            @forelse ($rows as $row)
                                <tr>
                                    <td>{{ trim($row->customer?->first_name . ' ' . $row->customer?->last_name) }}<div class="fs-12 text-muted">{{ $row->customer?->phone }}</div></td>
                                    <td class="fw-semibold">{{ $row->phone }}</td>
                                    <td class="text-end fw-semibold text-nowrap">{{ getCurrencyFormat($row->amount) }}</td>
                                    <td class="fs-12">{{ translate($row->why) }}
                                        @if ($row->trip)
                                            <br><a href="{{ route('admin.trip.show', ['id' => $row->trip_request_id, 'page' => 'summary']) }}">#{{ $row->trip->ref_id }}</a>
                                        @endif</td>
                                    <td class="fs-12 text-nowrap">
                                        @if ($status === 'pending')
                                            {{ $row->created_at->format('d M, H:i') }}<div class="text-muted">{{ $row->created_at->diffForHumans(null, true) }}</div>
                                        @else
                                            {{ $row->sent_at?->format('d M, H:i') }}<div class="text-muted">{{ $row->reference }} · {{ $row->sentBy?->first_name }}</div>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        @if ($status === 'pending')
                                            @can('trip_edit')
                                                <form action="{{ route('admin.booking-deposit.money-back.sent', $row->id) }}" method="POST" class="d-flex gap-1 justify-content-center">
                                                    @csrf @method('PUT')
                                                    <input type="text" name="reference" class="form-control form-control-sm" style="width: 160px" maxlength="60" required placeholder="{{ translate('Transaction reference') }}">
                                                    <button class="btn btn-sm btn-primary text-nowrap">{{ translate('I sent it') }}</button>
                                                </form>
                                            @endcan
                                        @else
                                            <span class="badge badge-success">{{ translate('Sent') }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-center text-muted py-5">{{ $status === 'pending' ? translate('Nothing to send back.') : translate('Nothing sent yet.') }}</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                    {{ $rows->links() }}
                </div>
            </div>
        </div>
    </div>
@endsection
