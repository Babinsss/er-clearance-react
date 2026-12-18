<?php

namespace App\Services;

use App\Models\IctAuditLog;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class IctOperationsService
{
    private const TZ = 'Asia/Manila';
    private const BUILTIN_SPECIAL_WARDS = ['ER', 'OPD', 'ICU', 'NICU'];

    public static function recordAudit(
        ?User $actor,
        string $action,
        string $summary,
        ?string $targetType = null,
        ?string $targetId = null,
        array $metadata = [],
        ?string $ipAddress = null
    ): void {
        try {
            if (!Schema::hasTable('ict_audit_logs')) {
                return;
            }

            IctAuditLog::create([
                'user_id' => $actor?->id,
                'actor_name' => $actor?->name ?? 'System',
                'action' => $action,
                'target_type' => $targetType,
                'target_id' => $targetId,
                'summary' => mb_substr($summary, 0, 255),
                'metadata' => !empty($metadata) ? $metadata : null,
                'ip_address' => $ipAddress,
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // Never allow audit logging failure to disrupt administrative or clinical operations.
        }
    }

    /**
     * Compare active iHOMIS wards against mapped Ward department codes.
     *
     * @param  Collection|array<int, mixed>  $departments
     * @param  array<int, array{wardcode: string, wardname: string, wardstat: string}>  $ihomisWards
     * @return array<int, array{wardcode: string, wardname: string}>
     */
    public function findUnmappedActiveIhomisWards(Collection|array $departments, array $ihomisWards): array
    {
        $mappedCodes = [];
        foreach ($departments as $dept) {
            $category = is_array($dept) ? ($dept['category'] ?? '') : ($dept->category ?? '');
            if ($category !== 'Ward') {
                continue;
            }
            $codes = is_array($dept) ? ($dept['ihomis_ward_codes'] ?? []) : ($dept->ihomis_ward_codes ?? []);
            if (is_array($codes)) {
                foreach ($codes as $code) {
                    $clean = strtoupper(trim((string) $code));
                    if ($clean !== '') {
                        $mappedCodes[$clean] = true;
                    }
                }
            }
        }

        foreach (self::BUILTIN_SPECIAL_WARDS as $special) {
            $mappedCodes[$special] = true;
        }

        $unmapped = [];
        foreach ($ihomisWards as $hw) {
            $stat = strtoupper(trim((string) ($hw['wardstat'] ?? '')));
            $code = strtoupper(trim((string) ($hw['wardcode'] ?? '')));
            if ($stat !== 'A' || $code === '' || isset($mappedCodes[$code])) {
                continue;
            }
            $unmapped[] = [
                'wardcode' => $code,
                'wardname' => trim((string) ($hw['wardname'] ?? $code)),
            ];
        }

        return $unmapped;
    }

    /**
     * Run strictly read-only infrastructure and integration checks.
     */
    public function checkSystemHealth(Collection|array $departments, array $ihomisWards): array
    {
        $now = now(self::TZ);

        // 1. Local database check
        $localDb = [
            'status' => 'ok',
            'driver' => config('database.default'),
            'latency_ms' => null,
            'error' => null,
        ];
        try {
            $t0 = microtime(true);
            DB::select('SELECT 1');
            $localDb['latency_ms'] = round((microtime(true) - $t0) * 1000, 1);
        } catch (\Throwable $e) {
            $localDb['status'] = 'error';
            $localDb['error'] = mb_substr($e->getMessage(), 0, 180);
        }

        // 2. External iHOMIS read-only check
        $ihomisDb = [
            'status' => IctDemoService::isActive() ? 'demo' : 'ok',
            'latency_ms' => null,
            'active_ward_count' => count(array_filter($ihomisWards, fn ($w) => ($w['wardstat'] ?? '') === 'A')),
            'error' => null,
        ];
        if (!IctDemoService::isActive()) {
            try {
                $t0 = microtime(true);
                DB::connection('ihomis')->select('SELECT 1');
                $ihomisDb['latency_ms'] = round((microtime(true) - $t0) * 1000, 1);
            } catch (\Throwable $e) {
                $ihomisDb['status'] = 'unreachable';
                $ihomisDb['error'] = mb_substr($e->getMessage(), 0, 180);
            }
        }

        // 3. Queue, failed jobs, and sessions
        $pendingJobs = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
        $failedJobs = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        $activeSessions = Schema::hasTable('sessions')
            ? DB::table('sessions')->where('last_activity', '>=', now()->subMinutes(30)->getTimestamp())->count()
            : 0;

        // 4. Broadcaster / Reverb status
        $broadcastDriver = (string) config('broadcasting.default', 'log');
        $reverbReachable = null;
        if ($broadcastDriver === 'reverb') {
            $host = (string) config('broadcasting.connections.reverb.options.host', '127.0.0.1');
            $port = (int) config('broadcasting.connections.reverb.options.port', 8080);
            $fp = @fsockopen($host, $port, $errno, $errstr, 0.75);
            $reverbReachable = is_resource($fp);
            if ($fp) {
                fclose($fp);
            }
        }

        // 5. Storage disk & error log size
        $storagePath = storage_path();
        $freeBytes = @disk_free_space($storagePath);
        $totalBytes = @disk_total_space($storagePath);
        $logPath = storage_path('logs/laravel.log');
        $logSizeBytes = file_exists($logPath) ? (int) filesize($logPath) : 0;

        // 6. Unmapped active iHOMIS wards
        $unmappedWards = $this->findUnmappedActiveIhomisWards($departments, $ihomisWards);

        // 7. Last backup & last diagnostics ping
        $lastBackup = Schema::hasTable('ict_audit_logs')
            ? IctAuditLog::where('action', 'backup.exported')->orderByDesc('id')->first()
            : null;
        $lastPing = Schema::hasTable('ict_audit_logs')
            ? IctAuditLog::where('action', 'diagnostics.ping')->orderByDesc('id')->first()
            : null;

        return [
            'checked_at' => $now->format('M d, Y h:i:s A'),
            'local_db' => $localDb,
            'ihomis_db' => $ihomisDb,
            'queue' => [
                'driver' => (string) config('queue.default', 'sync'),
                'pending_jobs' => $pendingJobs,
                'failed_jobs' => $failedJobs,
            ],
            'sessions' => [
                'driver' => (string) config('session.driver', 'file'),
                'active_30m' => $activeSessions,
            ],
            'broadcast' => [
                'driver' => $broadcastDriver,
                'reverb_reachable' => $reverbReachable,
            ],
            'runtime' => [
                'php_version' => PHP_VERSION,
                'laravel_version' => app()->version(),
                'app_env' => (string) config('app.env'),
                'disk_free_gb' => $freeBytes !== false ? round($freeBytes / 1073741824, 1) : null,
                'disk_total_gb' => $totalBytes !== false ? round($totalBytes / 1073741824, 1) : null,
                'log_size_kb' => round($logSizeBytes / 1024, 1),
            ],
            'unmapped_ihomis_wards' => $unmappedWards,
            'last_backup' => $lastBackup ? [
                'exported_at' => $lastBackup->created_at?->timezone(self::TZ)->format('M d, Y h:i A'),
                'actor' => $lastBackup->actor_name,
            ] : null,
            'last_diagnostics_ping' => $lastPing ? [
                'ran_at' => $lastPing->created_at?->timezone(self::TZ)->format('M d, Y h:i A'),
                'actor' => $lastPing->actor_name,
            ] : null,
        ];
    }

    /**
     * Read trailing entries from storage/logs/laravel.log safely without loading large files.
     */
    public function readErrorLogTail(int $limit = 100, string $level = 'all'): array
    {
        $logPath = storage_path('logs/laravel.log');
        if (!file_exists($logPath) || !is_readable($logPath)) {
            return [
                'exists' => false,
                'file_size_kb' => 0,
                'entries' => [],
            ];
        }

        $size = (int) filesize($logPath);
        $maxRead = 262144; // 256 KB tail
        $offset = max(0, $size - $maxRead);

        $fh = fopen($logPath, 'rb');
        if ($fh === false) {
            return [
                'exists' => true,
                'file_size_kb' => round($size / 1024, 1),
                'entries' => [],
            ];
        }
        if ($offset > 0) {
            fseek($fh, $offset);
        }
        $chunk = stream_get_contents($fh) ?: '';
        fclose($fh);

        $lines = preg_split("/\r\n|\n|\r/", $chunk) ?: [];
        $entries = [];
        $current = null;

        foreach ($lines as $line) {
            if (preg_match('/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}[^\]]*)\]\s+([A-Za-z0-9_-]+)\.([A-Z]+):\s*(.*)$/', $line, $m)) {
                if ($current !== null) {
                    $entries[] = $current;
                }
                $current = [
                    'timestamp' => $m[1],
                    'env' => $m[2],
                    'level' => strtoupper($m[3]),
                    'message' => mb_substr(trim($m[4]), 0, 500),
                ];
            } elseif ($current !== null && trim($line) !== '' && mb_strlen($current['message']) < 500) {
                if (!str_starts_with($line, '#')) {
                    $current['message'] = mb_substr($current['message'] . ' ' . trim($line), 0, 500);
                }
            }
        }
        if ($current !== null) {
            $entries[] = $current;
        }

        $levelUpper = strtoupper(trim($level));
        if ($levelUpper !== 'ALL' && $levelUpper !== '') {
            $entries = array_values(array_filter($entries, fn ($e) => $e['level'] === $levelUpper));
        }

        $entries = array_slice(array_reverse($entries), 0, max(10, min(200, $limit)));

        return [
            'exists' => true,
            'file_size_kb' => round($size / 1024, 1),
            'entries' => $entries,
        ];
    }

    /**
     * Build a non-blocking, read-only JSON snapshot of local clearance tables.
     */
    public function buildReadOnlyBackupPayload(): array
    {
        $tables = [
            'departments',
            'holidays',
            'clearance_transactions',
            'clearance_logs',
            'clearance_pending_remarks',
            'clearance_reroute_histories',
            'discharge_slips',
            'discharge_slip_logs',
            'credit_promissory_notes',
            'credit_grantors',
            'quality_variances',
            'ict_audit_logs',
            'system_announcements',
        ];

        $snapshot = [
            'generated_at' => now(self::TZ)->toIso8601String(),
            'app_env' => (string) config('app.env'),
            'database_connection' => DB::getDefaultConnection(),
            'tables' => [],
        ];

        if (Schema::hasTable('users')) {
            $snapshot['tables']['users'] = DB::table('users')
                ->select(['id', 'name', 'email', 'department', 'is_active', 'last_seen_at', 'last_login_at', 'created_at', 'updated_at'])
                ->get()
                ->all();
        }

        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                $snapshot['tables'][$table] = DB::table($table)->get()->all();
            }
        }

        return $snapshot;
    }
}
