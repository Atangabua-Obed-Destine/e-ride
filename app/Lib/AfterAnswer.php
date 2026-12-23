<?php

namespace App\Lib;

use App\Jobs\SendPushNotificationJob;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Work the person does not have to wait for: done once their answer has left, when no trip is
 * locked and no transaction is open any more. Telling thirty drivers "taken" one by one used
 * to happen inside the accept, with the trip locked. In a command it is done at once.
 */
class AfterAnswer
{
    public static function run(callable $work): void
    {
        $safe = function () use ($work) {
            try {
                \Modules\ZoneManagement\Lib\AdminCity::without($work);
            } catch (Throwable $e) {
                Log::warning('After the answer: ' . $e->getMessage(), ['at' => basename($e->getFile()) . ':' . $e->getLine()]);
            }
        };
        app()->runningInConsole() ? $safe() : app()->terminating($safe);
    }

    /**
     * A push to each of these people, and their app's live event when the websocket runs.
     * @param class-string|null $event a broadcast event taking (user, trip)
     */
    public static function tell(array $notification, iterable $people, ?string $event = null, $trip = null): void
    {
        self::run(function () use ($notification, $people, $event, $trip) {
            (new SendPushNotificationJob($notification, $people))->handle();
            if ($event && checkReverbConnection()) {
                foreach ($people as $person) {
                    try {
                        $person->user && $event::broadcast($person->user, $trip);
                    } catch (Throwable) {
                    }
                }
            }
        });
    }
}
