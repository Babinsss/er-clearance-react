<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $targets = [
            'Male Medical Ward' => ['MEDML', 'MISOM', 'MISOF'],
            'Female Medical Ward' => ['MEDFM', 'MISOM', 'MISOF'],
        ];

        foreach ($targets as $departmentName => $requiredCodes) {
            $row = DB::table('departments')->where('name', $departmentName)->first();
            if (!$row) {
                continue;
            }

            $existing = json_decode((string) ($row->ihomis_ward_codes ?? '[]'), true);
            $existing = is_array($existing) ? $existing : [];
            $merged = array_values(array_unique(array_map(
                fn ($code) => strtoupper(trim((string) $code)),
                array_merge($existing, $requiredCodes)
            )));

            DB::table('departments')
                ->where('id', $row->id)
                ->update(['ihomis_ward_codes' => json_encode($merged)]);
        }
    }

    public function down(): void
    {
        $rollback = [
            'Male Medical Ward' => ['MEDML'],
            'Female Medical Ward' => ['MEDFM'],
        ];

        foreach ($rollback as $departmentName => $codes) {
            DB::table('departments')
                ->where('name', $departmentName)
                ->update(['ihomis_ward_codes' => json_encode($codes)]);
        }
    }
};
