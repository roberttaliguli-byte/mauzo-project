<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Firebase Cloud Messaging (HTTP v1) sender, implemented directly
 * against the Google APIs with a service-account key — no SDK
 * dependency (zero extra composer requirements, no ext-sodium).
 *
 * Mirrors SMSService's contract: never throws to the caller. When
 * FIREBASE_CREDENTIALS is unset/missing, isConfigured() is false and
 * every send is a recorded no-op, so local/dev and unconfigured
 * production simply skip push while business logic proceeds.
 */
class FcmService
{
    /** Android notification channel ids created by the app. */
    public const CHANNELS = [
        'critical'  => 'mauzo_critical',
        'important' => 'mauzo_business',
        'info'      => 'mauzo_info',
    ];

    /** @var array<string,mixed>|null */
    private ?array $credentials = null;
    private bool $credentialsLoaded = false;

    public function isConfigured(): bool
    {
        return $this->credentials() !== null;
    }

    /**
     * Send one notification to many device tokens.
     *
     * @param  string[] $tokens
     * @param  array<string,string> $data  FCM data payload (string values only)
     * @return array{sent:int,failed:int,pruned:string[],error:?string,configured:bool}
     */
    public function sendMulticast(array $tokens, string $title, string $body, array $data = [], string $priority = 'important'): array
    {
        $result = [
            'sent'       => 0,
            'failed'     => 0,
            'pruned'     => [],
            'error'      => null,
            'configured' => $this->isConfigured(),
        ];

        if (!$result['configured']) {
            $result['error'] = 'Firebase credentials not configured';

            return $result;
        }

        $tokens = array_values(array_unique(array_filter($tokens)));
        if (empty($tokens)) {
            return $result;
        }

        $retriedAuth = false;
        foreach ($tokens as $token) {
            $response = $this->sendOne($token, $title, $body, $data, $priority);

            // Expired access token → refresh once and retry this token.
            if ($response['status'] === 401 && !$retriedAuth) {
                $retriedAuth = true;
                Cache::forget($this->accessTokenCacheKey());
                $response = $this->sendOne($token, $title, $body, $data, $priority);
            }

            if ($response['ok']) {
                $result['sent']++;
                continue;
            }

            $result['failed']++;
            $result['error'] = $response['error'];

            if ($response['prune']) {
                $result['pruned'][] = $token;
            }
        }

        return $result;
    }

    /**
     * @param  array<string,string> $data
     * @return array{ok:bool,status:int,error:?string,prune:bool}
     */
    private function sendOne(string $token, string $title, string $body, array $data, string $priority): array
    {
        try {
            $credentials = $this->credentials();
            $projectId   = config('firebase.project_id') ?: ($credentials['project_id'] ?? null);
            if (!$projectId) {
                return ['ok' => false, 'status' => 0, 'error' => 'Missing Firebase project_id', 'prune' => false];
            }

            $isHigh = $priority === 'critical' || $priority === 'important';
            $channelId = self::CHANNELS[$priority] ?? self::CHANNELS['important'];

            $message = [
                'token' => $token,
                'notification' => [
                    'title' => $title,
                    'body'  => $body,
                ],
                'android' => [
                    'priority' => $isHigh ? 'HIGH' : 'NORMAL',
                    'notification' => [
                        'channel_id' => $channelId,
                    ],
                ],
                'apns' => [
                    'headers' => [
                        'apns-priority' => $isHigh ? '10' : '5',
                    ],
                ],
            ];

            if (!empty($data)) {
                $message['data'] = $data;
            }

            $response = Http::withToken($this->accessToken())
                ->timeout(15)
                ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                    'message' => $message,
                ]);

            if ($response->successful()) {
                return ['ok' => true, 'status' => $response->status(), 'error' => null, 'prune' => false];
            }

            $errorBody = $response->json('error') ?? [];
            $reason = $this->errorReason($errorBody);
            $prune  = in_array($reason, ['UNREGISTERED', 'SENDER_ID_MISMATCH'], true);
            $messageText = $errorBody['message'] ?? ('FCM HTTP ' . $response->status());

            Log::warning('FCM send failed', [
                'status' => $response->status(),
                'reason' => $reason,
                'error'  => $messageText,
            ]);

            return [
                'ok'     => false,
                'status' => $response->status(),
                'error'  => trim(($reason ? $reason . ': ' : '') . $messageText),
                'prune'  => $prune,
            ];
        } catch (\Throwable $e) {
            Log::warning('FCM send exception: ' . $e->getMessage());

            return ['ok' => false, 'status' => 0, 'error' => $e->getMessage(), 'prune' => false];
        }
    }

    private function errorReason(array $error): ?string
    {
        foreach (($error['details'] ?? []) as $detail) {
            if (is_array($detail) && !empty($detail['reason'])) {
                return (string) $detail['reason'];
            }
        }

        return isset($error['status']) ? (string) $error['status'] : null;
    }

    private function accessToken(): string
    {
        $cacheKey = $this->accessTokenCacheKey();

        return Cache::remember($cacheKey, 3300, function () {
            $credentials = $this->credentials();
            $now = time();

            $header  = ['alg' => 'RS256', 'typ' => 'JWT'];
            $claims  = [
                'iss'   => $credentials['client_email'],
                'scope' => config('firebase.scope'),
                'aud'   => $credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token',
                'iat'   => $now,
                'exp'   => $now + 3600,
            ];

            $unsigned = $this->base64UrlEncode(json_encode($header))
                . '.' . $this->base64UrlEncode(json_encode($claims));

            $key = openssl_pkey_get_private($credentials['private_key'] ?? '');
            if ($key === false) {
                throw new \RuntimeException('Invalid Firebase service-account private key');
            }

            $signature = '';
            if (!openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
                throw new \RuntimeException('Failed to sign Firebase JWT');
            }
            if (is_resource($key)) {
                openssl_free_key($key);
            }

            $jwt = $unsigned . '.' . $this->base64UrlEncode($signature);

            $response = Http::asForm()
                ->timeout(15)
                ->post($credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token', [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion'  => $jwt,
                ]);

            $token = $response->json('access_token');
            if (!$token) {
                throw new \RuntimeException(
                    'Firebase token exchange failed: ' . $response->status() . ' ' . $response->body()
                );
            }

            return (string) $token;
        });
    }

    private function accessTokenCacheKey(): string
    {
        $email = $this->credentials()['client_email'] ?? 'none';

        return 'fcm_access_token_' . sha1((string) $email);
    }

    /** @return array<string,mixed>|null */
    private function credentials(): ?array
    {
        if ($this->credentialsLoaded) {
            return $this->credentials;
        }
        $this->credentialsLoaded = true;

        $path = (string) (config('firebase.credentials') ?: '');
        if ($path === '' || !is_readable($path)) {
            return $this->credentials = null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
            Log::warning('Firebase credentials file is invalid: ' . $path);

            return $this->credentials = null;
        }

        return $this->credentials = $decoded;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
