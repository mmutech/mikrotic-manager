<?php

namespace App\Http\Controllers\Api;

use App\Models\PushToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class PushTokenController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'token' => ['required', 'string', 'max:512', 'regex:/^Expo(?:nent)?PushToken\[[^\]]+\]$/'],
            'platform' => ['nullable', Rule::in(['ios', 'android', 'web', 'unknown'])],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        // A device token is unique: if another account signs in on the same
        // device, the token moves to that account instead of staying stale.
        $token = PushToken::query()->updateOrCreate(
            ['token' => $validated['token']],
            [
                'user_id' => $user->getKey(),
                'platform' => $validated['platform'] ?? 'unknown',
                'device_name' => $validated['device_name'] ?? null,
            ],
        );

        return $this->json([
            'id' => $token->getKey(),
            'token' => $token->token,
            'platform' => $token->platform,
        ], 'Push token registered.', SymfonyResponse::HTTP_CREATED);
    }

    public function destroy(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'token' => ['required', 'string', 'max:512'],
        ]);

        $deleted = $user->pushTokens()->where('token', $validated['token'])->delete();

        return $this->json(['deleted' => $deleted], 'Push token removed.');
    }
}
