<?php

namespace Tests\Feature;

use App\Models\ClearanceTransaction;
use App\Models\DischargeSlip;
use App\Models\Holiday;
use App\Models\User;
use App\Services\IctDemoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class IctDemoModeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        DB::purge(IctDemoService::CONNECTION_NAME);
        File::deleteDirectory(storage_path('framework/testing/ict-demo'));

        parent::tearDown();
    }

    public function test_non_admin_users_cannot_toggle_or_use_ict_demo_mode(): void
    {
        $supervisor = User::factory()->create(['department' => 'Supervisor']);
        $billing = User::factory()->create(['department' => 'Billing & Claims']);
        $ward = User::factory()->create(['department' => 'Emergency Room']);

        foreach ([$supervisor, $billing, $ward] as $user) {
            $this->actingAs($user)->post('/admin/demo/enable')->assertForbidden();
            $this->actingAs($user)->post('/admin/demo/disable')->assertForbidden();
            $this->actingAs($user)->post('/admin/demo/reset')->assertForbidden();
        }

        // Even if session flag were forged, non-admin users never enter demo mode
        ClearanceTransaction::create([
            'enccode' => 'LIVE-SUP-001',
            'hospital_number' => '000000111111',
            'patient_name' => 'LIVE PATIENT, REAL',
            'room_ward' => 'Emergency Room',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
        ]);

        $this->actingAs($supervisor)
            ->withSession([IctDemoService::SESSION_KEY => true])
            ->get('/supervisor')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('ictDemo.eligible', false)
                ->where('ictDemo.active', false)
                ->has('transactions', 1)
                ->where('transactions.0.enccode', 'LIVE-SUP-001')
            );
    }

    public function test_ict_demo_mode_isolates_admin_supervisor_discharge_slips_and_tv_queue_from_live_data(): void
    {
        $admin = User::factory()->create(['department' => 'ICT / Admin', 'name' => 'ICT Admin']);
        $liveStaff = User::factory()->create(['department' => 'Pharmacy', 'name' => 'Live Pharmacist']);

        $liveTx = ClearanceTransaction::create([
            'enccode' => 'LIVE-ER-001',
            'hospital_number' => '000000123456',
            'patient_name' => 'LIVE HOSPITAL PATIENT',
            'room_ward' => 'Emergency Room',
            'disposition' => 'Improved',
            'overall_status' => 'Cleared',
            'cleared_at' => now(),
        ]);

        $liveHoliday = Holiday::create([
            'holiday_date' => '2026-06-12',
            'name' => 'Live Independence Day',
            'created_by' => $admin->name,
        ]);

        $liveSlip = DischargeSlip::create([
            'slip_number' => 'BCS-2026-00001',
            'form_type' => DischargeSlip::FORM_DISCHARGE,
            'hospital_number' => '000000123456',
            'enccode' => 'LIVE-ER-001',
            'patient_name' => 'LIVE HOSPITAL PATIENT',
            'ward_room' => 'EMERGENCY ROOM',
            'slip_date' => '2026-06-12',
            'billing_user_id' => $admin->id,
            'billing_staff_name' => 'LIVE BILLING',
            'disposition' => 'IMPROVED',
            'status' => DischargeSlip::STATUS_DISCHARGED,
            'ihomis_source' => 'clearance',
        ]);

        // Enable Demo Mode
        $this->actingAs($admin)->post('/admin/demo/enable')->assertRedirect();

        // Admin page serves isolated demo records and mock iHOMIS wards
        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Index')
                ->where('ictDemo.eligible', true)
                ->where('ictDemo.active', true)
                ->where('ictDemo.version', 1)
                ->where('transactions', fn ($txs) => collect($txs)->contains('enccode', 'DEMO-ER-2026-0001')
                    && ! collect($txs)->contains('enccode', 'LIVE-ER-001'))
                ->where('ihomisWards', fn ($wards) => collect($wards)->contains('wardcode', 'ER'))
            );

        // Analytics returns demo turnaround stats
        $this->actingAs($admin)
            ->getJson('/admin/analytics')
            ->assertOk()
            ->assertJsonStructure(['Pharmacy', 'Laboratory', 'Radiology']);

        // Supervisor View also stays inside isolated demo DB
        $this->actingAs($admin)
            ->get('/supervisor')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('ictDemo.active', true)
                ->where('transactions', fn ($txs) => collect($txs)->contains('enccode', 'DEMO-ER-2026-0001')
                    && ! collect($txs)->contains('enccode', 'LIVE-ER-001'))
            );

        // Discharge Slips & iHOMIS lookup endpoints stay inside isolated demo DB
        $this->actingAs($admin)
            ->getJson('/discharge-slips')
            ->assertOk()
            ->assertJsonMissing(['enccode' => 'LIVE-ER-001'])
            ->assertJsonFragment(['enccode' => 'DEMO-ER-2026-0003']);

        $this->actingAs($admin)
            ->getJson('/discharge-slips/quick-picks')
            ->assertOk()
            ->assertJsonMissing(['enccode' => 'LIVE-ER-001'])
            ->assertJsonFragment(['enccode' => 'DEMO-ER-2026-0003']);

        $this->actingAs($admin)
            ->getJson('/discharge-slips/lookup?query=000000900001003')
            ->assertOk()
            ->assertJsonFragment(['hospital_number' => '000000900001003']);

        // Mutate demo records (delete transaction, add user, delete holiday, create slip)
        $demoTxId = IctDemoService::runWithDemoConnection(
            $admin,
            fn () => ClearanceTransaction::where('enccode', 'DEMO-ER-2026-0001')->value('id')
        );

        $this->actingAs($admin)->post("/admin/transactions/{$demoTxId}/clear-all")->assertRedirect();
        $this->actingAs($admin)->delete("/admin/transactions/{$demoTxId}")->assertRedirect();
        $this->actingAs($admin)->post('/admin/users', [
            'name' => 'Demo Temp User',
            'email' => 'temp.demo@rmph.local',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'department' => 'Pharmacy',
        ])->assertRedirect();

        // Admin cannot delete their active demo session account
        $this->actingAs($admin)
            ->delete("/admin/users/{$admin->id}")
            ->assertSessionHasErrors('user');

        // Public /tv-queue never exposes demo transactions even while ICT demo mode is active
        $this->get('/tv-queue')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patients', fn ($patients) => collect($patients)->contains('enccode', 'LIVE-ER-001')
                    && ! collect($patients)->contains('enccode', 'DEMO-ER-2026-0003'))
            );

        // Reset restores deleted demo record and increments version
        $this->actingAs($admin)->post('/admin/demo/reset')->assertRedirect();

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('ictDemo.active', true)
                ->where('ictDemo.version', 2)
                ->where('transactions', fn ($txs) => collect($txs)->contains('enccode', 'DEMO-ER-2026-0001'))
                ->where('staff', fn ($users) => ! collect($users)->contains('email', 'temp.demo@rmph.local'))
            );

        // Exit demo mode and verify live database was completely untouched
        $this->actingAs($admin)->post('/admin/demo/disable')->assertRedirect();

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('ictDemo.active', false)
                ->where('transactions', fn ($txs) => collect($txs)->contains('enccode', 'LIVE-ER-001')
                    && ! collect($txs)->contains('enccode', 'DEMO-ER-2026-0001'))
            );

        $this->assertDatabaseHas('clearance_transactions', ['id' => $liveTx->id, 'overall_status' => 'Cleared']);
        $this->assertDatabaseHas('holidays', ['id' => $liveHoliday->id, 'name' => 'Live Independence Day']);
        $this->assertDatabaseHas('discharge_slips', ['id' => $liveSlip->id, 'slip_number' => 'BCS-2026-00001']);
        $this->assertDatabaseHas('users', ['id' => $liveStaff->id, 'name' => 'Live Pharmacist']);
        $this->assertDatabaseMissing('users', ['email' => 'temp.demo@rmph.local']);
    }

    public function test_ict_demo_ward_routing_and_f07_printing_stay_isolated_from_live_data(): void
    {
        $admin = User::factory()->create(['department' => 'ICT / Admin', 'name' => 'ICT Admin']);
        $wardUser = User::factory()->create(['department' => 'Emergency Room', 'name' => 'ER Nurse']);

        $this->actingAs($wardUser)->get('/admin/demo/route-patient')->assertForbidden();
        $this->actingAs($wardUser)->post('/admin/demo/ward', ['ward' => 'Surgical Ward'])->assertForbidden();

        // Visiting demo route-patient while demo mode is off redirects back to /admin
        $this->actingAs($admin)->get('/admin/demo/route-patient')->assertRedirect('/admin');

        // Enable demo mode
        $this->actingAs($admin)->post('/admin/demo/enable')->assertRedirect();

        // Open demo ward routing page and search unrouted demo ER patient
        $this->actingAs($admin)
            ->get('/admin/demo/route-patient?search=000000900001010')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Ward')
                ->where('ictDemo.active', true)
                ->where('demoWard', 'Emergency Room')
                ->where('patient.enccode', 'DEMO-ER-2026-0010')
                ->where('patient.is_philhealth', null)
                ->where('patient.is_routed', false)
                ->has('admittedPatients', 0)
            );

        // Route the demo ER patient via POST /transactions
        $this->actingAs($admin)
            ->post('/transactions', [
                'enccode' => 'DEMO-ER-2026-0010',
                'hospital_number' => '000000900001010',
                'patient_name' => 'RAMOS, PEDRO A. [DEMO]',
                'arrival_datetime' => now('Asia/Manila')->subHours(2)->format('Y-m-d\TH:i'),
                'disposition' => 'Improved',
                'room_ward' => 'Emergency Room',
                'is_oecb' => true,
                'has_oxygen' => false,
            ])
            ->assertRedirect();

        // Verify routed in demo DB and NEVER written to live DB
        $this->assertDatabaseMissing('clearance_transactions', ['enccode' => 'DEMO-ER-2026-0010']);
        $demoTx = IctDemoService::runWithDemoConnection(
            $admin,
            fn () => ClearanceTransaction::where('enccode', 'DEMO-ER-2026-0010')->first()
        );
        $this->assertNotNull($demoTx);
        $this->assertSame('Emergency Room', $demoTx->room_ward);

        // Print F07 from demo DB (ER has no PhilHealth status on F07)
        $this->actingAs($admin)
            ->get('/print-clearance/document?enccode=DEMO-ER-2026-0010')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Clearance/PrintF07')
                ->where('transaction.enccode', 'DEMO-ER-2026-0010')
                ->where('isPhilHealth', null)
            );

        // Switch simulated ward to Surgical Ward and route a surgical demo patient
        $this->actingAs($admin)
            ->post('/admin/demo/ward', ['ward' => 'Surgical Ward'])
            ->assertRedirect('/admin/demo/route-patient');

        $this->actingAs($admin)
            ->get('/admin/demo/route-patient?search=000000900001011')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('demoWard', 'Surgical Ward')
                ->where('patient.enccode', 'DEMO-SUR-2026-0011')
                ->where('patient.is_philhealth', false)
                ->where('activeQueue.0.enccode', 'DEMO-SUR-2026-0002')
                ->where('activeQueue.0.is_philhealth', true)
                ->has('admittedPatients', 3)
                ->where('admittedPatients', fn ($list) => collect($list)->contains('enccode', 'DEMO-SUR-2026-0011')
                    && collect($list)->contains('enccode', 'DEMO-SUR-2026-0019')
                    && collect($list)->contains('enccode', 'DEMO-SUR-2026-0002')
                    && collect($list)->where('is_philhealth', true)->count() === 2
                    && collect($list)->where('is_philhealth', false)->count() === 1
                    && collect($list)->where('has_mgh', true)->count() === 2)
            );

        $this->actingAs($admin)
            ->post('/transactions', [
                'enccode' => 'DEMO-SUR-2026-0011',
                'hospital_number' => '000000900001011',
                'patient_name' => 'GARCIA, LOURDES B. [DEMO]',
                'arrival_datetime' => now('Asia/Manila')->subDays(2)->format('Y-m-d'),
                'disposition' => 'Improved',
                'room_ward' => 'Surgical Ward',
                'requires_or' => true,
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('clearance_transactions', ['enccode' => 'DEMO-SUR-2026-0011']);
        $demoSurgical = IctDemoService::runWithDemoConnection(
            $admin,
            fn () => ClearanceTransaction::where('enccode', 'DEMO-SUR-2026-0011')->first()
        );
        $this->assertNotNull($demoSurgical);
        $this->assertSame('Surgical Ward', $demoSurgical->room_ward);
        $this->assertTrue($demoSurgical->requires_or);

        // Print F07 for admitted demo patients (PhilHealth & Non-PhilHealth)
        $this->actingAs($admin)
            ->get('/print-clearance/document?enccode=DEMO-SUR-2026-0002')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Clearance/PrintF07')
                ->where('isPhilHealth', true)
            );

        $this->actingAs($admin)
            ->get('/print-clearance/document?enccode=DEMO-SUR-2026-0011')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Clearance/PrintF07')
                ->where('isPhilHealth', false)
            );

        // Switch simulated ward to NICU and verify incoming pending baby clearance is available
        $this->actingAs($admin)
            ->post('/admin/demo/ward', ['ward' => 'NICU'])
            ->assertRedirect('/admin/demo/route-patient');

        $this->actingAs($admin)
            ->get('/admin/demo/route-patient?search=000000900001017')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('demoWard', 'NICU')
                ->where('patient.enccode', 'DEMO-NICU-2026-0017')
                ->where('patient.is_philhealth', true)
                ->has('admittedPatients', 1)
                ->where('admittedPatients.0.enccode', 'DEMO-NICU-2026-0017')
                ->has('incomingClearancePending', 1)
                ->where('incomingClearancePending.0.enccode', 'DEMO-OB-2026-0007')
            );

        // Switch simulated ward to HDU and verify Outpatient routing + HDU clearances
        $this->actingAs($admin)
            ->post('/admin/demo/ward', ['ward' => 'HDU'])
            ->assertRedirect('/admin/demo/route-patient');

        $this->actingAs($admin)
            ->get('/admin/demo/route-patient?search=000000900001018')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('demoWard', 'HDU')
                ->where('routingTargetWard', 'Outpatient')
                ->where('patient.enccode', 'DEMO-OPD-2026-0018')
                ->where('patient.is_philhealth', null)
                ->has('admittedPatients', 0)
                ->has('incomingClearancePending', 1)
                ->where('incomingClearancePending.0.enccode', 'DEMO-OPD-2026-0008')
            );

        $this->actingAs($admin)
            ->post('/transactions', [
                'enccode' => 'DEMO-OPD-2026-0018',
                'hospital_number' => '000000900001018',
                'patient_name' => 'CASTRO, TERESA F. [DEMO]',
                'arrival_datetime' => now('Asia/Manila')->format('Y-m-d'),
                'disposition' => 'Improved',
            ])
            ->assertRedirect();

        $demoHduTx = IctDemoService::runWithDemoConnection(
            $admin,
            fn () => ClearanceTransaction::where('enccode', 'DEMO-OPD-2026-0018')->first()
        );
        $this->assertNotNull($demoHduTx);
        $this->assertSame('Outpatient', $demoHduTx->room_ward);

        $this->actingAs($admin)
            ->post('/clearance', [
                'enccode' => 'DEMO-OPD-2026-0008',
                'department' => 'HDU',
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->get('/admin/demo/route-patient')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('demoWard', 'HDU')
                ->where('incomingClearanceHistory.0.enccode', 'DEMO-OPD-2026-0008')
            );

        // Print F07 for Outpatient/HDU stays null
        $this->actingAs($admin)
            ->get('/print-clearance/document?enccode=DEMO-OPD-2026-0018')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Clearance/PrintF07')
                ->where('isPhilHealth', null)
            );
    }
}
