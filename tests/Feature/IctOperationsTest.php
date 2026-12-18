<?php

namespace Tests\Feature;

use App\Models\ClearanceLog;
use App\Models\ClearanceTransaction;
use App\Models\Department;
use App\Models\IctAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class IctOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        DB::purge('ihomis');
        parent::tearDown();
    }

    public function test_ict_health_unmapped_wards_and_safe_diagnostics_do_not_affect_live_transactions(): void
    {
        Config::set('database.connections.ihomis', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('ihomis');

        $schema = Schema::connection('ihomis');
        $schema->create('hward', function ($t) {
            $t->string('wardcode')->primary();
            $t->string('wardname');
            $t->string('wardstat')->default('A');
        });
        DB::connection('ihomis')->table('hward')->insert([
            ['wardcode' => 'MEDML', 'wardname' => 'MEDICAL WARD (MALE)', 'wardstat' => 'A'],
            ['wardcode' => 'NEWISO', 'wardname' => 'NEW ISOLATION UNIT', 'wardstat' => 'A'],
        ]);

        Department::create([
            'name' => 'Male Medical Ward',
            'category' => 'Ward',
            'ihomis_ward_codes' => ['MEDML'],
            'is_24_7' => true,
        ]);

        $admin = User::factory()->create(['department' => 'ICT / Admin']);
        $wardUser = User::factory()->create(['department' => 'Male Medical Ward']);

        $liveTx = ClearanceTransaction::create([
            'enccode' => 'ENC-LIVE-SAFE-1',
            'hospital_number' => '0000095001',
            'patient_name' => 'SANTOS, LINA',
            'room_ward' => 'Male Medical Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
        ]);

        // Non-ICT users cannot access ICT operations routes
        $this->actingAs($wardUser)->getJson('/admin/system-health')->assertForbidden();
        $this->actingAs($wardUser)->getJson('/admin/audit-logs')->assertForbidden();
        $this->actingAs($wardUser)->getJson('/admin/error-logs')->assertForbidden();
        $this->actingAs($wardUser)->post('/admin/announcement', [
            'is_active' => true,
            'tone' => 'info',
            'title' => 'Test',
            'message' => 'Blocked',
        ])->assertForbidden();
        $this->actingAs($wardUser)->get('/admin/backup/download')->assertForbidden();

        // System Health reports unmapped active iHOMIS ward NEWISO
        $healthRes = $this->actingAs($admin)
            ->getJson('/admin/system-health')
            ->assertOk();

        $healthRes->assertJsonPath('local_db.status', 'ok')
            ->assertJsonPath('ihomis_db.status', 'ok')
            ->assertJsonPath('unmapped_ihomis_wards.0.wardcode', 'NEWISO');

        // Safe diagnostics ping + read-only backup + error logs
        $this->actingAs($admin)
            ->postJson('/admin/diagnostics/ping')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->actingAs($admin)
            ->getJson('/admin/error-logs?level=all')
            ->assertOk()
            ->assertJsonStructure(['exists', 'file_size_kb', 'entries']);

        $backupRes = $this->actingAs($admin)
            ->get('/admin/backup/download')
            ->assertOk();

        $backupJson = json_decode($backupRes->streamedContent(), true);
        $this->assertArrayHasKey('tables', $backupJson);
        $this->assertArrayHasKey('clearance_transactions', $backupJson['tables']);
        $this->assertArrayNotHasKey('password', $backupJson['tables']['users'][0]);

        // Live transaction remains completely untouched
        $this->assertSame('Routing in Progress', $liveTx->fresh()->overall_status);
        $this->assertDatabaseMissing('clearance_logs', ['enccode' => 'ENC-LIVE-SAFE-1']);
    }

    public function test_ict_department_operating_hours_user_deactivation_session_revoke_banner_and_audit_log(): void
    {
        $admin = User::factory()->create(['name' => 'ICT Chief', 'department' => 'ICT / Admin']);
        $staff = User::factory()->create([
            'name' => 'Ward Clerk',
            'email' => 'clerk@rmph.local',
            'department' => 'OB Ward',
            'is_active' => true,
        ]);

        // 1. Update department operating hours
        $dept = Department::firstOrCreate(
            ['name' => 'Credit and Collection'],
            ['category' => 'Cost Center', 'is_24_7' => true]
        );

        $this->actingAs($admin)
            ->put("/admin/departments/{$dept->id}", [
                'name' => 'Credit and Collection',
                'category' => 'Cost Center',
                'is_24_7' => false,
                'open_time' => '08:00',
                'close_time' => '17:00',
            ])
            ->assertRedirect();

        $dept->refresh();
        $this->assertFalse($dept->is_24_7);
        $this->assertSame('08:00', $dept->open_time);
        $this->assertSame('17:00', $dept->close_time);

        // 2. Publish non-blocking system announcement banner
        $this->actingAs($admin)
            ->post('/admin/announcement', [
                'is_active' => true,
                'tone' => 'warning',
                'title' => 'iHOMIS Maintenance',
                'message' => 'Scheduled maintenance tonight at 11:30 PM.',
            ])
            ->assertRedirect();

        $this->actingAs($staff)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('systemAnnouncement.title', 'iHOMIS Maintenance')
                ->where('systemAnnouncement.tone', 'warning')
            );

        // 3. Force logout & deactivate staff account
        $this->actingAs($admin)
            ->post("/admin/users/{$staff->id}/revoke-session")
            ->assertRedirect();

        $this->actingAs($admin)
            ->post("/admin/users/{$staff->id}/toggle-active")
            ->assertRedirect();

        $this->assertFalse($staff->fresh()->is_active);

        // Deactivated staff cannot log in
        auth()->logout();
        $this->post('/login', [
            'email' => 'clerk@rmph.local',
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        // ICT audit logs recorded all changes
        $auditRes = $this->actingAs($admin)
            ->getJson('/admin/audit-logs')
            ->assertOk();

        $actions = collect($auditRes->json('logs'))->pluck('action')->all();
        $this->assertContains('department.updated', $actions);
        $this->assertContains('announcement.enabled', $actions);
        $this->assertContains('user.session_revoked', $actions);
        $this->assertContains('user.deactivated', $actions);
        $this->assertGreaterThanOrEqual(4, IctAuditLog::count());
    }
}
