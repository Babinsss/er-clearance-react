<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('quality_variances', function (Blueprint $table) {
            $table->id();
            $table->string('reference_code', 40)->unique();
            $table->string('enccode', 120)->nullable()->index();
            $table->string('hospital_number', 64)->nullable()->index();
            $table->string('patient_name')->nullable();
            $table->string('room_ward', 120)->nullable();
            $table->string('department', 120)->nullable()->index();
            $table->string('category', 80)->index();
            $table->string('severity', 20)->default('Medium')->index();
            $table->string('status', 30)->default('Open')->index();
            $table->string('summary', 255);
            $table->text('root_cause')->nullable();
            $table->text('corrective_action')->nullable();
            $table->string('assigned_to', 150)->nullable();
            $table->date('due_date')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('quality_variances');
    }
};
