<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictCustomerPortal
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->role === 'customer' && ! $this->isAllowedRoute($request)) {
            abort(403, 'Customer hanya dapat mengakses dashboard, pembayaran, dan laporan kerusakan.');
        }

        return $next($request);
    }

    private function isAllowedRoute(Request $request): bool
    {
        $routeName = $request->route()?->getName();

        return $routeName === 'dashboard'
            || $routeName === 'home'
            || $routeName === 'logout'
            || $routeName === 'profile.show'
            || $routeName === 'user-password.update'
            || $routeName === 'user-profile-information.update'
            || $routeName === 'documents.ktp'
            || $routeName === 'documents.customer_photo'
            || str_starts_with((string) $routeName, 'documents.')
            || str_starts_with((string) $routeName, 'client.');
    }
}
