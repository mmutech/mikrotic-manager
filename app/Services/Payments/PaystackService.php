<?php

namespace App\Services\Payments;

use App\Enums\PurchaseStatus;
use App\Enums\TransactionStatus;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Purchase;
use App\Models\Router;
use App\Models\Transaction;
use App\Services\SubscriptionService;
use App\Services\Vouchers\PurchaseFulfillmentService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class PaystackService
{
    private string $baseUrl;

    private string $secret;

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly PurchaseFulfillmentService $fulfillment,
    ) {
        $this->baseUrl = config('services.paystack.base_url');
        $this->secret = config('services.paystack.secret') ?? '';
    }

    public function initialize(Purchase $purchase, ?string $callbackUrl = null): array
    {
        $purchase->loadMissing(['customer', 'plan']);
        $reference = 'PSK-'.strtoupper(Str::random(16));

        $transaction = Transaction::create([
            'reference' => $reference,
            'provider' => 'paystack',
            'customer_id' => $purchase->customer_id,
            'purchase_id' => $purchase->id,
            'plan_id' => $purchase->plan_id,
            'router_id' => $purchase->router_id,
            'amount' => $purchase->total_amount,
            'currency' => $purchase->currency,
            'status' => TransactionStatus::Pending,
            'channel' => 'card',
            'metadata' => array_merge($purchase->metadata ?? [], [
                'purchase_public_id' => $purchase->public_id,
            ]),
        ]);

        try {
            $response = Http::withToken($this->secret)
                ->acceptJson()
                ->post($this->baseUrl.'/transaction/initialize', [
                    'email' => $purchase->customer->email ?? 'customer@example.com',
                    'amount' => (int) round($purchase->total_amount * 100),
                    'currency' => $purchase->currency,
                    'reference' => $reference,
                    'callback_url' => $callbackUrl ?: route('paystack.callback'),
                    'metadata' => [
                        'purchase_id' => $purchase->public_id,
                        'plan_id' => $purchase->plan->code,
                    ],
                ]);
        } catch (Throwable $exception) {
            $transaction->update([
                'status' => TransactionStatus::Failed,
                'failure_reason' => $exception->getMessage(),
            ]);
            $this->revertPurchase($purchase, PurchaseStatus::Failed, $exception->getMessage());

            throw $exception;
        }

        $data = $response->json();
        $data = is_array($data) ? $data : [];
        $message = (string) ($data['message'] ?? 'Paystack initialization failed.');

        if ($response->successful() && ($data['status'] ?? false)) {
            $authorizationUrl = (string) ($data['data']['authorization_url'] ?? '');

            if ($authorizationUrl === '') {
                $transaction->update([
                    'status' => TransactionStatus::Failed,
                    'failure_reason' => 'Paystack did not return an authorization URL.',
                    'gateway_response' => $data,
                ]);
                $this->revertPurchase($purchase, PurchaseStatus::Failed, 'Paystack did not return an authorization URL.');

                throw new \RuntimeException('Paystack did not return an authorization URL.');
            }

            $transaction->update([
                'gateway_response' => $data,
            ]);

            return [
                'authorization_url' => $authorizationUrl,
                'access_code' => $data['data']['access_code'] ?? null,
                'reference' => $reference,
                'transaction_id' => $transaction->id,
            ];
        }

        $transaction->update([
            'status' => TransactionStatus::Failed,
            'failure_reason' => $message,
            'gateway_response' => $data,
        ]);
        $this->revertPurchase($purchase, PurchaseStatus::Failed, $message);

        throw new \RuntimeException($message);
    }

    public function verify(string $reference): array
    {
        $response = Http::withToken($this->secret)
            ->acceptJson()
            ->get($this->baseUrl.'/transaction/verify/'.$reference);

        $data = $response->json();

        $transaction = Transaction::where('reference', $reference)->first();

        if (! $transaction) {
            return ['status' => false, 'data' => $data];
        }

        if ($response->successful() && is_array($data) && ($data['status'] ?? false)) {
            $status = $data['data']['status'] ?? 'failed';
            $metadata = $transaction->metadata ?? [];
            $metadata['gateway_status'] = $status;

            if ($status === 'success') {
                $gatewayAmount = $data['data']['amount'] ?? null;
                $gatewayCurrency = $data['data']['currency'] ?? null;

                $amountMatches = is_numeric($gatewayAmount)
                    && (int) $gatewayAmount === (int) round(((float) $transaction->amount) * 100);
                $currencyMatches = is_string($gatewayCurrency)
                    && strtoupper($gatewayCurrency) === strtoupper((string) $transaction->currency);

                // Never activate or fulfil a payment whose gateway amount or
                // currency does not match what we asked Paystack to charge.
                // Leave the transaction pending so a correct verification can
                // still succeed and the mismatch stays visible for review.
                if (! $amountMatches || ! $currencyMatches) {
                    $metadata['verification_error'] = $amountMatches ? 'currency_mismatch' : 'amount_mismatch';

                    $transaction->update(['metadata' => $metadata]);

                    Log::warning('paystack.verify.payment_mismatch', [
                        'reference' => $reference,
                        'expected_amount' => (int) round(((float) $transaction->amount) * 100),
                        'gateway_amount' => $gatewayAmount,
                        'expected_currency' => $transaction->currency,
                        'gateway_currency' => $gatewayCurrency,
                    ]);

                    return $data;
                }

                $update = [
                    'status' => TransactionStatus::Paid,
                    'provider_reference' => $data['data']['reference'] ?? $reference,
                    'paid_at' => now(),
                    'verified_at' => now(),
                    'channel' => $data['data']['channel'] ?? $transaction->channel,
                    'metadata' => $metadata,
                ];

                // Subscription transactions keep a compact metadata record;
                // the legacy gateway_response column is for purchase checkouts.
                if ($transaction->subscription_id === null) {
                    $update['gateway_response'] = $data;
                }

                $transaction->update($update);

                $purchase = $transaction->purchase;
                $purchaseWasPending = $purchase && $purchase->status === PurchaseStatus::PendingPayment;

                if ($purchaseWasPending) {
                    $purchase->update(['status' => PurchaseStatus::Paid]);
                }

                if ($purchase && ($purchaseWasPending || in_array($purchase->status, [
                    PurchaseStatus::Paid,
                    PurchaseStatus::Provisioning,
                    PurchaseStatus::Fulfilled,
                    PurchaseStatus::Failed,
                ], true))) {
                    $this->fulfillment->fulfill($purchase->fresh());
                }

                $subscription = $transaction->subscription;
                if ($subscription && $subscription->status === 'pending') {
                    $this->subscriptions->activatePaid($subscription, $transaction);
                }
            } elseif ($status === 'abandoned') {
                $update = [
                    'status' => TransactionStatus::Abandoned,
                    'metadata' => $metadata,
                ];

                if ($transaction->subscription_id === null) {
                    $update['gateway_response'] = $data;
                }

                $transaction->update($update);
                $this->revertPurchase($transaction->purchase, PurchaseStatus::Cancelled, 'Payment was abandoned before completion.');
            } else {
                $update = [
                    'status' => TransactionStatus::Failed,
                    'metadata' => $metadata,
                    'failure_reason' => $data['data']['gateway_response'] ?? null,
                ];

                if ($transaction->subscription_id === null) {
                    $update['gateway_response'] = $data;
                }

                $transaction->update($update);
                $this->revertPurchase($transaction->purchase, PurchaseStatus::Failed, $update['failure_reason'] ?? 'Payment failed.');
            }
        }

        return $data;
    }

    public function createPurchase(Customer $customer, Plan $plan, Router $router, int $quantity = 1, array $metadata = []): Purchase
    {
        if ($quantity < 1) {
            throw new InvalidArgumentException('Purchase quantity must be at least one.');
        }

        $unit = $plan->price;
        $total = $unit * $quantity;

        return Purchase::create([
            'customer_id' => $customer->id,
            'plan_id' => $plan->id,
            'router_id' => $router->id,
            'quantity' => $quantity,
            'unit_price' => $unit,
            'total_amount' => $total,
            'currency' => $plan->currency,
            'status' => PurchaseStatus::PendingPayment,
            'metadata' => $metadata,
        ]);
    }

    private function revertPurchase(?Purchase $purchase, PurchaseStatus $status, ?string $reason): void
    {
        if (! $purchase || $purchase->status !== PurchaseStatus::PendingPayment) {
            return;
        }

        $purchase->update([
            'status' => $status,
            'metadata' => array_merge($purchase->metadata ?? [], [
                'payment_failure_reason' => $reason,
                'payment_failed_at' => now()->toIso8601String(),
            ]),
        ]);
    }
}
