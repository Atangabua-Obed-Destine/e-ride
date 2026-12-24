<?php


use Illuminate\Support\Facades\Http;
use Modules\UserManagement\Entities\AppNotification;
use Illuminate\Support\Facades\Cache;

if (!function_exists('appNotificationData')) {
    /**
     * What a stored notification is about, so the notification list can open the
     * same screen as the push: the ids from the push data (top level or "extra")
     * and the sender's name for chats.
     */
    function appNotificationData(array $notificationData = [], $user_name = null): ?array
    {
        $flat = array_merge(is_array($notificationData['extra'] ?? null) ? $notificationData['extra'] : [], $notificationData);
        $keep = array_filter(array_intersect_key($flat, array_flip([
            'conversation_id', 'item_code', 'shop_slug', 'order_id', 'booking_id', 'job_code', 'application_id', 'listing_id', 'sender_name',
            'bus_booking_id', 'bus_departure_id', 'hotel_inquiry_id', 'zama_deal_id', 'as_shop',
        ])), fn($v) => is_scalar($v) && (string)$v !== '');
        $name = trim((string)($user_name ?? ''));
        if ($name !== '') {
            $keep['user_name'] = $name;
        }
        return $keep ? array_map('strval', $keep) : null;
    }
}

if (!function_exists('sendDeviceNotification')) {
    function sendDeviceNotification($fcm_token, $title, $description, $status, $image = null, $ride_request_id = null, $type = null, $notification_type = null, $action = null, $user_id = null, $user_name = null, array $notificationData = []): bool|string
    {
        if ($user_id) {
            AppNotification::create([
                'user_id' => $user_id,
                'ride_request_id' => $ride_request_id,
                'title' => $title ?? 'Title Not Found',
                'description' => $description ?? 'Description Not Found',
                'type' => $type,
                'notification_type' => $notification_type,
                'action' => $action,
                'data' => appNotificationData($notificationData, $user_name),
                'is_read' => 0,
            ]);
        }
        $postData = buildDeviceNotificationPayload(
            fcm_token: $fcm_token,
            title: $title,
            description: $description,
            status: $status,
            image: $image,
            ride_request_id: $ride_request_id,
            type: $type,
            action: $action,
            user_name: $user_name,
            notificationData: $notificationData
        );

        // Google is asked once the person has their answer: on a slow line it held a driver's "End
        // trip" (and the trip's lock) for seconds. Nobody waits for the result.
        \App\Lib\AfterAnswer::run(fn() => sendNotificationToHttp($postData));
        return true;
    }
}

