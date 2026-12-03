<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('clearance_transactions', function (Blueprint $table) {
            if (!Schema::hasColumn('clearance_transactions', 'cleared_at')) {
                $table->timestamp('cleared_at')->nullable()->after('overall_status');
            }
            if (!Schema::hasColumn('clearance_transactions', 'billing_received_at')) {
                $table->timestamp('billing_received_at')->nullable()->after('encoded_by');
            }
            if (!Schema::hasColumn('clearance_transactions', 'billing_received_by')) {
                $table->string('billing_received_by')->nullable()->after('billing_received_at');
            }
        });

        $exists = DB::table('departments')
            ->whereRaw('LOWER(TRIM(name)) = ?', ['quality management office'])
            ->exists();

        if (!$exists) {
            DB::table('departments')->insert([
                'name' => 'Quality Management Office',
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
        Schema::table('clearance_transactions', function (Blueprint $table) {
            if (Schema::hasColumn('clearance_transactions', 'cleared_at')) {
                $table->dropColumn('cleared_at');
            }
        });

        DB::table('departments')->where('name', 'Quality Management Office')->delete();
    }
};
