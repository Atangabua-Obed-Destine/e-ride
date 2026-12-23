<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * A trip is changed or read by its own people only: ->middleware('trip.owner:customer') is
 * the customer who booked it, ':driver' the driver who has it, ':either' one of the two.
 * Somebody else's trip answers like a trip that does not exist.
 */
class TripOwner
{
    public function handle(Request $request, Closure $next, string $side = 'either'): Response
    {
        $tripId = $request->input('trip_request_id')
            ?? $request->route('trip_request_id')
            ?? $request->route('ride_request_id')
            ?? $request->route('tripId');
        if (!$tripId) {
            return $next($request);
        }
        $me = (string)auth('api')->id();
        $trip = is_string($tripId) && $me !== ''
            ? DB::table('trip_requests')->where('id', $tripId)->first(['customer_id', 'driver_id'])
            : null;
        $people = !$trip ? [] : match ($side) {
            'customer' => [(string)$trip->customer_id],
            'driver' => [(string)$trip->driver_id],
            default => [(string)$trip->customer_id, (string)$trip->driver_id],
        };
        if (!in_array($me, $people, true)) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        return $next($request);
    }
}
