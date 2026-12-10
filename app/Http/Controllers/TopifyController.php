<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Services\Payments\TopifyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

class TopifyController extends Controller
{
    public function callback(Request $request, TopifyService $topify)
    {
        $reference = $request->query('reference');
        if (! $reference) {
            return redirect()->route('dashboard')->with('status', 'Missing payment reference.');
        }
        $verified = false;

        try {
            $result = $topify->verify($reference);
            $status = strtolower((string) ($result['data']['status'] ?? ''));
            $verified = ($result['status'] ?? false)
                && in_array($status, ['success', 'successful'], true);
        } catch (\Throwable $e) {
            Log::error('topify.callback.error', ['ref' => $reference, 'err' => $e->getMessage()]);
        }

        $transaction = Transaction::where('reference', $reference)->first();

        if ($transaction && $transaction->subscription) {
            $subscription = $transaction->subscription;

            if (Auth::check() && Auth::id() !== $subscription->user_id) {
                return redirect()->route('subscriptions.index')
                    ->with('status', 'That payment does not belong to your account.');
            }

            return redirect()->route('subscriptions.index')->with(
                'status',
                $verified
                    ? 'Payment verified. Your subscription is active.'
                    : 'Payment could not be verified yet. If you were charged, contact support.',
            );
        }

        if ($transaction && $transaction->purchase) {
            $purchase = $transaction->purchase;

            if (($purchase->metadata['source'] ?? null) === 'portal') {
                return redirect()->to(URL::temporarySignedRoute('portal.purchases.show', now()->addHours(
                    max(1, (int) config('mmutech.portal.receipt_lifetime_hours', 24)),
                ), [
                    'purchase' => $purchase->public_id,
                ]));
            }

            // A signed-in user who cannot view this purchase must not learn
            // whether the reference is real. Send them through the same
            // neutral path as an unknown reference.
            if (Auth::check() && Auth::user()->cannot('view', $purchase)) {
                return redirect()->route('dashboard')->with('status', 'Payment processed.');
            }

            return redirect()
                ->route('purchases.show', $purchase)
                ->with('status', $verified ? 'Payment verified.' : 'Payment could not be verified yet.');
        }

        return redirect()->route('transactions.index')->with('status', 'Payment processed.');
    }

    public function webhook(Request $request, TopifyService $topify)
    {
        $payload = $request->getContent();
        $signature = $request->header('x-topify-signature');
        $secret = config('services.topify.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            Log::error('topify.webhook.misconfigured', ['message' => 'Webhook secret is not configured.']);

            abort(503, 'Topify webhook secret is not configured.');
        }

        $expected = hash_hmac('sha512', $payload, $secret);

        if (! is_string($signature) || ! hash_equals($expected, strtolower($signature))) {
            abort(401);
        }

        $event = $request->json()->all();
        if (in_array($event['event'] ?? null, ['charge.success', 'card_payment.success'], true)) {
            $reference = $event['data']['reference'] ?? null;
            if ($reference) {
                try {
                    $topify->verify($reference);
                } catch (\Throwable $e) {
                    Log::error('topify.webhook.error', ['ref' => $reference, 'err' => $e->getMessage()]);
                }
            }
        }

        return response()->json(['status' => 'ok']);
    }
}
