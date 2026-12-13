<?php

namespace App\Services;

use Google\Client as GoogleClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FirebaseService
{
    protected string $fcmUrl;

    public function __construct()
    {
        $this->fcmUrl = 'https://fcm.googleapis.com/v1/projects/' . env('FIREBASE_PROJECT_ID') . '/messages:send';
    }

    public function getAccessToken(): string
    {
        $cached = cache()->get('firebase_access_token');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $client = new GoogleClient();
        $client->setAuthConfig(config('firebase.credentials'));
        $client->addScope('https://www.googleapis.com/auth/firebase.messaging');

        $token = $client->fetchAccessTokenWithAssertion();

        if (empty($token['access_token'])) {
            Log::error('FCM: unable to obtain access token', ['response' => $token]);

            throw new \RuntimeException('Unable to obtain Firebase access token');
        }

        cache()->put('firebase_access_token', $token['access_token'], 3500);

        return $token['access_token'];
    }

    public function getFcmUrl(): string
    {
        return $this->fcmUrl;
    }

    /**
     * @param  array<string,int|string>  $notificationIds  Map of fb_token => in-app notification id.
     * @return array{attempted:int,sent:int,failed:int,invalid:int}
     *         "invalid" counts dead tokens (unregistered / wrong app) that are
     *         cleaned up; "failed" counts real delivery failures (network,
     *         payload/serialization errors) that are worth retrying.
     */
    public function sendNotification(array $tokens, array $data = [], array $notificationIds = []): array
    {
        $tokens = array_values(array_unique(array_filter($tokens, function ($token) {
            return is_string($token) && $token !== '';
        })));

        if (empty($tokens)) {
            Log::warning('FCM: sendNotification called with empty token list');

            return ['attempted' => 0, 'sent' => 0, 'failed' => 0, 'invalid' => 0];
        }

        $accessToken = $this->getAccessToken();

        $notification = [
            'title' => $data['title'],
            'body'  => $data['body'],
        ];

        if (array_key_exists('image', $data)) {
            $notification['image'] = $data['image'];
        }

        $notify = [];
        if (array_key_exists('notify', $data)) {
            $notify = array_filter((array) $data['notify'], function ($value) {
                if (is_array($value) || is_object($value)) {
                    return false; // skip anything not serializable as string
                }
                return is_string($value) || is_int($value) || is_bool($value);
            });
        }

        // Always inject title and body into data payload
        // Mobile app reads from data, not notification object
        $notify['title'] = $data['title'];
        $notify['body']  = $data['body'];
        if (array_key_exists('image', $data)) {
            $notify['image'] = $data['image'];
        }

        // FCM requires all data values to be strings
        $notify = array_map('strval', $notify);

        Log::info('FCM sending to ' . count($tokens) . ' tokens', [
            'notification' => $notification,
            'data'         => $notify,
        ]);

        // Send in parallel (bounded chunks) instead of one-by-one. Sending
        // sequentially took ~1s per token which risks PHP/FPM timeouts on large
        // token lists, causing notifications to never be delivered.
        $results      = [];
        $sentCount    = 0;
        $failedCount  = 0;
        $invalidCount = 0;

        foreach (array_chunk($tokens, 100) as $chunk) {
            try {
                $responses = Http::pool(function ($pool) use ($chunk, $accessToken, $notification, $notify, $notificationIds) {
                    foreach ($chunk as $index => $token) {
                        // Per-token data: attach this device owner's in-app
                        // (database) notification id so the mobile app can mark
                        // it as read. Everything else is unchanged.
                        $tokenData = $notify;
                        if (isset($notificationIds[$token]) && $notificationIds[$token] !== null && $notificationIds[$token] !== '') {
                            $tokenData['notification_id'] = (string) $notificationIds[$token];
                        }

                        $pool->as((string) $index)
                            ->withToken($accessToken)
                            ->timeout(30)
                            ->post($this->fcmUrl, [
                                'message' => [
                                    'token'        => $token,
                                    'notification' => $notification,
                                    'data'         => $tokenData,
                                    'android'      => [
                                        'priority'     => 'high',
                                        'notification' => [
                                            'sound'      => 'default',
                                            'channel_id' => 'default',
                                        ],
                                    ],
                                    'apns' => [
                                        'payload' => [
                                            'aps' => [
                                                'sound' => 'default',
                                                'badge' => 1,
                                            ],
                                        ],
                                    ],
                                ],
                            ]);
                    }
                });
            } catch (\Throwable $e) {
                // The pool throws before any request is sent when the payload
                // cannot be json_encoded (e.g. malformed UTF-8 in the body),
                // so nothing from this chunk was delivered.
                $failedCount += count($chunk);
                Log::error('FCM pool failed', [
                    'message' => $e->getMessage(),
                    'tokens'  => count($chunk),
                ]);
                continue;
            }

            foreach ($chunk as $index => $token) {
                $results[$token] = $responses[$index] ?? null;
            }
        }

        foreach ($results as $token => $response) {
            if (! $response instanceof \Illuminate\Http\Client\Response) {
                $failedCount++;
                Log::error('FCM send error', [
                    'token' => substr($token, 0, 30) . '...',
                    'error' => is_object($response)
                        ? get_class($response) . ': ' . $response->getMessage()
                        : (string) $response,
                ]);

                continue;
            }

            if ($response->failed()) {
                $body      = $response->json();
                $errorCode = $body['error']['details'][0]['errorCode'] ?? null;
                $status    = $response->status();

                // ── Stale token cleanup ───────────────────────────────────
                // FCM returns 404 + UNREGISTERED when the device token is no
                // longer valid (app uninstalled, token rotated, etc.).
                // Keeping these tokens wastes API quota and pollutes logs,
                // so we null them out immediately rather than deleting the
                // client row (preserving the client's other data/preferences).
                if ($status === 404 && $errorCode === 'UNREGISTERED') {
                    DB::table('clients')
                        ->where('fb_token', $token)
                        ->update(['fb_token' => null]);

                    // Guests carry the same token and were never cleaned up,
                    // so they kept receiving (and failing) forever.
                    DB::table('guests')
                        ->where('fb_token', $token)
                        ->update(['fb_token' => null]);

                    $invalidCount++;

                    Log::info('FCM stale token removed from clients/guests', [
                        'token' => substr($token, 0, 30) . '...',
                    ]);

                    continue;
                }

                if (in_array($errorCode, ['INVALID_ARGUMENT', 'SENDER_ID_MISMATCH'], true)) {
                    $invalidCount++;
                } else {
                    $failedCount++;
                }

                Log::error('FCM send failed', [
                    'token'  => substr($token, 0, 30) . '...',
                    'status' => $status,
                    'body'   => $body,
                ]);
            } else {
                $sentCount++;
                Log::info('FCM send success', [
                    'token'    => substr($token, 0, 30) . '...',
                    'response' => $response->json(),
                ]);
            }
        }

        if ($failedCount > 0) {
            Log::warning('FCM batch finished with failures', [
                'attempted' => count($tokens),
                'sent'      => $sentCount,
                'failed'    => $failedCount,
                'invalid'   => $invalidCount,
            ]);
        }

        return [
            'attempted' => count($tokens),
            'sent'      => $sentCount,
            'failed'    => $failedCount,
            'invalid'   => $invalidCount,
        ];
    }
}