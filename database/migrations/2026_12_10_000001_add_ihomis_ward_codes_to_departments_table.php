<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->json('ihomis_ward_codes')->nullable()->after('category');
        });

        $mappings = [
            'Surgical Ward' => ['FMSUR', 'MLSUR'],
            'Ortho Ward' => ['ORW'],
            'OB Ward' => ['OBGYN'],
            'Pedia Ward' => ['PDW'],
            'Male Medical Ward' => ['MEDML'],
            'Female Medical Ward' => ['MEDFM'],
            'Veterans Ward' => ['VTWRD'],
            'Pay Ward' => ['PAY', 'WRDEX', 'MISOM', 'MISOF', 'PRIV', 'INF', 'PWRD'],
        ];

        foreach ($mappings as $departmentName => $wardCodes) {
            DB::table('departments')
                ->where('name', $departmentName)
                ->update(['ihomis_ward_codes' => json_encode($wardCodes)]);
        }
    }

    public function down(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->dropColumn('ihomis_ward_codes');
        });
    }
};
