<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clearance_transactions', function (Blueprint $table) {
            $table->boolean('requires_hdu')->default(false)->after('requires_nicu');
        });
    }

    public function down(): void
    {
        Schema::table('clearance_transactions', function (Blueprint $table) {
            $table->dropColumn('requires_hdu');
        });
    }
};
