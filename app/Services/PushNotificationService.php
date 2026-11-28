<?php

namespace App\Services;

use App\Models\PushToken;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends notifications through Expo's push API.
 *
 * Delivery is best-effort: transport or provider failures are logged and never
 * bubble into the request or queued job that triggered the notification.
 */
class PushNotificationService
{
    private const MAX_MESSAGES_PER_REQUEST = 100;

    /** @param iterable<int, User> $users */
    public function sendToUsers(iterable $users, string $title, string $body, array $data = []): void
    {
        $tokens = [];

        foreach ($users as $user) {
            foreach ($user->pushTokens()->pluck('token') as $token) {
                $tokens[(string) $token] = true;
            }
        }

        $this->sendTokens(array_keys($tokens), $title, $body, $data);
    }

    /** @param array<string, mixed> $data */
    public function sendToUser(User $user, string $title, string $body, array $data = []): void
    {
        $this->sendToUsers([$user], $title, $body, $data);
    }

    /**
     * @param  array<int, string>  $tokens
     * @param  array<string, mixed>  $data
     */
    public function sendTokens(array $tokens, string $title, string $body, array $data = []): void
    {
        $tokens = array_values(array_unique(array_filter($tokens, fn ($token): bool => is_string($token) && $token !== '')));

        if ($tokens === []) {
            return;
        }

        $url = (string) config('services.expo.base_url');
        $accessToken = config('services.expo.access_token');
        $payloadData = $this->sanitizeData($data);

        foreach (array_chunk($tokens, self::MAX_MESSAGES_PER_REQUEST) as $chunk) {
            try {
                $request = Http::timeout(10)->acceptJson()->asJson();

                if (filled($accessToken)) {
                    $request = $request->withToken((string) $accessToken);
                }

                $response = $request->post($url, [
                    'messages' => array_map(fn (string $token): array => [
                        'to' => $token,
                        'title' => $title,
                        'body' => $body,
                        'data' => $payloadData,
                        'sound' => 'default',
                    ], $chunk),
                ]);

                if ($response->failed()) {
                    Log::warning('Expo push request failed.', [
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]);

                    continue;
                }

                // Expo returns per-message failures inside `data`, while some
                // provider/proxy errors use a top-level `errors` array.
                $errors = $response->json('errors');
                $errors = is_array($errors) ? $errors : [];
                $data = $response->json('data');

                if (is_array($data)) {
                    $nestedErrors = $data['errors'] ?? null;

                    if (is_array($nestedErrors)) {
                        $errors = array_merge($errors, $nestedErrors);
                    }

                    foreach ($data as $key => $ticket) {
                        if ($key !== 'errors' && is_array($ticket)) {
                            $errors[] = $ticket;
                        }
                    }
                }

                foreach ($errors as $error) {
                    if (! is_array($error)) {
                        continue;
                    }

                    $token = $error['details']['expoPushToken'] ?? null;

                    if (($error['details']['error'] ?? null) === 'DeviceNotRegistered' && is_string($token)) {
                        PushToken::query()->where('token', $token)->delete();
                    }

                    Log::warning('Expo push ticket error.', ['error' => $error]);
                }
            } catch (Throwable $exception) {
                Log::warning('Expo push transport failure.', ['message' => $exception->getMessage()]);
            }
        }
    }

    /** @param array<string, mixed> $data @return array<string, scalar> */
    private function sanitizeData(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if (is_scalar($value)) {
                $clean[(string) $key] = $value;
            }
        }

        return $clean;
    }
}
