<?php

namespace App\Services\Payments;

use App\Enums\TransactionStatus;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SubscriptionPaymentService
{
    private string $baseUrl;

    private string $public;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.topify.base_url', 'https://apipay.topify.ng'), '/');
        $this->public = (string) config('services.topify.public', '');
    }

    /**
     * Initialize a Topify checkout for a pending subscription request.
     *
     * @return array{authorization_url: string, access_code: ?string, reference: string, transaction_id: int}
     */
    public function initialize(Subscription $subscription, ?User $user = null): array
    {
        $user ??= $subscription->user;

        if ($user === null) {
            throw new RuntimeException('The subscription request has no account to bill.');
        }

        if ($subscription->status !== 'pending') {
            throw new RuntimeException('Only pending subscription requests can be paid.');
        }

        if ((float) $subscription->amount <= 0) {
            throw new RuntimeException('This subscription request has no payable amount.');
        }

        if (strtoupper((string) $subscription->currency) !== 'NGN') {
            throw new RuntimeException('Topify supports NGN payments only.');
        }

        $existing = $subscription->transactions()
            ->where('status', TransactionStatus::Pending->value)
            ->latest()
            ->first();

        // Reuse a recent checkout so a double tap does not create duplicate
        // transactions, but generate a fresh one once the hosted checkout has
        // likely expired (Topify checkout links last about 30 minutes).
        if (
            $existing
            && ($existing->metadata['authorization_url'] ?? null)
            && $existing->created_at?->gt(now()->subMinutes(20))
        ) {
            return [
                'authorization_url' => (string) $existing->metadata['authorization_url'],
                'access_code' => $existing->metadata['access_code'] ?? null,
                'reference' => $existing->reference,
                'transaction_id' => $existing->getKey(),
            ];
        }

        $reference = 'SUB-'.strtoupper(Str::random(16));

        $metadata = [
            'kind' => 'subscription',
            'subscription_id' => $subscription->getKey(),
            'user_id' => $user->getKey(),
            'requested_plan' => $subscription->type->value,
            'router_public_id' => $subscription->router?->public_id,
        ];

        $transaction = Transaction::create([
            'reference' => $reference,
            'provider' => 'topify',
            'subscription_id' => $subscription->getKey(),
            'router_id' => $subscription->router_id,
            'amount' => $subscription->amount,
            'currency' => strtoupper((string) $subscription->currency),
            'status' => TransactionStatus::Pending,
            'channel' => 'card',
            'metadata' => $metadata,
        ]);

        try {
            $response = Http::withToken($this->public)
                ->acceptJson()
                ->post($this->baseUrl.'/api/checkout/initialize', [
                    'public_key' => $this->public,
                    'email' => $user->email,
                    'amount' => (int) round((float) $subscription->amount * 100),
                    'reference' => $reference,
                    'customer_name' => $subscription->router?->name ?? $user->name,
                    'callback_url' => route('topify.callback'),
                    'metadata' => $metadata,
                ]);
        } catch (Throwable $exception) {
            $transaction->update([
                'status' => TransactionStatus::Failed,
                'failure_reason' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $data = $response->json();

        if (! $response->successful() || ! is_array($data) || ! ($data['status'] ?? false)) {
            $message = is_array($data) ? ($data['message'] ?? 'Topify initialization failed.') : 'Topify initialization failed.';

            $transaction->update([
                'status' => TransactionStatus::Failed,
                'failure_reason' => (string) $message,
            ]);

            throw new RuntimeException((string) $message);
        }

        $authorizationUrl = (string) ($data['data']['checkout_url'] ?? '');

        if ($authorizationUrl === '') {
            $transaction->update([
                'status' => TransactionStatus::Failed,
                'failure_reason' => 'Topify did not return a checkout URL.',
            ]);

            throw new RuntimeException('Topify did not return a checkout URL.');
        }

        $transaction->update([
            'metadata' => array_merge($metadata, [
                'authorization_url' => $authorizationUrl,
                'access_code' => $data['data']['access_code'] ?? null,
                'gateway_status' => 'initialized',
            ]),
        ]);

        return [
            'authorization_url' => $authorizationUrl,
            'access_code' => $data['data']['access_code'] ?? null,
            'reference' => $reference,
            'transaction_id' => $transaction->getKey(),
        ];
    }
}
