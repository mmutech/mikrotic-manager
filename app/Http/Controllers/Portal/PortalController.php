<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Models\Router;
use App\Services\Portal\PortalPurchaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

class PortalController extends Controller
{
    public function show(Router $router, PortalPurchaseService $portal): View
    {
        abort_unless($router->is_active, 404);
        $data = $portal->plansForRouter($router);

        return view('portal.show', [
            'router' => $data['router'],
            'plans' => $data['plans'],
        ]);
    }

    public function checkout(Request $request, Router $router, PortalPurchaseService $portal): RedirectResponse
    {
        abort_unless($router->is_active, 404);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:40'],
            'plan_public_id' => ['required', 'string', 'max:64'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $result = $portal->checkout($router, $validated);

        return redirect()->away($result['authorization_url']);
    }

    public function purchase(Request $request, Purchase $purchase, PortalPurchaseService $portal): View
    {
        abort_unless($request->hasValidSignature(), 403);
        $purchase->loadMissing(['plan', 'router', 'transaction', 'vouchers']);

        return view('portal.purchase', [
            'purchase' => $purchase,
            'status' => $portal->status($purchase),
            'statusUrl' => URL::temporarySignedRoute('portal.purchases.status', now()->addHours(2), ['purchase' => $purchase->public_id]),
        ]);
    }

    public function status(Request $request, Purchase $purchase, PortalPurchaseService $portal): JsonResponse
    {
        abort_unless($request->hasValidSignature(), 403);

        return response()->json($portal->status($purchase));
    }

    public function callback(Request $request, Purchase $purchase): RedirectResponse
    {
        abort_unless($request->hasValidSignature(), 403);

        $reference = $request->query('reference');
        if ($reference) {
            try {
                app(\App\Services\Payments\PaystackService::class)->verify((string) $reference);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return redirect()->to(URL::temporarySignedRoute('portal.purchases.show', now()->addHours(2), ['purchase' => $purchase->public_id]));
    }
}
