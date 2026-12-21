<?php

namespace App\Http\Middleware;

use App\Services\IctDemoService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class ActivateIctDemoMode
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! IctDemoService::isEnabled($request)) {
            IctDemoService::setActive(false);

            return $next($request);
        }

        $user = $request->user();
        IctDemoService::ensureInitialized($user);

        $previousDefault = DB::getDefaultConnection();
        $previousConfigDefault = config('database.default');

        DB::setDefaultConnection(IctDemoService::CONNECTION_NAME);
        config(['database.default' => IctDemoService::CONNECTION_NAME]);
        IctDemoService::setActive(true);

        try {
            if (IctDemoService::isMaintenanceActive($request) && $this->isBlockedDuringDemoMaintenance($request)) {
                $maintenance = IctDemoService::getMaintenanceState($request);

                if ($request->isMethod('GET') && ! $request->expectsJson()) {
                    return Inertia::render('Demo/Maintenance', [
                        'maintenance' => $maintenance,
                        'attemptedPath' => '/' . ltrim($request->path(), '/'),
                    ])->toResponse($request);
                }

                if ($request->header('X-Inertia') && ! $request->expectsJson()) {
                    return back()->withErrors([
                        'maintenance' => "{$maintenance['title']}: {$maintenance['message']}",
                    ]);
                }

                return response()->json([
                    'message' => "{$maintenance['title']}: {$maintenance['message']}",
                    'maintenance' => $maintenance,
                ], 503);
            }

            return $next($request);
        } finally {
            IctDemoService::setActive(false);
            DB::setDefaultConnection($previousDefault);
            config(['database.default' => $previousConfigDefault]);
        }
    }

    private function isBlockedDuringDemoMaintenance(Request $request): bool
    {
        $path = ltrim($request->path(), '/');

        // Keep ICT Admin portal & demo management tools accessible so ICT can toggle maintenance off
        if ($path === 'admin') {
            return false;
        }

        if (str_starts_with($path, 'admin/')) {
            return $path === 'admin/demo/route-patient';
        }

        return true;
    }
}
