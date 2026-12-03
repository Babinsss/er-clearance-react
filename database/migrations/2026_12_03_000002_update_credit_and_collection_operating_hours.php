<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('departments')
            ->whereIn('name', ['Credit and Collection', 'Credit & Collection'])
            ->update([
                'is_24_7' => false,
                'open_time' => '08:00',
                'close_time' => '17:00',
                'updated_at' => now(),
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('departments')
            ->whereIn('name', ['Credit and Collection', 'Credit & Collection'])
            ->update([
                'is_24_7' => false,
                'open_time' => '07:00',
                'close_time' => '18:30',
                'updated_at' => now(),
            ]);
    }
};
