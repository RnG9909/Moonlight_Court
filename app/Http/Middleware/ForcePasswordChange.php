<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks users out of the admin panel until they've changed the password
 * we emailed them. They can still:
 *   - reach the change-password page itself
 *   - log out
 *   - hit the panel's auth routes (login, logout, etc.)
 *   - hit Livewire's update endpoint (so the change-password page works)
 *
 * Everything else 302s to /admin/force-change-password.
 */
class ForcePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->mustChangePassword()) {
            return $next($request);
        }

        // Allow the change-password page, auth routes, and Livewire updates
        // through so the user can actually change their password and log out.
        $allowedRoutes = [
            'filament.admin.pages.force-change-password',
            'filament.admin.auth.logout',
            'filament.admin.auth.login',
        ];

        if (in_array($request->route()?->getName(), $allowedRoutes, true)) {
            return $next($request);
        }

        // Livewire endpoint used by Filament for live updates / form submits.
        if ($request->is('livewire/*')) {
            return $next($request);
        }

        return redirect()->route('filament.admin.pages.force-change-password');
    }
}