if (!function_exists('sendBatchDeviceNotification')) {
    function sendBatchDeviceNotification(array $notifications, int $chunkSize = 50): array
    {
        if (empty($notifications)) {
            return [];
        }

        $now = now();
        $appNotifications = [];
        $payloads = [];

        foreach ($notifications as $notification) {
            if (empty($notification['fcm_token'])) {
                continue;
            }

            $title = $notification['title'] ?? 'Title Not Found';
            $description = $notification['description'] ?? 'Description Not Found';
            $rideRequestId = $notification['ride_request_id'] ?? null;
            $type = $notification['type'] ?? null;
            $notificationType = $notification['notification_type'] ?? null;
            $action = $notification['action'] ?? null;
            $userId = $notification['user_id'] ?? null;

            if ($userId) {
                $appNotifications[] = [
                    'user_id' => $userId,
                    'ride_request_id' => $rideRequestId,
                    'title' => $title,
                    'description' => $description,
                    'type' => $type,
                    'notification_type' => $notificationType,
                    'action' => $action,
                    'data' => ($d = appNotificationData($notification['notificationData'] ?? [], $notification['user_name'] ?? null)) ? json_encode($d) : null,
                    'is_read' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $payloads[] = buildDeviceNotificationPayload(
                fcm_token: $notification['fcm_token'],
                title: $title,
                description: $description,
                status: $notification['status'] ?? 0,
                image: $notification['image'] ?? null,
                ride_request_id: $rideRequestId,
                type: $type,
                action: $action,
                user_name: $notification['user_name'] ?? null,
                notificationData: $notification['notificationData'] ?? []
            );
        }

        if (!empty($appNotifications)) {
            AppNotification::insert($appNotifications);
        }

        return sendNotificationsToHttpBatch($payloads, $chunkSize);
    }
}

if (!function_exists('sendTopicNotification')) {
    function sendTopicNotification($topic, $title, $description, $image = null, $ride_request_id = null, $type = null, $sentBy = null, $tripReferenceId = null, $route = null, $action = null, $status = null): bool|string
    {

        $imageURL = $image ? asset('storage/app/public/push-notification/' . $image) : null;
        $postData = [
            'message' => [
                'topic' => $topic,
                'data' => [
                    'title' => (string)$title,
                    'body' => (string)$description,
                    "ride_request_id" => (string)$ride_request_id,
                    "type" => (string)$type,
                    "title_loc_key" => (string)$ride_request_id,
                    "body_loc_key" => (string)$type,
                    "image" => (string)$imageURL,
                    "sound" => "notification.wav",
                    "android_channel_id" => "hexaride",
                    "sent_by" => (string)$sentBy,
                    "trip_reference_id" => (string)$tripReferenceId,
                    "route" => (string)$route,
                    "action" => (string)$action,
                    'status' => (string)$status,
                ],
                'notification' => [
                    'title' => (string)$title,
                    'body' => (string)$description,
                    "image" => (string)$imageURL,
                ],
                "android" => [
                    'priority' => 'high',
                    "notification" => [
                        "channelId" => "hexaride"
                    ]
                ],
                "apns" => [
                    "payload" => [
                        "aps" => [
                            "sound" => "notification.wav"
                        ]
                    ],
                    'headers' => [
                        'apns-priority' => '10',
                    ],
                ],
            ]
        ];
        // Google is asked once the person has their answer: on a slow line it held a driver's "End
        // trip" (and the trip's lock) for seconds. Nobody waits for the result.
        \App\Lib\AfterAnswer::run(fn() => sendNotificationToHttp($postData));
        return true;
    }
}

/**
 * @param string $url
 * @param string $postdata
 * @param array $header
 * @return bool|string
 */
function sendCurlRequest(string $url, string $postdata, array $header): string|bool
{
    $ch = curl_init();
    $timeout = 120;
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postdata);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $header);

    // Get URL content
    $result = curl_exec($ch);
    curl_close($ch);

    return $result;
}

