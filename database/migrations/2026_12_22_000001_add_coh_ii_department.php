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
        $exists = DB::table('departments')
            ->whereRaw('LOWER(TRIM(name)) = ?', ['coh ii (chief of hospital ii)'])
            ->exists();

        if (!$exists) {
            DB::table('departments')->insert([
                'name' => 'COH II (Chief of Hospital II)',
                'category' => 'Management',
                'is_24_7' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('departments')
            ->where('name', 'COH II (Chief of Hospital II)')
            ->delete();
    }
};
