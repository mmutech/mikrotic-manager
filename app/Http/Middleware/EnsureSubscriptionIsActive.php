<?php

namespace App\Http\Middleware;

use App\Models\Router;
use App\Support\Subscriptions\SubscriptionRouterResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSubscriptionIsActive
{
    public function __construct(private readonly SubscriptionRouterResolver $routers) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        if (! $user->hasActiveSubscription()) {
            return $this->deny($request, 'Your subscription has expired. Renew it to continue using the platform.', 'subscription_inactive');
        }

        // A user with an active subscription for router A must not inherit
        // access to router B just because the global gate passed.
        $unsubscribedRouter = $this->routers->routers($request)->first(
            fn (Router $router): bool => ! $user->hasActiveSubscription($router),
        );

        if ($unsubscribedRouter !== null) {
            return $this->deny(
                $request,
                "Your subscription for {$unsubscribedRouter->name} is not active. Renew it to continue using this router.",
                'subscription_inactive_for_router',
                $unsubscribedRouter->public_id,
            );
        }

        return $next($request);
    }

    private function deny(Request $request, string $message, string $error, ?string $routerPublicId = null): Response
    {
        if ($request->is('api/*') || $request->expectsJson()) {
            $payload = [
                'message' => $message,
                'error' => $error,
            ];

            if ($routerPublicId !== null) {
                $payload['router'] = $routerPublicId;
            }

            return response()->json($payload, Response::HTTP_FORBIDDEN);
        }

        return redirect()
            ->route('subscriptions.index')
            ->with('error', $message);
    }
}
