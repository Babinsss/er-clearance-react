<?php

namespace App\Http\Middleware;

use App\Models\SystemAnnouncement;
use App\Services\IctDemoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user(),
            ],
            'ictDemo' => fn () => [
                'eligible' => IctDemoService::isEligible($request->user()),
                'active' => IctDemoService::isEnabled($request),
                'version' => (int) $request->session()->get(IctDemoService::SESSION_VERSION_KEY, 0),
                'maintenance' => IctDemoService::isEnabled($request)
                    ? IctDemoService::getMaintenanceState($request)
                    : [
                        'active' => false,
                        'scope' => 'all',
                        'departments' => [],
                        'title' => 'Scheduled System Maintenance',
                        'message' => '',
                        'eta' => '',
                        'enabled_by' => null,
                        'enabled_at' => null,
                    ],
            ],
            'systemAnnouncement' => function () use ($request) {
                if (!$request->user()) {
                    return null;
                }
                try {
                    if (!Schema::hasTable('system_announcements')) {
                        return null;
                    }
                    $banner = SystemAnnouncement::where('is_active', true)
                        ->orderByDesc('id')
                        ->first();
                    if (!$banner) {
                        return null;
                    }
                    if ($banner->expires_at && $banner->expires_at->isPast()) {
                        return null;
                    }
                    return [
                        'id' => $banner->id,
                        'title' => $banner->title,
                        'message' => $banner->message,
                        'tone' => $banner->tone,
                        'updated_at' => $banner->updated_at?->toIso8601String(),
                    ];
                } catch (\Throwable) {
                    return null;
                }
            },
        ];
    }
}
