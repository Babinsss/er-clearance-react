<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class UpdateUserLastSeen
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()) {
            $user = $request->user();

            if ($user->is_active === false) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                if ($request->expectsJson()) {
                    return response()->json(['message' => 'This staff account has been deactivated by ICT / Admin.'], 403);
                }

                return redirect()->route('login')->withErrors([
                    'email' => 'This staff account has been deactivated by ICT / Admin.',
                ]);
            }

            // Throttle database writes: update at most once every 30 seconds per user
            if (!$user->last_seen_at || $user->last_seen_at->lt(now()->subSeconds(30)) || !$user->is_online) {
                $user->updateQuietly([
                    'last_seen_at' => now(),
                    'is_online' => true,
                    'last_ip_address' => $request->ip(),
                ]);
            }
        }

        return $next($request);
    }
}

