<?php

namespace App\Http\Middleware;

use App\Services\IctDemoService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            return $next($request);
        } finally {
            IctDemoService::setActive(false);
            DB::setDefaultConnection($previousDefault);
            config(['database.default' => $previousConfigDefault]);
        }
    }
}
