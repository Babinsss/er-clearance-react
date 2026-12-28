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
            $maintenance = IctDemoService::getMaintenanceState($request);
            if ($maintenance['active'] && $this->isBlockedDuringDemoMaintenance($request, $maintenance)) {
                if ($request->isMethod('GET') && ! $request->expectsJson()) {
                    return Inertia::render('Demo/Maintenance', [
                        'maintenance' => $maintenance,
                        'attemptedPath' => '/' . ltrim($request->path(), '/'),
                        'currentDemoWard' => IctDemoService::resolveDemoWard($request),
                        'demoWardOptions' => IctDemoService::demoWardOptions(),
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

    /**
     * @param  array{active: bool, scope: string, departments: array<int, string>}  $maintenance
     */
    private function isBlockedDuringDemoMaintenance(Request $request, array $maintenance): bool
    {
        $path = ltrim($request->path(), '/');

        // Keep ICT Admin portal & demo management tools accessible so ICT can toggle maintenance off
        if ($path === 'admin') {
            return false;
        }

        if (str_starts_with($path, 'admin/') && $path !== 'admin/demo/route-patient') {
            return false;
        }

        if ($maintenance['scope'] === 'all') {
            return true;
        }

        $demoWard = IctDemoService::resolveDemoWard($request);

        if ($path === 'admin/demo/route-patient') {
            return IctDemoService::isDepartmentInMaintenance($maintenance, $demoWard);
        }

        if ($path === 'transactions') {
            $targetWard = IctDemoService::resolveDemoRoutingTargetWard($demoWard);

            return IctDemoService::isDepartmentInMaintenance($maintenance, $demoWard)
                || IctDemoService::isDepartmentInMaintenance($maintenance, $targetWard);
        }

        if ($path === 'clearance' || $path === 'clearance/pending-remarks') {
            return IctDemoService::isDepartmentInMaintenance($maintenance, (string) $request->input('department', ''));
        }

        if ($path === 'clearance/reroute') {
            return IctDemoService::isDepartmentInMaintenance($maintenance, $demoWard);
        }

        if ($path === 'supervisor' || str_starts_with($path, 'supervisor/')) {
            return IctDemoService::isDepartmentInMaintenance($maintenance, 'Supervisor');
        }

        if ($path === 'qmo' || str_starts_with($path, 'qmo/')) {
            return IctDemoService::isDepartmentInMaintenance($maintenance, 'Quality Management Office');
        }

        if (
            $path === 'discharge-slips'
            || str_starts_with($path, 'discharge-slips/')
            || str_starts_with($path, 'billing/reports')
            || $path === 'billing/may-go-home'
        ) {
            return IctDemoService::isDepartmentInMaintenance($maintenance, 'Billing & Claims');
        }

        return false;
    }
}
