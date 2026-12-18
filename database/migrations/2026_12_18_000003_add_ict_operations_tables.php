<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'is_active')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_active')->default(true)->after('department');
            });
        }

        if (!Schema::hasTable('ict_audit_logs')) {
            Schema::create('ict_audit_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('actor_name', 150);
                $table->string('action', 80)->index();
                $table->string('target_type', 60)->nullable();
                $table->string('target_id', 120)->nullable();
                $table->string('summary', 255);
                $table->json('metadata')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamp('created_at')->useCurrent()->index();
            });
        }

        if (!Schema::hasTable('system_announcements')) {
            Schema::create('system_announcements', function (Blueprint $table) {
                $table->id();
                $table->string('title', 120);
                $table->string('message', 500);
                $table->string('tone', 20)->default('info');
                $table->boolean('is_active')->default(false);
                $table->string('updated_by', 150)->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('system_announcements');
        Schema::dropIfExists('ict_audit_logs');

        if (Schema::hasColumn('users', 'is_active')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('is_active');
            });
        }
    }
};
