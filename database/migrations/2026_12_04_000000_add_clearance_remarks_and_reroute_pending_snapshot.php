<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clearance_logs', function (Blueprint $table) {
            $table->text('remarks')->nullable()->after('user_id');
        });

        Schema::table('clearance_reroute_histories', function (Blueprint $table) {
            $table->json('previous_pending_remarks')->nullable()->after('previous_logs');
        });
    }

    public function down(): void
    {
        Schema::table('clearance_logs', function (Blueprint $table) {
            $table->dropColumn('remarks');
        });

        Schema::table('clearance_reroute_histories', function (Blueprint $table) {
            $table->dropColumn('previous_pending_remarks');
        });
    }
};
