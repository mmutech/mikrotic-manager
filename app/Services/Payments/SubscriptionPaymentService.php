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

    private string $secret;

    public function __construct()
    {
        $this->baseUrl = (string) config('services.paystack.base_url');
        $this->secret = (string) config('services.paystack.secret', '');
    }

    /**
     * Initialize a Paystack checkout for a pending subscription request.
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

        $existing = $subscription->transactions()
            ->where('status', TransactionStatus::Pending->value)
            ->latest()
            ->first();

        if ($existing && ($existing->metadata['authorization_url'] ?? null)) {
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
            'provider' => 'paystack',
            'subscription_id' => $subscription->getKey(),
            'router_id' => $subscription->router_id,
            'amount' => $subscription->amount,
            'currency' => strtoupper((string) $subscription->currency),
            'status' => TransactionStatus::Pending,
            'channel' => 'card',
            'metadata' => $metadata,
        ]);

        try {
            $response = Http::withToken($this->secret)
                ->acceptJson()
                ->post($this->baseUrl.'/transaction/initialize', [
                    'email' => $user->email,
                    'amount' => (int) round((float) $subscription->amount * 100),
                    'currency' => strtoupper((string) $subscription->currency),
                    'reference' => $reference,
                    'callback_url' => route('paystack.callback'),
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
            $message = is_array($data) ? ($data['message'] ?? 'Paystack initialization failed.') : 'Paystack initialization failed.';

            $transaction->update([
                'status' => TransactionStatus::Failed,
                'failure_reason' => (string) $message,
            ]);

            throw new RuntimeException((string) $message);
        }

        $authorizationUrl = (string) ($data['data']['authorization_url'] ?? '');

        if ($authorizationUrl === '') {
            $transaction->update([
                'status' => TransactionStatus::Failed,
                'failure_reason' => 'Paystack did not return an authorization URL.',
            ]);

            throw new RuntimeException('Paystack did not return an authorization URL.');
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
