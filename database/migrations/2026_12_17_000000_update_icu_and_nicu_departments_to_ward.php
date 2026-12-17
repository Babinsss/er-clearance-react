<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('departments')
            ->whereIn('name', ['ICU', 'NICU'])
            ->where('category', '!=', 'Ward')
            ->update(['category' => 'Ward']);
    }

    public function down(): void
    {
        DB::table('departments')
            ->whereIn('name', ['ICU', 'NICU'])
            ->where('category', 'Ward')
            ->update(['category' => 'Cost Center']);
    }
};
