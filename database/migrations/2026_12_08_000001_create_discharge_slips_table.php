<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discharge_slips', function (Blueprint $table) {
            $table->id();
            $table->string('slip_number', 32)->unique();
            $table->string('hospital_number', 32)->index();
            $table->string('enccode', 64)->nullable()->index();
            $table->string('patient_name');
            $table->string('ward_room', 120)->nullable();
            $table->date('slip_date');

            $table->boolean('is_philhealth')->default(false);
            $table->boolean('is_non_philhealth')->default(false);
            $table->boolean('is_member_dependent')->default(false);
            $table->boolean('is_indigent')->default(false);

            $table->foreignId('billing_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('billing_staff_name')->nullable();
            $table->string('billing_discharge_staff_name')->nullable();
            $table->date('billing_discharge_date')->nullable();
            $table->string('billing_discharge_time', 20)->nullable();
            $table->timestamp('billing_cleared_at')->nullable();

            $table->string('disposition', 32)->nullable()->index();
            $table->foreignId('nurse_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('nurse_staff_name')->nullable();
            $table->date('ward_discharge_date')->nullable();
            $table->string('ward_discharge_time', 20)->nullable();
            $table->timestamp('ward_released_at')->nullable();

            $table->string('status', 32)->default('pending_ward')->index();
            $table->string('ihomis_source', 16)->default('manual');
            $table->text('remarks')->nullable();
            $table->text('cancelled_reason')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discharge_slips');
    }
};
