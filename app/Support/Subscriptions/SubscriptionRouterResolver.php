<?php

namespace App\Support\Subscriptions;

use App\Models\Plan;
use App\Models\Purchase;
use App\Models\Router;
use App\Models\Transaction;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Finds the routers implicated by a request so subscription middleware can
 * verify the subscription that actually covers the target router.
 */
class SubscriptionRouterResolver
{
    /**
     * @return Collection<int, Router>
     */
    public function routers(Request $request): Collection
    {
        $routers = collect();

        foreach (['router', 'voucher', 'plan', 'purchase', 'transaction'] as $parameter) {
            $value = $request->route($parameter);

            if ($value instanceof Router) {
                $routers->push($value);

                continue;
            }

            if ($value instanceof Model && method_exists($value, 'router')) {
                $router = $value->router;

                if ($router instanceof Router) {
                    $routers->push($router);
                }

                continue;
            }

            if (is_string($value) || is_int($value)) {
                $model = $this->resolveModel($parameter, (string) $value);

                if ($model instanceof Model && method_exists($model, 'router')) {
                    $router = $model->router;

                    if ($router instanceof Router) {
                        $routers->push($router);
                    }
                }
            }
        }

        $queryRouter = $request->query('router');

        if (is_string($queryRouter) && $queryRouter !== '') {
            $router = $this->resolveRouter($queryRouter);

            if ($router !== null) {
                $routers->push($router);
            }
        }

        $bodyRouter = $request->input('router_id');

        if (is_string($bodyRouter) && $bodyRouter !== '') {
            $router = $this->resolveRouter($bodyRouter);

            if ($router !== null) {
                $routers->push($router);
            }
        }

        $planId = $request->input('plan_id');

        if ((is_string($planId) || is_int($planId)) && (string) $planId !== '') {
            $plan = $this->resolveModel('plan', (string) $planId);

            if ($plan instanceof Plan) {
                $router = $plan->router;

                if ($router instanceof Router) {
                    $routers->push($router);
                }
            }
        }

        $voucherIds = $request->input('voucher_ids');

        if (is_array($voucherIds) && $voucherIds !== []) {
            foreach ($this->resolveVouchers($voucherIds) as $voucher) {
                $router = $voucher->router;

                if ($router instanceof Router) {
                    $routers->push($router);
                }
            }
        }

        return $routers
            ->filter(fn ($router): bool => $router instanceof Router && $router->getKey() !== null)
            ->unique(fn (Router $router): int|string => $router->getKey())
            ->values();
    }

    private function resolveRouter(string $identifier): ?Router
    {
        $router = $this->resolveModel('router', $identifier);

        return $router instanceof Router ? $router : null;
    }

    private function resolveModel(string $parameter, string $identifier): ?Model
    {
        $modelClass = match ($parameter) {
            'router' => Router::class,
            'voucher' => Voucher::class,
            'plan' => Plan::class,
            'purchase' => Purchase::class,
            'transaction' => Transaction::class,
            default => null,
        };

        if ($modelClass === null) {
            return null;
        }

        /** @var Model $model */
        $model = new $modelClass;

        $query = $model->newQuery();

        if (ctype_digit($identifier)) {
            return $query->whereKey((int) $identifier)->first();
        }

        $routeKeyName = $model->getRouteKeyName();

        if ($routeKeyName !== $model->getKeyName()) {
            return $query->where($routeKeyName, $identifier)->first();
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $identifiers
     * @return Collection<int, Voucher>
     */
    private function resolveVouchers(array $identifiers): Collection
    {
        $numericIds = [];
        $publicIds = [];

        foreach ($identifiers as $identifier) {
            if (! is_string($identifier) && ! is_int($identifier)) {
                continue;
            }

            $identifier = (string) $identifier;

            if ($identifier === '') {
                continue;
            }

            if (ctype_digit($identifier)) {
                $numericIds[] = (int) $identifier;
            } else {
                $publicIds[] = $identifier;
            }
        }

        $query = Voucher::query();

        if ($numericIds !== [] && $publicIds !== []) {
            $query->where(function ($query) use ($numericIds, $publicIds): void {
                $query->whereIn('id', $numericIds)->orWhereIn('public_id', $publicIds);
            });
        } elseif ($numericIds !== []) {
            $query->whereIn('id', $numericIds);
        } elseif ($publicIds !== []) {
            $query->whereIn('public_id', $publicIds);
        } else {
            return collect();
        }

        return $query->get();
    }
}
