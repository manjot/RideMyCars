<?php

namespace App\Services;

use App\Models\DriverProfile;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FcmService
{
    /**
     * Send push notification to a specific user (supporting both Rider and Driver app tokens).
     */
    public static function sendToUser(int $userId, string $title, string $body, array $data = [], string $sound = 'default'): bool
    {
        $user = User::with('driverProfile')->find($userId);
        if (!$user) {
            return false;
        }

        $targetRole = strtolower((string) ($data['target_role'] ?? ''));
        $tokens = [];

        if ($targetRole === 'driver') {
            $t = $user->driverProfile?->fcm_token
                ?: (in_array($user->role, ['driver', 'chauffeur', 'dispatcher'], true) ? $user->fcm_token : null);
            if (!empty($t)) {
                $tokens[] = $t;
            }
        } elseif ($targetRole === 'rider') {
            if (!empty($user->fcm_token)) {
                $tokens[] = $user->fcm_token;
            }
        } else {
            // 'all' or unspecified: deliver to every distinct token registered for this user (both apps if installed)
            if (!empty($user->fcm_token)) {
                $tokens[] = $user->fcm_token;
            }
            if (!empty($user->driverProfile?->fcm_token)) {
                $tokens[] = $user->driverProfile->fcm_token;
            }
        }

        $tokens = array_values(array_unique(array_filter($tokens)));

        if (empty($tokens)) {
            Log::info("[FcmService] No FCM token found for user #{$userId}");
            return false;
        }

        $data['recipient_user_id'] = (string) $userId;
        $anySuccess = false;
        foreach ($tokens as $token) {
            if (self::sendToToken($token, $title, $body, $data, $sound)) {
                $anySuccess = true;
            }
        }

        return $anySuccess;
    }

    /**
     * Send high-priority push notification to multiple drivers.
     */
    public static function sendToDrivers(array $driverUserIds, string $title, string $body, array $data = [], string $sound = 'incoming_order_ringtone'): int
    {
        $driverTokens = DriverProfile::whereIn('user_id', $driverUserIds)
            ->whereNotNull('fcm_token')
            ->pluck('fcm_token')
            ->filter()
            ->toArray();

        $userTokens = User::whereIn('id', $driverUserIds)
            ->whereNotNull('fcm_token')
            ->pluck('fcm_token')
            ->filter()
            ->toArray();

        $tokens = array_values(array_unique(array_merge($driverTokens, $userTokens)));

        if (empty($tokens)) {
            return 0;
        }

        $successCount = 0;
        foreach ($tokens as $token) {
            if (self::sendToToken($token, $title, $body, $data, $sound)) {
                $successCount++;
            }
        }

        return $successCount;
    }

    /**
     * Send FCM message directly to a device token (supports FCM HTTP v1 with Service Account OR Legacy Server Key fallback).
     */
    public static function sendToToken(string $token, string $title, string $body, array $data = [], string $sound = 'default'): bool
    {
        $isActionableRingtone = ($sound === 'incoming_order_ringtone');
        $type = strtolower((string) ($data['type'] ?? ''));
        $targetRole = strtolower((string) ($data['target_role'] ?? ''));
        $isAnnouncementOrAlert = in_array($type, ['admin_broadcast', 'announcement', 'ride_cancelled', 'delivery_cancelled', 'cancelled', 'support_update', 'dispute_update'], true)
            || $sound === 'default';

        // Always format data values as strings for FCM compatibility
        $stringData = [];
        foreach ($data as $k => $v) {
            $stringData[(string) $k] = is_array($v) || is_object($v) ? json_encode($v) : (string) $v;
        }
        $stringData['title'] = $title;
        $stringData['body'] = $body;
        $stringData['sound'] = $isActionableRingtone ? 'incoming_order_ringtone' : ($isAnnouncementOrAlert ? 'default' : 'silent');
        $stringData['is_actionable'] = $isActionableRingtone ? 'true' : 'false';
        $stringData['click_action'] = 'FLUTTER_NOTIFICATION_CLICK';

        if ($isActionableRingtone) {
            $androidChannelId = 'ridemycars_incoming_orders_v2';
        } elseif ($targetRole === 'driver') {
            $androidChannelId = 'ridemycars_driver_announcements';
        } else {
            $androidChannelId = 'ridemycars_alerts';
        }

        // 1. Prefer FCM HTTP v1 API if a Google Service Account JSON is configured
        $v1Config = self::resolveFcmV1Config();
        if ($v1Config !== null) {
            try {
                $accessToken = self::getGoogleOAuthAccessToken($v1Config);
                if ($accessToken) {
                    $v1Payload = [
                        'message' => [
                            'token' => $token,
                            'notification' => [
                                'title' => $title,
                                'body' => $body,
                            ],
                            'data' => $stringData,
                            'android' => [
                                'priority' => 'HIGH',
                                'notification' => [
                                    'channel_id' => $androidChannelId,
                                    'sound' => $isActionableRingtone ? 'incoming_order_ringtone' : 'default',
                                    'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                                ],
                            ],
                            'apns' => [
                                'headers' => [
                                    'apns-priority' => '10',
                                ],
                                'payload' => [
                                    'aps' => [
                                        'sound' => $isActionableRingtone ? 'incoming_order_ringtone.caf' : 'default',
                                        'content-available' => 1,
                                    ],
                                ],
                            ],
                        ],
                    ];

                    $url = "https://fcm.googleapis.com/v1/projects/{$v1Config['project_id']}/messages:send";
                    $response = Http::withToken($accessToken)
                        ->timeout(5)
                        ->post($url, $v1Payload);

                    if ($response->successful()) {
                        return true;
                    }
                    Log::warning("[FcmService] FCM v1 error {$response->status()}: {$response->body()}");
                }
            } catch (\Throwable $e) {
                Log::warning('[FcmService] FCM v1 exception: ' . $e->getMessage());
            }
        }

        // 2. Fallback to configured Legacy FCM server key (if present)
        $serverKey = SettingService::get('firebase.fcm_server_key')
            ?: config('services.firebase.fcm_server_key')
            ?: env('FIREBASE_FCM_SERVER_KEY');

        $notificationPayload = [
            'title' => $title,
            'body' => $body,
            'android_channel_id' => $androidChannelId,
            'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
            'sound' => $isActionableRingtone ? 'incoming_order_ringtone' : 'default',
        ];

        $payload = [
            'to' => $token,
            'priority' => ($isActionableRingtone || $isAnnouncementOrAlert) ? 'high' : 'normal',
            'content_available' => true,
            'notification' => $notificationPayload,
            'data' => $stringData,
        ];

        if ($serverKey) {
            try {
                $response = Http::withHeaders([
                    'Authorization' => 'key=' . trim($serverKey),
                    'Content-Type' => 'application/json',
                ])->timeout(5)->post('https://fcm.googleapis.com/fcm/send', $payload);

                if ($response->successful()) {
                    Log::info("[FcmService] Sent push to token successfully: {$response->body()}");
                    return true;
                }
                Log::warning("[FcmService] FCM send error {$response->status()}: {$response->body()}");
            } catch (\Throwable $e) {
                Log::warning('[FcmService] Push dispatch exception: ' . $e->getMessage());
            }
        } else {
            Log::info('[FcmService] No FCM credentials configured. Notification stored in-app for token: ' . substr($token, 0, 16) . '...');
        }

        return false;
    }

    private static function resolveFcmV1Config(): ?array
    {
        $rawJson = SettingService::get('firebase.service_account_json');
        $path = env('FIREBASE_CREDENTIALS') ?: storage_path('app/firebase-service-account.json');

        $decoded = null;
        if (is_string($rawJson) && str_starts_with(trim($rawJson), '{')) {
            $decoded = json_decode($rawJson, true);
        } elseif ($path && is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
        }

        if (is_array($decoded) && !empty($decoded['project_id']) && !empty($decoded['client_email']) && !empty($decoded['private_key'])) {
            return $decoded;
        }

        return null;
    }

    private static function getGoogleOAuthAccessToken(array $serviceAccount): ?string
    {
        $cacheKey = 'fcm_v1_oauth_token_' . md5($serviceAccount['client_email']);
        return Cache::remember($cacheKey, 3000, function () use ($serviceAccount) {
            $now = time();
            $header = self::base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claims = self::base64UrlEncode(json_encode([
                'iss' => $serviceAccount['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ]));

            $signature = '';
            $key = openssl_pkey_get_private($serviceAccount['private_key']);
            if (!$key || !openssl_sign("{$header}.{$claims}", $signature, $key, OPENSSL_ALGO_SHA256)) {
                return null;
            }

            $jwt = "{$header}.{$claims}." . self::base64UrlEncode($signature);
            $res = Http::asForm()->timeout(5)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

            if ($res->successful()) {
                return $res->json('access_token');
            }

            return null;
        });
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