function buildDeviceNotificationPayload($fcm_token, $title, $description, $status, $image = null, $ride_request_id = null, $type = null, $action = null, $user_name = null, array $notificationData = []): array
{
    $imageUrl = $image ? asset("storage/app/public/push-notification/$image") : null;

    $payload = [
        'message' => [
            'token' => $fcm_token,
            'data' => [
                'title' => (string)$title,
                'body' => (string)$description,
                'status' => (string)$status,
                "ride_request_id" => (string)$ride_request_id,
                "type" => (string)$type,
                "user_name" => (string)$user_name,
                "title_loc_key" => (string)$ride_request_id,
                "body_loc_key" => (string)$type,
                "image" => (string)$imageUrl,
                "action" => (string)$action,
                "reward_type" => (string)($notificationData['reward_type'] ?? null),
                "reward_amount" => (string)($notificationData['reward_amount'] ?? 0),
                "next_level" => (string)($notificationData['next_level'] ?? null),
                "sound" => "notification.wav",
                "android_channel_id" => "hexaride",
                "new_trip_id" => (string)($notificationData['new_trip_id'] ?? null),
                "trip_readable_id" => (string)($notificationData['readable_id'] ?? null),
                "trip_cancellation_time" => (string)($notificationData['cancellation_time'] ?? null),
                // Homes & spaces: the listing the push is about.
                "listing_id" => (string)($notificationData['listing_id'] ?? null),
                "pickup_address" => (string)($notificationData['pickup_address'] ?? null),
                "estimated_fare" => (string)($notificationData['estimated_fare'] ?? null),
            ]
            // E-Ride Market: the chat, item or shop the push is about (only when present).
            + array_map('strval', array_filter(array_intersect_key($notificationData,
                array_flip(['conversation_id', 'item_code', 'shop_slug', 'order_id', 'booking_id', 'job_code', 'application_id',
                    // E-Ride Bus Travel: the booking, or the departure a seat freed up on.
                    'bus_booking_id', 'bus_departure_id', 'hotel_inquiry_id',
                    // Zama: the deal between a reseller and a shop.
                    'zama_deal_id',
                    // Shop team: the shop the staff member works as when they open it.
                    'as_shop'])), fn($v) => $v !== null && $v !== '')),
            'notification' => [
                'title' => (string)$title,
                'body' => (string)$description,
                "image" => (string)$imageUrl,
            ],
            "android" => [
                'priority' => 'high',
                "notification" => [
                    "channel_id" => "hexaride",
                    "sound" => "notification.wav",
                    "icon" => "notification_icon",
                ]
            ],
            "apns" => [
                "payload" => [
                    "aps" => [
                        "sound" => "notification.wav"
                    ]
                ],
                'headers' => [
                    'apns-priority' => '10',
                ],
            ],
        ]
    ];

    // Extra string fields for the apps (chat: message id, sender, preview).
    foreach (($notificationData['extra'] ?? []) as $key => $value) {
        $payload['message']['data'][(string)$key] = (string)$value;
    }

    // Chat messages also go to Android as data-only messages: the apps show a
    // conversation notification (sender, the actual text, earlier lines, a
    // Reply action) and skip it when that chat is already open on screen.
    // iOS gets a visible alert grouped per conversation.
    if ($action === 'new_message' && !empty($notificationData['extra']['channel_id'])) {
        $extra = $notificationData['extra'];
        unset($payload['message']['notification'], $payload['message']['android']['notification']);
        $payload['message']['apns']['payload']['aps']['alert'] = [
            'title' => (string)(($extra['sender_name'] ?? '') !== '' ? $extra['sender_name'] : $title),
            'body' => (string)(($extra['chat_body'] ?? '') !== '' ? $extra['chat_body'] : $description),
        ];
        $payload['message']['apns']['payload']['aps']['thread-id'] = (string)$extra['channel_id'];
    }

    // New ride / parcel requests go to Android as data-only messages so the
    // driver app can show its own call-style alert (looping ringtone, lock
    // screen, View / Dismiss). With a `notification` block Android would show
    // a plain notification itself and the app could not make it ring. iOS
    // keeps a visible alert through APNs. Every other push is unchanged.
    if (in_array($action, ['new_ride_request', 'new_parcel_request'], true)) {
        unset($payload['message']['notification'], $payload['message']['android']['notification']);
        $payload['message']['android']['ttl'] = '30s';
        $payload['message']['apns']['payload']['aps']['alert'] = [
            'title' => (string)$title,
            'body' => (string)$description,
        ];
    }

    // "The customer paid the booking deposit": the driver app rings briefly
    // (same call-style alert) so a driver waiting with the phone away knows to
    // set off. Data-only on Android for the same reason as new requests.
    if ($action === 'deposit_paid') {
        unset($payload['message']['notification'], $payload['message']['android']['notification']);
        $payload['message']['android']['ttl'] = '120s';
        $payload['message']['apns']['payload']['aps']['alert'] = [
            'title' => (string)$title,
            'body' => (string)$description,
        ];
    }

    // "A driver accepted: pay the deposit": the customer app rings (call-style alert) for the few
    // minutes there are to pay. Data-only on Android, so the app itself can ring while it is closed.
    if (($notificationData['extra']['ring'] ?? null) === 'deposit') {
        unset($payload['message']['notification'], $payload['message']['android']['notification']);
        $payload['message']['android']['ttl'] = '170s';
        $payload['message']['apns']['payload']['aps']['alert'] = [
            'title' => (string)$title,
            'body' => (string)$description,
        ];
    }

    return $payload;
}

function sendNotificationToHttp(array|null $data): bool|string|null
{
    $key = Cache::rememberForever('server_key', function () {
        return json_decode(businessConfig('server_key')?->value);
    });

    if (!$key) return false;

    $accessTokenData = Cache::get('firebase_access_token');

    if ($accessTokenData && isset($accessTokenData['access_token']) && isset($accessTokenData['expires_at'])) {
        $expiresAt = $accessTokenData['expires_at'];
        if ($expiresAt > time()) {
            $accessToken = $accessTokenData['access_token'];
        } else {
            $accessToken = fetchAndCacheAccessToken($key);
        }
    } else {
        $accessToken = fetchAndCacheAccessToken($key);
    }

    if (!$accessToken) {
        return false;
    }

    $url = 'https://fcm.googleapis.com/v1/projects/' . $key->project_id . '/messages:send';
    $headers = [
        'Authorization' => 'Bearer ' . $accessToken,
        'Content-Type' => 'application/json',
    ];
    try {
        $response = Http::withHeaders($headers)->connectTimeout(4)->timeout(10)->post($url, $data);
        // For System health: refused by Google (key, quota) is an outage; a phone that is gone is not.
        \App\Lib\Health::push($response->successful() || in_array($response->status(), [400, 404], true), (string)$response->status());
        if ($response->successful()) {
            return true;
        }
        return false;
    } catch (\Exception $exception) {
        \Illuminate\Support\Facades\Log::error('FCM Push failed', ['exception' => $exception]);
        return false;
    }
}

