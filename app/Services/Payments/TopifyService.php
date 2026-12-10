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
use RuntimeException;
use Throwable;

class TopifyService
{
    private string $baseUrl;

    private string $secret;

    private string $public;

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly PurchaseFulfillmentService $fulfillment,
    ) {
        $this->baseUrl = rtrim((string) config('services.topify.base_url', 'https://apipay.topify.ng'), '/');
        $this->secret = (string) config('services.topify.secret', '');
        $this->public = (string) config('services.topify.public', '');
    }

    public function initialize(Purchase $purchase, ?string $callbackUrl = null): array
    {
        $purchase->loadMissing(['customer', 'plan']);
        $reference = 'TPY-'.strtoupper(Str::random(16));

        $transaction = Transaction::create([
            'reference' => $reference,
            'provider' => 'topify',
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
            $this->assertSupportedCurrency($purchase->currency);

            $response = Http::withToken($this->public)
                ->acceptJson()
                ->post($this->baseUrl.'/api/checkout/initialize', [
                    'public_key' => $this->public,
                    'email' => $purchase->customer->email ?? 'customer@example.com',
                    'amount' => (int) round((float) $purchase->total_amount * 100),
                    'reference' => $reference,
                    'customer_name' => $purchase->customer->name ?? null,
                    'callback_url' => $callbackUrl ?: route('topify.callback'),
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
        $message = (string) ($data['message'] ?? 'Topify initialization failed.');

        if ($response->successful() && ($data['status'] ?? false)) {
            $checkoutUrl = (string) ($data['data']['checkout_url'] ?? '');

            if ($checkoutUrl === '') {
                $transaction->update([
                    'status' => TransactionStatus::Failed,
                    'failure_reason' => 'Topify did not return a checkout URL.',
                    'gateway_response' => $data,
                ]);
                $this->revertPurchase($purchase, PurchaseStatus::Failed, 'Topify did not return a checkout URL.');

                throw new RuntimeException('Topify did not return a checkout URL.');
            }

            $transaction->update([
                'gateway_response' => $data,
            ]);

            return [
                'authorization_url' => $checkoutUrl,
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

        throw new RuntimeException($message);
    }

    public function verify(string $reference): array
    {
        $response = Http::withToken($this->secret)
            ->acceptJson()
            ->get($this->baseUrl.'/api/v1/transactions/verify/'.rawurlencode($reference));

        $data = $response->json();

        $transaction = Transaction::where('reference', $reference)->first();

        if (! $transaction) {
            return ['status' => false, 'data' => is_array($data) ? $data : []];
        }

        if ($response->successful() && is_array($data) && ($data['status'] ?? false)) {
            $payload = is_array($data['data'] ?? null) ? $data['data'] : [];
            $status = strtolower((string) ($payload['status'] ?? 'failed'));
            $metadata = $transaction->metadata ?? [];
            $metadata['gateway_status'] = $status;

            if (in_array($status, ['success', 'successful'], true)) {
                $gatewayAmount = $payload['amount'] ?? null;
                // Topify verifies NGN transactions only and does not always echo
                // the currency, so an absent value is treated as NGN rather
                // than as a mismatch.
                $gatewayCurrency = $payload['currency'] ?? 'NGN';

                $amountMatches = is_numeric($gatewayAmount)
                    && (int) $gatewayAmount === (int) round(((float) $transaction->amount) * 100);
                $currencyMatches = is_string($gatewayCurrency)
                    && strtoupper($gatewayCurrency) === strtoupper((string) $transaction->currency);

                // Never activate or fulfil a payment whose gateway amount or
                // currency does not match what we asked Topify to charge.
                // Leave the transaction pending so a correct verification can
                // still succeed and the mismatch stays visible for review.
                if (! $amountMatches || ! $currencyMatches) {
                    $metadata['verification_error'] = $amountMatches ? 'currency_mismatch' : 'amount_mismatch';

                    $transaction->update(['metadata' => $metadata]);

                    Log::warning('topify.verify.payment_mismatch', [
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
                    'provider_reference' => $payload['reference'] ?? $reference,
                    'paid_at' => now(),
                    'verified_at' => now(),
                    'channel' => $payload['type'] ?? $transaction->channel,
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
            } elseif (in_array($status, ['expired', 'abandoned'], true)) {
                $update = [
                    'status' => TransactionStatus::Abandoned,
                    'metadata' => $metadata,
                ];

                if ($transaction->subscription_id === null) {
                    $update['gateway_response'] = $data;
                }

                $transaction->update($update);
                $this->revertPurchase($transaction->purchase, PurchaseStatus::Cancelled, 'Payment expired before completion.');
            } elseif (in_array($status, ['failed', 'cancelled', 'canceled'], true)) {
                $update = [
                    'status' => TransactionStatus::Failed,
                    'metadata' => $metadata,
                    'failure_reason' => $payload['failure_reason'] ?? $data['message'] ?? 'Payment failed.',
                ];

                if ($transaction->subscription_id === null) {
                    $update['gateway_response'] = $data;
                }

                $transaction->update($update);
                $this->revertPurchase($transaction->purchase, PurchaseStatus::Failed, $update['failure_reason'] ?? 'Payment failed.');
            } else {
                // pending / processing: keep the transaction pending.
                $transaction->update(['metadata' => $metadata]);
            }
        }

        return is_array($data) ? $data : [];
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

    private function assertSupportedCurrency(?string $currency): void
    {
        if (strtoupper((string) $currency) !== 'NGN') {
            throw new RuntimeException('Topify supports NGN payments only.');
        }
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
