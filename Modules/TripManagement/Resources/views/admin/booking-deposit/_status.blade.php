@php
    $depositBadge = [
        'awaiting' => ['warning', 'Waiting_for_payment'],
        'paid' => ['info', 'Paid_held_by_E-Ride'],
        'applied' => ['success', 'Counted_toward_the_fare'],
        'held' => ['warning', 'Held: E-Ride decides'],
        'forfeited' => ['danger', 'Not given back'],
        'refunded' => ['secondary', 'Given back'],
        'expired' => ['light', 'Not_paid'],
    ][$status] ?? ['light', $status];
@endphp
<span class="badge badge-{{ $depositBadge[0] }} text-capitalize">{{ translate($depositBadge[1]) }}</span>
