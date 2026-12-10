<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discharge_slips', function (Blueprint $table) {
            $table->string('form_type', 10)->default('F01')->after('slip_number')->index();
        });
    }

    public function down(): void
    {
        Schema::table('discharge_slips', function (Blueprint $table) {
            $table->dropIndex(['form_type']);
            $table->dropColumn('form_type');
        });
    }
};
