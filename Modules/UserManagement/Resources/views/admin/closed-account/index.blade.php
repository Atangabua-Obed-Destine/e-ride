@extends('adminmodule::layouts.master')

@section('title', translate('Closed accounts'))

@section('content')
    @php($sources = ['app' => 'In the app', 'web' => 'On the website', 'admin' => 'By staff'])
    <div class="main-content">
        <div class="container-fluid">
            <h2 class="fs-22 mb-3">{{ translate('Closed accounts') }}</h2>
            @include('usermanagement::admin.closed-account._nav', ['active' => $tab])
            <div class="card">
                <div class="card-body">
                    <p class="fs-12 text-muted">
                        @if ($tab === 'waiting')
                            {{ translate('These people closed their account. On the day shown, everything that says who they are is deleted. Until then you can open the account again if they ask for it.') }}
                        @elseif ($tab === 'hidden')
                            {{ translate('Closed, and still in the system: only staff see them. Open the account again, or remove the person completely.') }}
                        @else
                            {{ translate('Nothing says who these people were. Their trips, orders and payments stay in the accounts.') }}
                        @endif
                    </p>
                    <form class="d-flex flex-wrap gap-2 mb-3" method="GET" action="{{ route('admin.closed-accounts.index') }}">
                        <input type="hidden" name="tab" value="{{ $tab }}">
                        @if ($tab !== 'erased')
                            <input type="search" name="search" class="form-control" style="max-width: 260px" value="{{ $search }}" placeholder="{{ translate('Name or number') }}">
                        @endif
                        <select name="type" class="form-select" style="max-width: 200px" onchange="this.form.submit()">
                            <option value="">{{ translate('Customers and drivers') }}</option>
                            <option value="customer" @selected($type === 'customer')>{{ translate('Customers') }}</option>
                            <option value="driver" @selected($type === 'driver')>{{ translate('Drivers') }}</option>
                        </select>
                        <button class="btn btn-primary">{{ translate('Search') }}</button>
                    </form>
                    <div class="table-responsive">
                        <table class="table table-borderless align-middle">
                            <thead class="table-light"><tr>
                                <th>{{ translate('Person') }}</th><th>{{ translate('Closed') }}</th>
                                <th>{{ $tab === 'waiting' ? translate('Removed on') : ($tab === 'erased' ? translate('Removed') : translate('State')) }}</th>
                                @if ($tab !== 'erased')<th class="text-center">{{ translate('Action') }}</th>@endif
                            </tr></thead>
                            <tbody>
                            @forelse ($rows as $person)
                                @php($closure = $closures[$person->id] ?? null)
                                <tr>
                                    <td>
                                        @if ($tab === 'erased')
                                            <span class="text-muted">{{ translate('Deleted account') }}</span> <span class="fs-12 text-muted">{{ substr($person->id, 0, 8) }}</span>
                                        @else
                                            <span class="fw-semibold">{{ trim($person->first_name . ' ' . $person->last_name) ?: '-' }}</span><div class="fs-12 text-muted">{{ $person->phone }}</div>
                                        @endif
                                        <div class="fs-12 text-muted">{{ translate($person->user_type === 'driver' ? 'Driver' : 'Customer') }}</div>
                                    </td>
                                    <td class="fs-12 text-nowrap">{{ $person->deleted_at?->format('d M Y, H:i') }}<div class="text-muted">{{ translate($sources[$closure?->source ?? 'admin'] ?? 'By staff') }}</div></td>
                                    <td class="fs-12">
                                        @if ($tab === 'waiting')
                                            <span class="fw-semibold text-nowrap">{{ $closure?->erase_on?->format('d M Y') }}</span>
                                            @if ($closure?->waits_for)
                                                <div class="text-warning">{{ translate('Waits') }}: {{ \Modules\UserManagement\Service\AccountClosing::waitWords($closure->waits_for) }}</div>
                                            @elseif ($closure?->erase_on)
                                                <div class="text-muted">{{ $closure->erase_on->isPast() ? translate('Within the hour') : $closure->erase_on->diffForHumans() }}</div>
                                            @endif
                                        @elseif ($tab === 'erased')
                                            {{ $closure?->erased_at?->format('d M Y, H:i') }}
                                        @else
                                            {{ translate('Hidden') }}
                                        @endif
                                    </td>
                                    @if ($tab !== 'erased')
                                        <td>
                                            @can('super-admin')
                                                <div class="d-flex flex-wrap gap-2 justify-content-center align-items-start">
                                                    <form action="{{ route('admin.closed-accounts.keep', $person->id) }}" method="POST">@csrf @method('PUT')
                                                        <button class="btn btn-sm btn-outline-primary text-nowrap">{{ translate('Open it again') }}</button>
                                                    </form>
                                                    <details>
                                                        <summary class="btn btn-sm btn-outline-danger text-nowrap">{{ translate('Remove now') }}</summary>
                                                        <form action="{{ route('admin.closed-accounts.erase', $person->id) }}" method="POST" class="mt-2 fs-12" style="max-width: 260px">@csrf @method('DELETE')
                                                            <label class="d-flex gap-2 align-items-start mb-2" style="text-transform: none"><input type="checkbox" name="sure" value="1" class="mt-1" required>
                                                                <span>{{ translate('I understand: everything about this person is deleted, and this cannot be undone.') }}</span></label>
                                                            <button class="btn btn-sm btn-danger">{{ translate('Remove for good') }}</button>
                                                        </form>
                                                    </details>
                                                </div>
                                            @else
                                                <span class="fs-12 text-muted">{{ translate('Head office only') }}</span>
                                            @endcan
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-center text-muted py-5">{{ translate('Nobody here.') }}</td></tr>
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