function sendNotificationsToHttpBatch(array $payloads, int $chunkSize = 50): array
{
    if (empty($payloads)) {
        return [];
    }

    $key = Cache::rememberForever('server_key', function () {
        return json_decode(businessConfig('server_key')?->value);
    });

    if (!$key) return [];

    $accessTokenData = Cache::get('firebase_access_token');

    if ($accessTokenData && isset($accessTokenData['access_token']) && isset($accessTokenData['expires_at'])) {
        $expiresAt = $accessTokenData['expires_at'];
        if ($expiresAt > time()) {
            $accessToken = $accessTokenData['access_token'];
        } else {
            $accessToken = fetchAndCacheAccessToken($key);
        }
    } else {
        $accessToken = fetchAndCacheAccessToken($key);
    }

    if (!$accessToken) {
        return array_fill(0, count($payloads), false);
    }

    $url = 'https://fcm.googleapis.com/v1/projects/' . $key->project_id . '/messages:send';
    $headers = [
        'Authorization' => 'Bearer ' . $accessToken,
        'Content-Type' => 'application/json',
    ];

    $results = [];
    foreach (array_chunk($payloads, $chunkSize) as $chunk) {
        try {
            $responses = Http::pool(function ($pool) use ($chunk, $headers, $url) {
                return array_map(
                    fn($payload) => $pool->withHeaders($headers)->connectTimeout(4)->timeout(15)->post($url, $payload),
                    $chunk
                );
            });

            // One that could not be sent at all comes back as an exception, not an answer.
            $answers = array_filter($responses, fn($r) => $r instanceof \Illuminate\Http\Client\Response);
            foreach ($responses as $response) {
                $results[] = $response instanceof \Illuminate\Http\Client\Response && $response->successful();
            }
            \App\Lib\Health::push(collect($answers)->contains(fn($r) => $r->successful() || in_array($r->status(), [400, 404], true)), $answers ? (string)reset($answers)->status() : 'no answer');
        } catch (\Exception $exception) {
            \Illuminate\Support\Facades\Log::error('Batch FCM Push failed', ['exception' => $exception]);
            $results = array_merge($results, array_fill(0, count($chunk), false));
        }
    }

    return $results;
}

function fetchAndCacheAccessToken($key)
{
    $accessTokenData = getAccessToken($key);

    if ($accessTokenData['status'] && isset($accessTokenData['data'])) {
        $expiresAt = time() + 3600;
        $data = [
            'access_token' => $accessTokenData['data'],
            'expires_at' => $expiresAt
        ];

        Cache::put('firebase_access_token', $data, 3500);
        return $accessTokenData['data'];
    }

    return false;
}

function getAccessToken($key): array|string
{
    $jwtToken = [
        'iss' => $key->client_email,
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud' => 'https://oauth2.googleapis.com/token',
        'exp' => time() + 3600,
        'iat' => time(),
    ];

    $jwtHeader = base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $jwtPayload = base64UrlEncode(json_encode($jwtToken));
    $unsignedJwt = $jwtHeader . '.' . $jwtPayload;
    openssl_sign($unsignedJwt, $signature, $key->private_key, OPENSSL_ALGO_SHA256);
    $jwt = $unsignedJwt . '.' . base64_encode($signature);

    $response = Http::asForm()->connectTimeout(4)->timeout(10)->post('https://oauth2.googleapis.com/token', [
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => $jwt,
    ]);
    if ($response->failed()) {
        return [
            'status' => false,
            'data' => $response->json()
        ];

    }
    return [
        'status' => true,
        'data' => $response->json('access_token')
    ];
}

function base64UrlEncode($data)
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}
