@extends('adminmodule::layouts.master')

@section('title', translate('Food refunds'))

@section('content')
    <div class="main-content">
        <div class="container-fluid">
            <h2 class="fs-22 mb-1">{{ translate('Food refunds') }}</h2>
            <p class="fs-12 text-muted mb-3" style="max-width: 760px">{{ translate('A paid order that is stopped gives the money back by itself. Otherwise the customer asks and the store answers. E-Ride decides when the store refuses or does not answer, and when it is about the way an E-Ride rider brought it. Whoever holds the money sends it by Mobile Money and writes the reference.') }}</p>

            <div class="d-flex flex-wrap justify-content-between align-items-center my-3 gap-3">
                <ul class="nav nav--tabs p-1 rounded bg-white" role="tablist">
                    @foreach(['decide' => 'To decide', 'send' => 'For E-Ride to send', 'store' => 'Waiting for stores', 'sent' => 'Sent', 'all' => 'All refunds'] as $key => $label)
                        <li class="nav-item">
                            <a class="nav-link {{ $filters['tab'] === $key ? 'active' : '' }}" href="{{ route('admin.store-refund.index', ['tab' => $key] + $filters) }}">{{ translate($label) }}@if($counts[$key]) ({{ $counts[$key] }})@endif</a>
                        </li>
                    @endforeach
                </ul>
                <form action="{{ route('admin.store-refund.index') }}" method="GET" class="d-flex flex-wrap flex-sm-nowrap gap-2">
                    <input type="hidden" name="tab" value="{{ $filters['tab'] }}">
                    <select name="store" class="form-select" style="width: 190px" onchange="this.form.submit()" aria-label="{{ translate('Store') }}">
                        <option value="">{{ translate('All_stores') }}</option>
                        @foreach($stores as $s)
                            <option value="{{ $s->id }}" {{ $filters['store'] === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>
                        @endforeach
                    </select>
                    <input type="search" name="search" value="{{ $filters['search'] }}" class="form-control" style="width: 230px" placeholder="{{ translate('Order #, number or reference') }}">
                    <button type="submit" class="btn btn-primary">{{ translate('search') }}</button>
                </form>
            </div>

            @forelse($rows as $r)
                @include('storemanagement::admin.refunds._card', ['r' => $r, 'withOrder' => true])
            @empty
                <div class="card"><div class="card-body text-center text-muted py-5">{{ $filters['tab'] === 'decide' ? translate('Nothing to decide.') : translate('Nothing here.') }}</div></div>
            @endforelse
            {{ $rows->links() }}
        </div>
    </div>
@endsection

@push('script')
    @include('storemanagement::admin.refunds._script')
@endpush
