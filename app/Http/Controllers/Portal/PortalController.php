<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Models\Router;
use App\Models\Transaction;
use App\Services\Payments\PaystackService;
use App\Services\Portal\PortalPurchaseService;
use App\Support\PortalHotspotContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

class PortalController extends Controller
{
    public function show(Request $request, Router $router, PortalPurchaseService $portal): View
    {
        abort_unless($router->isPortalAvailable(), 404);
        $data = $portal->plansForRouter($router);
        $hotspot = PortalHotspotContext::fromRequest($request, $router);

        return view('portal.show', [
            'router' => $data['router'],
            'plans' => $data['plans'],
            'hotspot' => $hotspot,
        ]);
    }

    public function checkout(Request $request, Router $router, PortalPurchaseService $portal): RedirectResponse
    {
        abort_unless($router->isPortalAvailable(), 404);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:40'],
            'plan_public_id' => ['required', 'string', 'max:64'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:10'],
            'hotspot_login_url' => ['nullable', 'string', 'max:2048'],
            'hotspot_orig_url' => ['nullable', 'string', 'max:2048'],
        ]);

        $result = $portal->checkout($router, $validated);

        return redirect()->away($result['authorization_url']);
    }

    public function purchase(Request $request, Purchase $purchase, PortalPurchaseService $portal): View
    {
        abort_unless($request->hasValidSignatureWhileIgnoring(['reference', 'trxref']), 403);
        $purchase->loadMissing(['plan', 'router', 'transaction', 'vouchers']);

        return view('portal.purchase', [
            'purchase' => $purchase,
            'status' => $portal->status($purchase),
            'statusUrl' => URL::temporarySignedRoute('portal.purchases.status', now()->addHours(
                max(1, (int) config('mmutech.portal.receipt_lifetime_hours', 24)),
            ), ['purchase' => $purchase->public_id]),
        ]);
    }

    public function status(Request $request, Purchase $purchase, PortalPurchaseService $portal): JsonResponse
    {
        abort_unless($request->hasValidSignatureWhileIgnoring(['reference', 'trxref']), 403);

        return response()->json($portal->status($purchase));
    }

    public function callback(Request $request, Purchase $purchase, PaystackService $paystack): RedirectResponse
    {
        // Paystack appends reference/trxref to the callback URL, so those
        // gateway-owned query parameters are excluded from the signature check.
        abort_unless($request->hasValidSignatureWhileIgnoring(['reference', 'trxref']), 403);

        $reference = $request->query('reference');

        if (is_string($reference) && $reference !== '') {
            $transaction = Transaction::query()
                ->where('reference', $reference)
                ->where('purchase_id', $purchase->getKey())
                ->first();

            if ($transaction !== null) {
                try {
                    $paystack->verify($reference);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        return redirect()->to(URL::temporarySignedRoute('portal.purchases.show', now()->addHours(
            max(1, (int) config('mmutech.portal.receipt_lifetime_hours', 24)),
        ), ['purchase' => $purchase->public_id]));
    }
}
