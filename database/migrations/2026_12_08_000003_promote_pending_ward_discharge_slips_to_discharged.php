<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('discharge_slips')
            ->where('status', 'pending_ward')
            ->update(['status' => 'discharged']);
    }

    public function down(): void
    {
        // One-way data normalization; Ward Release status is retired.
    }
};
