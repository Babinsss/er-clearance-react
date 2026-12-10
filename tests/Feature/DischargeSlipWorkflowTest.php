<?php

namespace Tests\Feature;

use App\Models\ClearanceTransaction;
use App\Models\DischargeSlip;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DischargeSlipWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createBillingPilotUser(): User
    {
        return User::factory()->create([
            'name' => 'Billing Staff',
            'email' => 'billing@gmail.com',
            'department' => 'Billing & Claims',
        ]);
    }

    private function setupMockIhomisSqlite(): void
    {
        config([
            'database.connections.ihomis' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ],
        ]);
        DB::purge('ihomis');

        $schema = Schema::connection('ihomis');

        $schema->create('hperson', function ($table) {
            $table->string('hpercode')->primary();
            $table->string('patlast');
            $table->string('patfirst');
            $table->string('patmiddle')->nullable();
            $table->string('patsuffix')->nullable();
        });

        $schema->create('henctr', function ($table) {
            $table->string('enccode')->primary();
            $table->string('hpercode');
            $table->string('toecode')->nullable();
            $table->string('encdate')->nullable();
            $table->string('phicclaim')->nullable();
        });

        $schema->create('hadmlog', function ($table) {
            $table->string('enccode')->primary();
            $table->string('hpercode');
            $table->string('admstat')->nullable();
            $table->string('admdate')->nullable();
            $table->string('disdate')->nullable();
            $table->string('dispcode')->nullable();
            $table->string('disnotice')->nullable();
            $table->string('tscode')->nullable();
        });

        $schema->create('hpatcon', function ($table) {
            $table->string('enccode')->primary();
            $table->string('nbb')->nullable();
        });

        $schema->create('htypser', function ($table) {
            $table->string('tscode')->primary();
            $table->string('tsdesc')->nullable();
        });

        $schema->create('hpatroom', function ($table) {
            $table->string('enccode');
            $table->string('wardcode')->nullable();
            $table->string('rmintkey')->nullable();
            $table->string('bdintkey')->nullable();
            $table->string('patrmstat')->nullable();
            $table->string('hprdate')->nullable();
            $table->string('hprtime')->nullable();
        });

        $schema->create('hward', function ($table) {
            $table->string('wardcode')->primary();
            $table->string('wardname')->nullable();
        });

        $schema->create('hroom', function ($table) {
            $table->string('rmintkey')->primary();
            $table->string('rmname')->nullable();
        });

        $schema->create('hbed', function ($table) {
            $table->string('bdintkey')->primary();
            $table->string('bdname')->nullable();
        });
    }

    public function test_discharge_slip_access_is_enabled_for_billing_and_head_of_billing_only(): void
    {
        $pilot = $this->createBillingPilotUser();
        $otherBilling = User::factory()->create([
            'name' => 'Rita Billing',
            'email' => 'rita@gmail.com',
            'department' => 'Billing & Claims',
        ]);
        $billingHead = User::factory()->create([
            'name' => 'Head of Billing',
            'email' => 'headofbilling@gmail.com',
            'department' => 'Head of Billing & Claims',
        ]);
        $ictAdmin = User::factory()->create([
            'name' => 'ICT Admin',
            'email' => 'ict@gmail.com',
            'department' => 'ICT / Admin',
        ]);
        $qmoUser = User::factory()->create([
            'name' => 'QMO Officer',
            'email' => 'qmo@gmail.com',
            'department' => 'Quality Management Office',
        ]);
        $wardUser = User::factory()->create([
            'name' => 'ER Nurse',
            'email' => 'er@gmail.com',
            'department' => 'Emergency Room',
        ]);

        foreach ([$pilot, $otherBilling, $billingHead, $ictAdmin] as $allowedUser) {
            $this->actingAs($allowedUser)
                ->get('/billing')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Dashboard/Billing')
                    ->where('canAccessDischargeSlips', true)
                    ->where('canGenerateReports', $allowedUser === $billingHead || $allowedUser === $ictAdmin)
                );

            $this->actingAs($allowedUser)->getJson('/discharge-slips')->assertOk();
        }

        $this->actingAs($billingHead)
            ->get('/discharge-slips/report?period=today')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Billing/PrintDischargeReport'));

        $this->actingAs($ictAdmin)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/Index'));

        $this->actingAs($qmoUser)
            ->get('/billing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Billing')
                ->where('canAccessDischargeSlips', false)
            );

        $this->actingAs($qmoUser)->getJson('/discharge-slips')->assertForbidden();
        $this->actingAs($wardUser)->getJson('/discharge-slips')->assertForbidden();
    }

    public function test_lookup_auto_detects_philhealth_and_clearance_disposition_for_er_and_admitted(): void
    {
        $this->setupMockIhomisSqlite();
        $pilot = $this->createBillingPilotUser();
        $ihomis = DB::connection('ihomis');

        // 1. ER patient (no hadmlog row), PhilHealth Indigent (phicclaim = Y, nbb = Y), Clearance disposition = HAMA
        $ihomis->table('hperson')->insert([
            'hpercode' => '000000000131506',
            'patlast' => 'JOSEPH',
            'patfirst' => 'JEE ANTONETTE',
            'patmiddle' => 'BUENAVISTA',
        ]);
        $ihomis->table('henctr')->insert([
            'enccode' => 'ER000000000131506',
            'hpercode' => '000000000131506',
            'toecode' => 'ER',
            'encdate' => '2026-12-08 10:00:00',
            'phicclaim' => 'Y',
        ]);
        $ihomis->table('hpatcon')->insert([
            'enccode' => 'ER000000000131506',
            'nbb' => 'Y',
        ]);
        ClearanceTransaction::create([
            'enccode' => 'ER000000000131506',
            'hospital_number' => '000000000131506',
            'patient_name' => 'JOSEPH, JEE ANTONETTE',
            'room_ward' => 'Emergency Room',
            'disposition' => 'HAMA',
            'overall_status' => 'Cleared',
        ]);

        // 2. Admitted patient (hadmlog row), Non-PhilHealth, Clearance disposition = Transferred
        $ihomis->table('hperson')->insert([
            'hpercode' => '000000000999001',
            'patlast' => 'SANTOS',
            'patfirst' => 'JUAN',
            'patmiddle' => 'REYES',
        ]);
        $ihomis->table('henctr')->insert([
            'enccode' => 'ADM000000000999001',
            'hpercode' => '000000000999001',
            'toecode' => 'ADM',
            'encdate' => '2026-12-06 08:00:00',
            'phicclaim' => 'N',
        ]);
        $ihomis->table('hadmlog')->insert([
            'enccode' => 'ADM000000000999001',
            'hpercode' => '000000000999001',
            'admstat' => 'A',
            'admdate' => '2026-12-06 08:30:00',
            'disnotice' => 'Y',
        ]);
        $ihomis->table('hward')->insert(['wardcode' => 'SURG', 'wardname' => 'Surgical Ward']);
        $ihomis->table('hpatroom')->insert([
            'enccode' => 'ADM000000000999001',
            'wardcode' => 'SURG',
            'patrmstat' => 'A',
            'hprdate' => '2026-12-06',
            'hprtime' => '08:30:00',
        ]);
        ClearanceTransaction::create([
            'enccode' => 'ADM000000000999001',
            'hospital_number' => '000000000999001',
            'patient_name' => 'SANTOS, JUAN',
            'room_ward' => 'Surgical Ward',
            'disposition' => 'Transferred',
            'overall_status' => 'Routing in Progress',
        ]);

        // Assert ER lookup
        $this->actingAs($pilot)
            ->getJson('/discharge-slips/lookup?query=131506')
            ->assertOk()
            ->assertJsonPath('hospital_number', '000000000131506')
            ->assertJsonPath('selected_encounter.is_er', true)
            ->assertJsonPath('selected_encounter.is_philhealth', true)
            ->assertJsonPath('selected_encounter.is_indigent', true)
            ->assertJsonPath('selected_encounter.is_non_philhealth', false)
            ->assertJsonPath('selected_encounter.disposition', 'HAMA');

        // Assert Admitted lookup
        $this->actingAs($pilot)
            ->getJson('/discharge-slips/lookup?query=999001')
            ->assertOk()
            ->assertJsonPath('hospital_number', '000000000999001')
            ->assertJsonPath('selected_encounter.is_er', false)
            ->assertJsonPath('selected_encounter.is_philhealth', false)
            ->assertJsonPath('selected_encounter.is_non_philhealth', true)
            ->assertJsonPath('selected_encounter.disposition', 'TRANSFERRED');

        // Assert quick-picks separates ER patients with clearance and Admitted patients with clearance
        $this->actingAs($pilot)
            ->getJson('/discharge-slips/quick-picks')
            ->assertOk()
            ->assertJsonCount(1, 'er_clearances')
            ->assertJsonCount(1, 'admitted_clearances')
            ->assertJsonPath('er_clearances.0.enccode', 'ER000000000131506')
            ->assertJsonPath('admitted_clearances.0.enccode', 'ADM000000000999001');
    }

    public function test_full_discharge_slip_lifecycle_draft_issue_void_and_print(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 13, 24, 0, 'Asia/Manila'));
        $pilot = $this->createBillingPilotUser();

        // 1. Create Draft for Admitted patient with bottom Billing discharge fields blank & top Billing signature filled
        $draftRes = $this->actingAs($pilot)
            ->postJson('/discharge-slips', [
                'hospital_number' => '999001',
                'enccode' => 'ADM000000000999001',
                'patient_name' => 'JUAN R. SANTOS',
                'ward_room' => 'SURGICAL WARD',
                'slip_date' => '2026-12-08',
                'is_philhealth' => false,
                'is_non_philhealth' => true,
                'is_member_dependent' => false,
                'is_indigent' => false,
                'billing_staff_name' => 'BILLING STAFF',
                'billing_discharge_staff_name' => null,
                'billing_discharge_date' => null,
                'billing_discharge_time' => null,
                'disposition' => 'IMPROVED',
                'status' => DischargeSlip::STATUS_DRAFT,
            ])
            ->assertCreated();

        $draftSlip = DischargeSlip::firstOrFail();
        $this->assertSame('BCS-2026-00001', $draftSlip->slip_number);
        $this->assertSame('000000000999001', $draftSlip->hospital_number);
        $this->assertSame(DischargeSlip::STATUS_DRAFT, $draftSlip->status);
        $this->assertSame('BILLING STAFF', $draftSlip->billing_staff_name);
        $this->assertNull($draftSlip->billing_discharge_staff_name);
        $this->assertNull($draftSlip->billing_discharge_date);
        $this->assertNull($draftSlip->billing_discharge_time);
        $this->assertDatabaseHas('discharge_slip_logs', [
            'discharge_slip_id' => $draftSlip->id,
            'action' => 'draft_created',
        ]);

        // 2. Issue draft directly to Discharged (with optional manual bottom fields left blank; nurse block stays manual on printed slip)
        $this->actingAs($pilot)
            ->patchJson("/discharge-slips/{$draftSlip->id}/billing", [
                'patient_name' => 'JUAN R. SANTOS',
                'ward_room' => 'SURGICAL WARD',
                'slip_date' => '2026-12-08',
                'is_philhealth' => false,
                'is_non_philhealth' => true,
                'is_member_dependent' => false,
                'is_indigent' => false,
                'billing_staff_name' => 'BILLING STAFF',
                'billing_discharge_staff_name' => null,
                'billing_discharge_date' => null,
                'billing_discharge_time' => null,
                'disposition' => 'IMPROVED',
                'status' => DischargeSlip::STATUS_DISCHARGED,
            ])
            ->assertOk();

        $draftSlip->refresh();
        $this->assertSame(DischargeSlip::STATUS_DISCHARGED, $draftSlip->status);
        $this->assertNull($draftSlip->nurse_staff_name);
        $this->assertNotNull($draftSlip->billing_cleared_at);

        // 4. Create ER slip directly as Discharged with auto-populated Billing Date, Time, and Billing Staff Name
        $this->actingAs($pilot)
            ->postJson('/discharge-slips', [
                'hospital_number' => '131506',
                'enccode' => 'ER000000000131506',
                'patient_name' => 'JEE ANTONETTE B. JOSEPH',
                'ward_room' => 'EMERGENCY ROOM',
                'slip_date' => '2026-12-08',
                'is_philhealth' => true,
                'is_non_philhealth' => false,
                'is_member_dependent' => false,
                'is_indigent' => true,
                'billing_staff_name' => 'BILLING STAFF',
                'billing_discharge_staff_name' => 'BILLING STAFF',
                'billing_discharge_date' => '2026-12-08',
                'billing_discharge_time' => '13:24',
                'disposition' => 'HAMA',
                'status' => DischargeSlip::STATUS_DISCHARGED,
            ])
            ->assertCreated();

        $erSlip = DischargeSlip::where('slip_number', 'BCS-2026-00002')->firstOrFail();
        $this->assertSame(DischargeSlip::STATUS_DISCHARGED, $erSlip->status);
        $this->assertSame('BILLING STAFF', $erSlip->billing_discharge_staff_name);
        $this->assertSame('13:24', $erSlip->billing_discharge_time);

        // 5. Print Inertia page & reject duplicate active slip for the same encounter
        $this->actingAs($pilot)
            ->get("/discharge-slips/{$erSlip->id}/print?layout=2up")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/PrintDischargeSlip')
                ->where('layout', '2up')
                ->where('slip.slip_number', 'BCS-2026-00002')
            );

        $this->actingAs($pilot)
            ->postJson('/discharge-slips', [
                'hospital_number' => '131506',
                'enccode' => 'ER000000000131506',
                'patient_name' => 'JEE ANTONETTE B. JOSEPH',
                'ward_room' => 'EMERGENCY ROOM',
                'slip_date' => '2026-12-08',
                'is_philhealth' => true,
                'is_non_philhealth' => false,
                'billing_staff_name' => 'BILLING STAFF',
                'status' => DischargeSlip::STATUS_DISCHARGED,
            ])
            ->assertStatus(422);

        // 6. Void ER slip (and verify already-voided slip returns 422)
        $this->actingAs($pilot)
            ->patchJson("/discharge-slips/{$erSlip->id}/cancel", [
                'cancelled_reason' => 'Duplicate entry',
            ])
            ->assertOk();

        $this->assertSame(DischargeSlip::STATUS_CANCELLED, $erSlip->fresh()->status);

        // Once voided, a fresh slip for the same encounter can be issued
        $this->actingAs($pilot)
            ->postJson('/discharge-slips', [
                'hospital_number' => '131506',
                'enccode' => 'ER000000000131506',
                'patient_name' => 'JEE ANTONETTE B. JOSEPH',
                'ward_room' => 'EMERGENCY ROOM',
                'slip_date' => '2026-12-08',
                'is_philhealth' => true,
                'is_non_philhealth' => false,
                'billing_staff_name' => 'BILLING STAFF',
                'status' => DischargeSlip::STATUS_DISCHARGED,
            ])
            ->assertCreated();

        $this->actingAs($pilot)
            ->patchJson("/discharge-slips/{$erSlip->id}/cancel", [
                'cancelled_reason' => 'Second attempt',
            ])
            ->assertStatus(422);
    }

    public function test_quick_print_creates_or_reuses_slip_and_does_not_archive_clearance(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 14, 15, 0, 'Asia/Manila'));
        $this->setupMockIhomisSqlite();
        $pilot = $this->createBillingPilotUser();
        $ihomis = DB::connection('ihomis');

        // ER cleared patient
        $ihomis->table('hperson')->insert([
            'hpercode' => '000000000131590',
            'patlast' => 'TIMTIM',
            'patfirst' => 'BABY BOY',
        ]);
        $ihomis->table('henctr')->insert([
            'enccode' => 'ER/000000000131590/20261208',
            'hpercode' => '000000000131590',
            'toecode' => 'ER',
            'encdate' => '2026-12-08 09:00:00',
            'phicclaim' => 'Y',
        ]);
        $erTx = ClearanceTransaction::create([
            'enccode' => 'ER/000000000131590/20261208',
            'hospital_number' => '000000000131590',
            'patient_name' => 'TIMTIM, BABY BOY',
            'room_ward' => 'Emergency Room',
            'disposition' => 'Improved',
            'overall_status' => 'Cleared',
        ]);

        // Admitted cleared patient
        $ihomis->table('hperson')->insert([
            'hpercode' => '000000000131591',
            'patlast' => 'SANTOS',
            'patfirst' => 'MARIA',
        ]);
        $ihomis->table('henctr')->insert([
            'enccode' => 'ADM/000000000131591/20261208',
            'hpercode' => '000000000131591',
            'toecode' => 'ADM',
            'encdate' => '2026-12-06 08:00:00',
            'phicclaim' => 'N',
        ]);
        $ihomis->table('hadmlog')->insert([
            'enccode' => 'ADM/000000000131591/20261208',
            'hpercode' => '000000000131591',
            'admstat' => 'A',
            'admdate' => '2026-12-06 08:30:00',
        ]);
        $admTx = ClearanceTransaction::create([
            'enccode' => 'ADM/000000000131591/20261208',
            'hospital_number' => '000000000131591',
            'patient_name' => 'SANTOS, MARIA',
            'room_ward' => 'OB Ward',
            'disposition' => 'HAMA',
            'overall_status' => 'Cleared',
        ]);

        // Quick-print ER patient: auto-fills billing discharge date/time/staff and leaves clearance Cleared (not Archived)
        $this->actingAs($pilot)
            ->get('/discharge-slips/quick-print?enccode=' . urlencode($erTx->enccode) . '&hospital_number=' . urlencode($erTx->hospital_number) . '&autoprint=1')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/PrintDischargeSlip')
                ->where('slip.status', DischargeSlip::STATUS_DISCHARGED)
                ->where('slip.is_philhealth', true)
                ->where('slip.disposition', 'IMPROVED')
                ->where('slip.billing_staff_name', 'BILLING STAFF')
                ->where('slip.billing_discharge_staff_name', 'BILLING STAFF')
                ->where('slip.billing_discharge_date', '2026-12-08')
                ->where('slip.billing_discharge_time', '14:15')
            );

        $this->assertSame('Cleared', $erTx->fresh()->overall_status);

        // Second click reuses the same slip instead of creating a duplicate
        $this->actingAs($pilot)
            ->get('/discharge-slips/quick-print?enccode=' . urlencode($erTx->enccode) . '&hospital_number=' . urlencode($erTx->hospital_number))
            ->assertOk();
        $this->assertSame(1, DischargeSlip::where('enccode', $erTx->enccode)->count());

        // Quick-print Admitted patient: top-right filled, bottom-right left blank, clearance stays Cleared (not Archived)
        $this->actingAs($pilot)
            ->get('/discharge-slips/quick-print?enccode=' . urlencode($admTx->enccode) . '&hospital_number=' . urlencode($admTx->hospital_number))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/PrintDischargeSlip')
                ->where('slip.status', DischargeSlip::STATUS_DISCHARGED)
                ->where('slip.is_non_philhealth', true)
                ->where('slip.disposition', 'HAMA')
                ->where('slip.billing_staff_name', 'BILLING STAFF')
                ->where('slip.billing_discharge_staff_name', null)
                ->where('slip.billing_discharge_date', null)
                ->where('slip.billing_discharge_time', null)
            );

        $this->assertSame('Cleared', $admTx->fresh()->overall_status);

        // Quick-print promotes an existing draft slip to Discharged so it appears in Discharge Reports
        $draftForQuickPrint = DischargeSlip::create([
            'slip_number' => DischargeSlip::nextSlipNumber(),
            'hospital_number' => '000000000131599',
            'enccode' => 'ENC-DRAFT-QP',
            'patient_name' => 'DRAFT, QUICK PRINT',
            'ward_room' => 'OB Ward',
            'slip_date' => '2026-12-08',
            'is_philhealth' => true,
            'is_non_philhealth' => false,
            'billing_user_id' => $pilot->id,
            'billing_staff_name' => 'BILLING STAFF',
            'disposition' => 'IMPROVED',
            'status' => DischargeSlip::STATUS_DRAFT,
        ]);

        $this->actingAs($pilot)
            ->get('/discharge-slips/quick-print?enccode=ENC-DRAFT-QP&autoprint=1')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/PrintDischargeSlip')
                ->where('slip.id', $draftForQuickPrint->id)
                ->where('slip.status', DischargeSlip::STATUS_DISCHARGED)
            );

        $this->assertSame(DischargeSlip::STATUS_DISCHARGED, $draftForQuickPrint->fresh()->status);
        $this->assertNotNull($draftForQuickPrint->fresh()->billing_cleared_at);
    }

    public function test_slip_masterlist_period_filters_and_printable_report_for_today_7days_and_monthly(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 30, 0, 'Asia/Manila'));

        $billingUser = $this->createBillingPilotUser();

        $todaySlip = DischargeSlip::create([
            'slip_number' => 'F01-20261208-0001',
            'hospital_number' => '000000000100101',
            'enccode' => 'ENC-TODAY-1',
            'patient_name' => 'DELA CRUZ, JUAN M.',
            'ward_room' => 'ER',
            'slip_date' => '2026-12-08',
            'is_philhealth' => true,
            'is_non_philhealth' => false,
            'is_member_dependent' => true,
            'is_indigent' => false,
            'billing_user_id' => $billingUser->id,
            'billing_staff_name' => 'BILLING STAFF',
            'disposition' => 'IMPROVED',
            'status' => DischargeSlip::STATUS_PENDING_WARD,
        ]);

        // Draft and cancelled slips today should not be counted in printed reports
        DischargeSlip::create([
            'slip_number' => 'F01-20261208-0002',
            'hospital_number' => '000000000100102',
            'enccode' => 'ENC-TODAY-DRAFT',
            'patient_name' => 'DRAFT, PATIENT A.',
            'ward_room' => 'OB Ward',
            'slip_date' => '2026-12-08',
            'is_philhealth' => true,
            'is_non_philhealth' => false,
            'billing_user_id' => $billingUser->id,
            'billing_staff_name' => 'BILLING STAFF',
            'disposition' => 'IMPROVED',
            'status' => DischargeSlip::STATUS_DRAFT,
        ]);

        DischargeSlip::create([
            'slip_number' => 'F01-20261208-0003',
            'hospital_number' => '000000000100103',
            'enccode' => 'ENC-TODAY-VOID',
            'patient_name' => 'CANCELLED, PATIENT B.',
            'ward_room' => 'OB Ward',
            'slip_date' => '2026-12-08',
            'is_philhealth' => false,
            'is_non_philhealth' => true,
            'billing_user_id' => $billingUser->id,
            'billing_staff_name' => 'BILLING STAFF',
            'disposition' => 'HAMA',
            'status' => DischargeSlip::STATUS_CANCELLED,
        ]);

        $weekSlip = DischargeSlip::create([
            'slip_number' => 'F01-20261204-0001',
            'hospital_number' => '000000000100104',
            'enccode' => 'ENC-WEEK-1',
            'patient_name' => 'REYES, MARIA L.',
            'ward_room' => 'PEDIA WARD / WARD / BED 16',
            'slip_date' => '2026-12-04',
            'is_philhealth' => false,
            'is_non_philhealth' => true,
            'is_member_dependent' => false,
            'is_indigent' => false,
            'billing_user_id' => $billingUser->id,
            'billing_staff_name' => 'BILLING STAFF',
            'disposition' => 'HAMA',
            'status' => DischargeSlip::STATUS_DISCHARGED,
        ]);

        $weekSlipBed3 = DischargeSlip::create([
            'slip_number' => 'F01-20261204-0002',
            'hospital_number' => '000000000100106',
            'enccode' => 'ENC-WEEK-2',
            'patient_name' => 'GARCIA, LIZA M.',
            'ward_room' => 'PEDIA WARD / WARD / BED 3',
            'slip_date' => '2026-12-04',
            'is_philhealth' => true,
            'is_non_philhealth' => false,
            'is_member_dependent' => true,
            'is_indigent' => false,
            'billing_user_id' => $billingUser->id,
            'billing_staff_name' => 'BILLING STAFF',
            'disposition' => 'IMPROVED',
            'status' => DischargeSlip::STATUS_DISCHARGED,
        ]);

        $novSlip = DischargeSlip::create([
            'slip_number' => 'F01-20261126-0001',
            'hospital_number' => '000000000100105',
            'enccode' => 'ENC-NOV-1',
            'patient_name' => 'SANTOS, PEDRO C.',
            'ward_room' => 'Surgical Ward',
            'slip_date' => '2026-11-26',
            'is_philhealth' => true,
            'is_non_philhealth' => false,
            'is_member_dependent' => false,
            'is_indigent' => true,
            'billing_user_id' => $billingUser->id,
            'billing_staff_name' => 'BILLING STAFF',
            'disposition' => 'TRANSFERRED',
            'status' => DischargeSlip::STATUS_DISCHARGED,
        ]);

        // Masterlist index filtering by period & pagination metadata
        $this->actingAs($billingUser)
            ->getJson('/discharge-slips?period=today&per_page=25')
            ->assertOk()
            ->assertJsonCount(3, 'slips')
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('pagination.per_page', 25)
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonPath('pagination.last_page', 1);

        $this->actingAs($billingUser)
            ->getJson('/discharge-slips?period=7days')
            ->assertOk()
            ->assertJsonCount(5, 'slips');

        $this->actingAs($billingUser)
            ->getJson('/discharge-slips?period=7days&ward=' . urlencode('PEDIA WARD'))
            ->assertOk()
            ->assertJsonCount(2, 'slips')
            ->assertJsonFragment(['wards' => ['ER', 'OB Ward', 'PEDIA WARD', 'Surgical Ward']]);

        $this->actingAs($billingUser)
            ->getJson('/discharge-slips?period=monthly&month=2026-11')
            ->assertOk()
            ->assertJsonCount(1, 'slips')
            ->assertJsonPath('slips.0.id', $novSlip->id);

        // Printable report excludes drafts and cancelled slips
        $this->actingAs($billingUser)
            ->get('/discharge-slips/report?period=today')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/PrintDischargeReport')
                ->has('slips', 1)
                ->where('slips.0.id', $todaySlip->id)
                ->where('meta.period', 'today')
                ->where('meta.summary.total', 1)
                ->where('meta.summary.philhealth', 1)
                ->where('meta.summary.er_count', 1)
            );

        $this->actingAs($billingUser)
            ->get('/discharge-slips/report?period=7days')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/PrintDischargeReport')
                ->has('slips', 3)
                ->where('slips.0.id', $todaySlip->id)
                ->where('slips.1.id', $weekSlipBed3->id)
                ->where('slips.2.id', $weekSlip->id)
                ->where('meta.period', '7days')
                ->where('meta.summary.total', 3)
                ->where('meta.summary.philhealth', 2)
                ->where('meta.summary.non_philhealth', 1)
            );

        $this->actingAs($billingUser)
            ->get('/discharge-slips/report?period=7days&ward=' . urlencode('PEDIA WARD'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/PrintDischargeReport')
                ->has('slips', 2)
                ->where('meta.ward', 'PEDIA WARD')
                ->where('meta.summary.total', 2)
            );

        $this->actingAs($billingUser)
            ->get('/discharge-slips/report?period=monthly&month=2026-11')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/PrintDischargeReport')
                ->has('slips', 1)
                ->where('slips.0.id', $novSlip->id)
                ->where('meta.period', 'monthly')
                ->where('meta.month', '2026-11')
                ->where('meta.summary.total', 1)
                ->where('meta.summary.indigent', 1)
                ->where('meta.summary.dispositions.TRANSFERRED', 1)
            );
    }

    public function test_ict_admin_can_delete_wrong_discharge_slip_entry_and_non_admins_cannot(): void
    {
        $billingUser = $this->createBillingPilotUser();
        $billingHead = User::factory()->create([
            'name' => 'Head of Billing',
            'email' => 'headofbilling2@gmail.com',
            'department' => 'Head of Billing & Claims',
        ]);
        $ictAdmin = User::factory()->create([
            'name' => 'ICT Admin',
            'email' => 'ict2@gmail.com',
            'department' => 'ICT / Admin',
        ]);

        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-DEL-1',
            'hospital_number' => '000000000100999',
            'patient_name' => 'WRONG, ENTRY PATIENT',
            'room_ward' => 'Medical Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Cleared',
            'encoded_by' => 'Ward Nurse',
        ]);

        $slip = DischargeSlip::create([
            'slip_number' => 'F01-20261208-0099',
            'hospital_number' => $tx->hospital_number,
            'enccode' => $tx->enccode,
            'patient_name' => $tx->patient_name,
            'ward_room' => $tx->room_ward,
            'slip_date' => '2026-12-08',
            'is_philhealth' => true,
            'is_non_philhealth' => false,
            'billing_user_id' => $billingUser->id,
            'billing_staff_name' => 'BILLING STAFF',
            'disposition' => 'IMPROVED',
            'status' => DischargeSlip::STATUS_DISCHARGED,
        ]);

        $slip->logs()->create([
            'user_id' => $billingUser->id,
            'action' => 'issued',
            'payload' => ['source' => 'test'],
            'created_at' => now(),
        ]);

        // Billing Staff and Head of Billing cannot permanently delete discharge slip entries
        $this->actingAs($billingUser)
            ->deleteJson("/discharge-slips/{$slip->id}")
            ->assertForbidden();

        $this->actingAs($billingHead)
            ->deleteJson("/discharge-slips/{$slip->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('discharge_slips', ['id' => $slip->id]);

        // ICT / Admin can permanently delete the wrong entry without altering ClearanceTransaction
        $this->actingAs($ictAdmin)
            ->deleteJson("/discharge-slips/{$slip->id}")
            ->assertOk()
            ->assertJsonFragment([
                'message' => "Discharge Slip {$slip->slip_number} for {$slip->patient_name} deleted.",
            ]);

        $this->assertDatabaseMissing('discharge_slips', ['id' => $slip->id]);
        $this->assertDatabaseMissing('discharge_slip_logs', ['discharge_slip_id' => $slip->id]);
        $this->assertSame('Cleared', $tx->fresh()->overall_status);
    }

    public function test_cadaver_release_slip_f02_lifecycle_quick_print_and_filtering(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 9, 0, 0, 'Asia/Manila'));

        $billingUser = $this->createBillingPilotUser();

        // Issue F02 Cadaver Release slip directly (does not require PhilHealth checkboxes)
        $res = $this->actingAs($billingUser)
            ->postJson('/discharge-slips', [
                'form_type' => DischargeSlip::FORM_CADAVER,
                'hospital_number' => '131999',
                'enccode' => 'ENC-CAD-1',
                'patient_name' => 'DELA CRUZ, ROBERTO A.',
                'ward_room' => 'MEDICAL WARD / ROOM 2 / BED 1',
                'slip_date' => '2026-12-10',
                'billing_staff_name' => 'BILLING STAFF',
                'status' => DischargeSlip::STATUS_DISCHARGED,
            ])
            ->assertCreated();

        $cadaverSlip = DischargeSlip::firstOrFail();
        $this->assertSame('BCS-F02-2026-00001', $cadaverSlip->slip_number);
        $this->assertSame(DischargeSlip::FORM_CADAVER, $cadaverSlip->form_type);
        $this->assertSame('DIED', $cadaverSlip->disposition);
        $this->assertSame(DischargeSlip::STATUS_DISCHARGED, $cadaverSlip->status);

        // Quick-print F02 for a deceased ClearanceTransaction patient creates F02 without overwriting F01
        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-DIED-QP',
            'hospital_number' => '000000000132001',
            'patient_name' => 'REYES, ANTONIO B.',
            'room_ward' => 'ICU',
            'disposition' => 'Died',
            'overall_status' => 'Cleared',
            'encoded_by' => 'ICU Nurse',
        ]);

        $this->actingAs($billingUser)
            ->get('/discharge-slips/quick-print?enccode=ENC-DIED-QP&hospital_number=000000000132001&form_type=F02&autoprint=1')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/PrintDischargeSlip')
                ->where('slip.form_type', DischargeSlip::FORM_CADAVER)
                ->where('slip.disposition', 'DIED')
                ->where('slip.status', DischargeSlip::STATUS_DISCHARGED)
                ->where('slip.billing_discharge_date', null)
            );

        // Also issuing an F01 for the same enccode is tracked separately under F01
        DischargeSlip::create([
            'slip_number' => DischargeSlip::nextSlipNumber(DischargeSlip::FORM_DISCHARGE),
            'form_type' => DischargeSlip::FORM_DISCHARGE,
            'hospital_number' => $tx->hospital_number,
            'enccode' => $tx->enccode,
            'patient_name' => $tx->patient_name,
            'ward_room' => $tx->room_ward,
            'slip_date' => '2026-12-10',
            'is_philhealth' => true,
            'is_non_philhealth' => false,
            'billing_user_id' => $billingUser->id,
            'billing_staff_name' => 'BILLING STAFF',
            'disposition' => 'DIED',
            'status' => DischargeSlip::STATUS_DISCHARGED,
        ]);

        // Filter Masterlist and Report by form_type=F02 vs all
        $this->actingAs($billingUser)
            ->getJson('/discharge-slips?form_type=F02')
            ->assertOk()
            ->assertJsonCount(2, 'slips');

        $this->actingAs($billingUser)
            ->get('/discharge-slips/report?period=today')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/PrintDischargeReport')
                ->has('slips', 3)
                ->where('meta.summary.total', 3)
                ->where('meta.summary.f01_count', 1)
                ->where('meta.summary.f02_count', 2)
            );

        $this->actingAs($billingUser)
            ->get('/discharge-slips/report?period=today&form_type=F02')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/PrintDischargeReport')
                ->has('slips', 2)
                ->where('meta.form_type', 'F02')
                ->where('meta.summary.total', 2)
            );
    }
}
