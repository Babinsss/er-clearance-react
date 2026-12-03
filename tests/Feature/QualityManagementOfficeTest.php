<?php

namespace Tests\Feature;

use App\Http\Controllers\ClearanceController;
use App\Models\ClearanceLog;
use App\Models\ClearanceTransaction;
use App\Models\Department;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class QualityManagementOfficeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('ihomis');
        parent::tearDown();
    }

    public function test_qmo_department_exists_and_qmo_dashboard_is_strictly_read_only(): void
    {
        $this->assertTrue(
            Department::where('name', 'Quality Management Office')->exists()
        );

        $qmoUser = User::factory()->create([
            'name' => 'QMO Officer',
            'department' => 'Quality Management Office',
        ]);

        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-QMO-001',
            'hospital_number' => '000000810001',
            'patient_name' => 'CRUZ, ELENA',
            'room_ward' => 'Emergency Room',
            'disposition' => 'Improved',
            'overall_status' => 'Cleared',
        ]);

        $this->actingAs($qmoUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Billing')
                ->where('isQmoUser', true)
                ->where('canGenerateReports', true)
                ->where('canViewMayGoHome', true)
                ->where('canClearCacOffHours', false)
                ->where('isBillingHead', false)
                ->has('costCenterStats')
                ->has('clearedPatients', 0)
                ->has('archivedPatients', 0)
                ->where('totalArchivedCount', 0)
            );

        // Strictly read-only: archive, clearance sign-off, and CAC off-hours clear are forbidden
        $this->actingAs($qmoUser)
            ->post('/clearance/archive', ['enccode' => $tx->enccode])
            ->assertForbidden();

        $this->actingAs($qmoUser)
            ->post('/clearance', ['enccode' => $tx->enccode, 'department' => 'Pharmacy'])
            ->assertForbidden();

        $this->actingAs($qmoUser)
            ->post('/billing/clear-credit', ['enccode' => $tx->enccode])
            ->assertForbidden();

        $this->assertSame('Cleared', $tx->fresh()->overall_status);
    }

    public function test_billing_print_archive_records_timestamps_and_qmo_reports_show_per_patient_turnarounds(): void
    {
        $qmoUser = User::factory()->create([
            'name' => 'QMO Auditor',
            'department' => 'Quality Management Office',
        ]);
        $billingUser = User::factory()->create([
            'name' => 'RITA BILLING',
            'department' => 'Billing & Claims',
        ]);
        $pharmaUser = User::factory()->create([
            'name' => 'PHARMA STAFF',
            'department' => 'Pharmacy',
        ]);

        // Routed at 08:00 AM
        $routedAt = Carbon::create(2026, 12, 3, 8, 0, 0, 'Asia/Manila');
        Carbon::setTestNow($routedAt);

        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-QMO-TAT-001',
            'hospital_number' => '000000810002',
            'patient_name' => 'SANTOS, MARCO',
            'room_ward' => 'Emergency Room',
            'disposition' => 'Improved',
            'encoded_by' => 'ER NURSE',
            'overall_status' => 'Routing in Progress',
        ]);

        // Pharmacy clears at 08:10 AM (10m)
        Carbon::setTestNow(Carbon::create(2026, 12, 3, 8, 10, 0, 'Asia/Manila'));
        ClearanceLog::create([
            'enccode' => $tx->enccode,
            'department' => 'Pharmacy',
            'user_id' => $pharmaUser->id,
        ]);

        // Remaining ER cost centers clear at 08:25 AM (25m routing turnaround)
        Carbon::setTestNow(Carbon::create(2026, 12, 3, 8, 25, 0, 'Asia/Manila'));
        foreach (['Laboratory', 'Radiology', 'Cardio Pulmo', 'CSR'] as $dept) {
            ClearanceLog::create([
                'enccode' => $tx->enccode,
                'department' => $dept,
                'user_id' => $pharmaUser->id,
            ]);
        }
        ClearanceController::recalculateStatus($tx->enccode);

        $tx->refresh();
        $this->assertSame('Cleared', $tx->overall_status);
        $this->assertNotNull($tx->cleared_at);

        // Billing prints and archives at 08:40 AM (15m print turnaround, 40m total end-to-end)
        Carbon::setTestNow(Carbon::create(2026, 12, 3, 8, 40, 0, 'Asia/Manila'));
        $this->actingAs($billingUser)
            ->post('/clearance/archive', ['enccode' => $tx->enccode])
            ->assertRedirect();

        $tx->refresh();
        $this->assertSame('Archived', $tx->overall_status);
        $this->assertNotNull($tx->billing_received_at);
        $this->assertSame('RITA BILLING', $tx->billing_received_by);

        // QMO fetches routed reports JSON
        $reportRes = $this->actingAs($qmoUser)
            ->getJson('/billing/reports')
            ->assertOk();

        $record = $reportRes->json('records.0');
        $this->assertSame('SANTOS, MARCO', $record['patient_name']);
        $this->assertSame('25m', $record['routing_turnaround_formatted']);
        $this->assertSame('RITA BILLING', $record['billing_printed_by']);
        $this->assertSame('15m', $record['billing_print_turnaround_formatted']);
        $this->assertSame('40m', $record['total_turnaround_formatted']);

        $pharmaStation = collect($record['station_turnarounds'])->firstWhere('department', 'Pharmacy');
        $this->assertSame('Cleared', $pharmaStation['status']);
        $this->assertSame('10m', $pharmaStation['duration_formatted']);

        // QMO can print report and export CSV with turnaround + billing print columns
        $this->actingAs($qmoUser)
            ->get('/billing/reports/print')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/PrintRoutedReport')
                ->where('isQmoUser', true)
                ->where('records.0.billing_printed_by', 'RITA BILLING')
                ->where('records.0.total_turnaround_formatted', '40m')
            );

        $csvResponse = $this->actingAs($qmoUser)
            ->get('/billing/reports/csv')
            ->assertOk();

        $csvContent = $csvResponse->streamedContent();
        $this->assertStringContainsString('Billing Printed Date & Time', $csvContent);
        $this->assertStringContainsString('Billing Printed By', $csvContent);
        $this->assertStringContainsString('End-to-End Turnaround', $csvContent);
        $this->assertStringContainsString('RITA BILLING', $csvContent);
        $this->assertStringContainsString('Pharmacy: 10m', $csvContent);
    }

    public function test_qmo_can_access_may_go_home_with_philhealth_and_non_philhealth_filters(): void
    {
        config(['database.connections.ihomis' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]]);
        DB::purge('ihomis');

        $schema = Schema::connection('ihomis');
        $schema->create('hadmlog', function ($t) {
            $t->string('enccode');
            $t->string('hpercode');
            $t->string('admstat')->default('A');
            $t->string('admdate')->nullable();
            $t->string('disdate')->nullable();
            $t->string('dispcode')->nullable();
            $t->string('disnotice')->default('N');
            $t->string('tscode')->nullable();
        });
        $schema->create('henctr', function ($t) {
            $t->string('enccode');
            $t->string('phicclaim')->nullable();
        });
        $schema->create('hperson', function ($t) {
            $t->string('hpercode');
            $t->string('patlast');
            $t->string('patfirst');
            $t->string('patmiddle')->nullable();
            $t->string('patsuffix')->nullable();
        });
        $schema->create('hpatcon', function ($t) {
            $t->string('enccode');
            $t->string('nbb')->nullable();
            $t->string('oecbclaim')->nullable();
        });
        $schema->create('htypser', function ($t) {
            $t->string('tscode');
            $t->string('tsdesc');
        });
        $schema->create('hpatroom', function ($t) {
            $t->string('enccode');
            $t->string('wardcode')->nullable();
            $t->string('rmintkey')->nullable();
            $t->string('bdintkey')->nullable();
            $t->string('patrmstat')->nullable();
            $t->string('hprdate')->nullable();
            $t->string('hprtime')->nullable();
        });
        $schema->create('hward', function ($t) {
            $t->string('wardcode');
            $t->string('wardname');
            $t->string('wardstat')->default('A');
        });
        $schema->create('hroom', function ($t) {
            $t->string('rmintkey');
            $t->string('rmname');
        });
        $schema->create('hbed', function ($t) {
            $t->string('bdintkey');
            $t->string('bdname');
        });
        $schema->create('hdocord', function ($t) {
            $t->string('enccode');
            $t->string('orcode');
            $t->string('dodate')->nullable();
            $t->string('ordcon')->nullable();
        });

        $ihomis = DB::connection('ihomis');
        $ihomis->table('hperson')->insert([
            ['hpercode' => 'H-PH-1', 'patlast' => 'REYES', 'patfirst' => 'ANA', 'patmiddle' => 'B', 'patsuffix' => null],
            ['hpercode' => 'H-NON-1', 'patlast' => 'GARCIA', 'patfirst' => 'LUIS', 'patmiddle' => null, 'patsuffix' => null],
        ]);
        $ihomis->table('henctr')->insert([
            ['enccode' => 'ENC-PH-1', 'phicclaim' => 'Y'],
            ['enccode' => 'ENC-NON-1', 'phicclaim' => 'N'],
        ]);
        $ihomis->table('hpatcon')->insert([
            ['enccode' => 'ENC-PH-1', 'nbb' => 'Y', 'oecbclaim' => 'N'],
        ]);
        $ihomis->table('hadmlog')->insert([
            ['enccode' => 'ENC-PH-1', 'hpercode' => 'H-PH-1', 'admstat' => 'A', 'admdate' => '2026-12-03 08:00:00', 'disnotice' => 'Y'],
            ['enccode' => 'ENC-NON-1', 'hpercode' => 'H-NON-1', 'admstat' => 'A', 'admdate' => '2026-12-03 09:00:00', 'disnotice' => 'Y'],
        ]);

        $qmoUser = User::factory()->create([
            'name' => 'QMO Monitor',
            'department' => 'Quality Management Office',
        ]);
        $wardUser = User::factory()->create([
            'name' => 'Ward Nurse',
            'department' => 'OB Ward',
        ]);

        $this->actingAs($wardUser)
            ->getJson('/billing/may-go-home')
            ->assertForbidden();

        $allRes = $this->actingAs($qmoUser)
            ->getJson('/billing/may-go-home?period=active&philhealth=all')
            ->assertOk();

        $allRes->assertJsonPath('summary.total', 2)
            ->assertJsonPath('summary.philhealth', 1)
            ->assertJsonPath('summary.non_philhealth', 1);

        $phRes = $this->actingAs($qmoUser)
            ->getJson('/billing/may-go-home?period=active&philhealth=philhealth')
            ->assertOk();

        $this->assertCount(1, $phRes->json('records'));
        $this->assertSame('PhilHealth', $phRes->json('records.0.philhealth_label'));
        $this->assertTrue($phRes->json('records.0.is_nbb'));

        $nonPhRes = $this->actingAs($qmoUser)
            ->getJson('/billing/may-go-home?period=active&philhealth=non_philhealth')
            ->assertOk();

        $this->assertCount(1, $nonPhRes->json('records'));
        $this->assertSame('Non-PhilHealth', $nonPhRes->json('records.0.philhealth_label'));
    }
}
