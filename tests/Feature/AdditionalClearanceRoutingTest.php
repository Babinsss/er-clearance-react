<?php

namespace Tests\Feature;

use App\Http\Controllers\BillingController;
use App\Http\Controllers\ClearanceController;
use App\Models\ClearanceLog;
use App\Models\ClearanceTransaction;
use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdditionalClearanceRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_required_departments_include_optional_or_and_nicu_toggles(): void
    {
        $obDefault = BillingController::getRequiredDepartmentsForWard('OB Ward');
        $this->assertEquals([
            'Pharmacy',
            'Laboratory',
            'Radiology',
            'Cardio Pulmo',
            'CSR',
            'Credit and Collection',
            'LR/DR',
        ], $obDefault);

        $obWithAllToggles = BillingController::getRequiredDepartmentsForWard('OB Ward', true, true, true);
        $this->assertEquals([
            'Pharmacy',
            'Laboratory',
            'Radiology',
            'Cardio Pulmo',
            'CSR',
            'Credit and Collection',
            'LR/DR',
            'OR',
            'NICU',
            'HDU',
        ], $obWithAllToggles);

        $erWithToggles = BillingController::getRequiredDepartmentsForWard('Emergency Room', true, true, true);
        $this->assertEquals([
            'Pharmacy',
            'Laboratory',
            'Radiology',
            'Cardio Pulmo',
            'CSR',
        ], $erWithToggles);

        $outpatientWithToggles = BillingController::getRequiredDepartmentsForWard('Outpatient', true, true, true);
        $this->assertEquals([
            'Pharmacy',
            'Laboratory',
            'Radiology',
            'Cardio Pulmo',
            'CSR',
            'HDU',
        ], $outpatientWithToggles);

        $nicuWard = BillingController::getRequiredDepartmentsForWard('NICU', true, true, true);
        $this->assertContains('NICU', $nicuWard);
        $this->assertContains('OR', $nicuWard);
        $this->assertContains('HDU', $nicuWard);

        $icuWard = BillingController::getRequiredDepartmentsForWard('ICU', false, false, true);
        $this->assertContains('HDU', $icuWard);
    }

    public function test_er_and_outpatient_ignore_optional_or_and_nicu_toggles_on_routing(): void
    {
        $erUser = User::factory()->create(['department' => 'Emergency Room']);
        $this->actingAs($erUser)
            ->post('/transactions', [
                'enccode' => 'ENC-ER-001',
                'hospital_number' => '000000888001',
                'patient_name' => 'ER, PATIENT',
                'disposition' => 'Improved',
                'requires_or' => true,
                'requires_nicu' => true,
                'requires_hdu' => true,
            ])
            ->assertRedirect();

        $erTx = ClearanceTransaction::where('enccode', 'ENC-ER-001')->firstOrFail();
        $this->assertFalse($erTx->requires_or);
        $this->assertFalse($erTx->requires_nicu);
        $this->assertFalse($erTx->requires_hdu);

        $opdUser = User::factory()->create(['department' => 'Outpatient']);
        $this->actingAs($opdUser)
            ->post('/transactions', [
                'enccode' => 'ENC-OPD-001',
                'hospital_number' => '000000888002',
                'patient_name' => 'OPD, PATIENT',
                'disposition' => 'Improved',
                'requires_or' => true,
                'requires_nicu' => true,
                'requires_hdu' => true,
            ])
            ->assertRedirect();

        $opdTx = ClearanceTransaction::where('enccode', 'ENC-OPD-001')->firstOrFail();
        $this->assertFalse($opdTx->requires_or);
        $this->assertFalse($opdTx->requires_nicu);
        $this->assertFalse($opdTx->requires_hdu);
    }

    public function test_ob_ward_can_route_with_or_and_nicu_toggles_and_clearance_waits_for_both(): void
    {
        $obUser = User::factory()->create(['department' => 'OB Ward']);

        $this->actingAs($obUser)
            ->post('/transactions', [
                'enccode' => 'ENC-OB-001',
                'hospital_number' => '000000999001',
                'patient_name' => 'DELA CRUZ, BABY',
                'disposition' => 'Improved',
                'requires_or' => true,
                'requires_nicu' => true,
            ])
            ->assertRedirect();

        $tx = ClearanceTransaction::where('enccode', 'ENC-OB-001')->firstOrFail();
        $this->assertTrue($tx->requires_or);
        $this->assertTrue($tx->requires_nicu);
        $this->assertSame('Routing in Progress', $tx->overall_status);

        // Clear base + Credit and Collection + LR/DR (still missing OR and NICU)
        foreach (['Pharmacy', 'Laboratory', 'Radiology', 'Cardio Pulmo', 'CSR', 'Credit and Collection', 'LR/DR'] as $dept) {
            ClearanceLog::create([
                'enccode' => 'ENC-OB-001',
                'department' => $dept,
                'user_id' => $obUser->id,
            ]);
        }

        ClearanceController::recalculateStatus('ENC-OB-001');
        $this->assertSame('Routing in Progress', $tx->fresh()->overall_status);

        // Clear OR (still missing NICU)
        $orUser = User::factory()->create(['department' => 'OR']);
        $this->actingAs($orUser)
            ->post('/clearance', ['enccode' => 'ENC-OB-001', 'department' => 'OR'])
            ->assertRedirect();
        $this->assertSame('Routing in Progress', $tx->fresh()->overall_status);

        // Clear NICU -> overall_status becomes Cleared
        $nicuUser = User::factory()->create(['department' => 'NICU']);
        $this->actingAs($nicuUser)
            ->post('/clearance', ['enccode' => 'ENC-OB-001', 'department' => 'NICU'])
            ->assertRedirect();
        $this->assertSame('Cleared', $tx->fresh()->overall_status);
    }

    public function test_or_queue_includes_patients_with_requires_or_from_any_ward(): void
    {
        Department::create(['name' => 'OR', 'category' => 'Cost Center']);
        $orUser = User::factory()->create(['department' => 'OR']);

        ClearanceTransaction::create([
            'enccode' => 'ENC-OB-OR',
            'hospital_number' => '000000100001',
            'patient_name' => 'MOTHER, WITH OR',
            'room_ward' => 'OB Ward',
            'overall_status' => 'Routing in Progress',
            'requires_or' => true,
            'requires_nicu' => false,
        ]);

        ClearanceTransaction::create([
            'enccode' => 'ENC-OB-NO-OR',
            'hospital_number' => '000000100002',
            'patient_name' => 'MOTHER, WITHOUT OR',
            'room_ward' => 'OB Ward',
            'overall_status' => 'Routing in Progress',
            'requires_or' => false,
            'requires_nicu' => false,
        ]);

        $this->actingAs($orUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/CostCenter')
                ->has('pendingPatients', 1)
                ->where('pendingPatients.0.enccode', 'ENC-OB-OR')
            );
    }

    public function test_nicu_ward_receives_and_clears_incoming_baby_clearances(): void
    {
        Department::create(['name' => 'NICU', 'category' => 'Ward']);
        $nicuUser = User::factory()->create(['department' => 'NICU']);

        ClearanceTransaction::create([
            'enccode' => 'ENC-BABY-01',
            'hospital_number' => '000000200001',
            'patient_name' => 'REYES, BABY',
            'room_ward' => 'OB Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
            'requires_or' => false,
            'requires_nicu' => true,
        ]);

        $this->actingAs($nicuUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Ward')
                ->has('incomingNicuPending', 1)
                ->where('incomingNicuPending.0.enccode', 'ENC-BABY-01')
                ->has('incomingNicuHistory', 0)
            );

        $this->actingAs($nicuUser)
            ->post('/clearance', ['enccode' => 'ENC-BABY-01', 'department' => 'NICU'])
            ->assertRedirect();

        $this->actingAs($nicuUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Ward')
                ->has('incomingNicuPending', 0)
                ->has('incomingNicuHistory', 1)
                ->where('incomingNicuHistory.0.enccode', 'ENC-BABY-01')
            );
    }

    public function test_supervisor_can_toggle_requires_or_and_requires_nicu_on_existing_transaction(): void
    {
        $supervisor = User::factory()->create(['department' => 'Supervisor']);

        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-SUP-01',
            'hospital_number' => '000000300001',
            'patient_name' => 'SANTOS, MARIA',
            'room_ward' => 'OB Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Cleared',
            'requires_or' => false,
            'requires_nicu' => false,
        ]);

        foreach (['Pharmacy', 'Laboratory', 'Radiology', 'Cardio Pulmo', 'CSR', 'Credit and Collection', 'LR/DR'] as $dept) {
            ClearanceLog::create([
                'enccode' => 'ENC-SUP-01',
                'department' => $dept,
                'user_id' => $supervisor->id,
            ]);
        }

        $this->actingAs($supervisor)
            ->put("/supervisor/transactions/{$tx->id}", [
                'hospital_number' => $tx->hospital_number,
                'patient_name' => $tx->patient_name,
                'room_ward' => $tx->room_ward,
                'disposition' => $tx->disposition,
                'overall_status' => 'Routing in Progress',
                'requires_or' => true,
                'requires_nicu' => true,
                'requires_hdu' => true,
            ])
            ->assertRedirect();

        $updated = $tx->fresh();
        $this->assertTrue($updated->requires_or);
        $this->assertTrue($updated->requires_nicu);
        $this->assertTrue($updated->requires_hdu);
        $this->assertSame('Routing in Progress', $updated->overall_status);
    }

    public function test_admitted_ward_can_route_with_hdu_toggle_and_hdu_queue_includes_and_clears_it(): void
    {
        Department::create(['name' => 'HDU', 'category' => 'Cost Center']);
        $wardUser = User::factory()->create(['department' => 'Male Medical Ward']);
        $hduUser = User::factory()->create(['department' => 'HDU']);

        $this->actingAs($wardUser)
            ->post('/transactions', [
                'enccode' => 'ENC-MED-HDU-01',
                'hospital_number' => '000000777001',
                'patient_name' => 'CRUZ, MARIO',
                'disposition' => 'Improved',
                'requires_hdu' => true,
            ])
            ->assertRedirect();

        $tx = ClearanceTransaction::where('enccode', 'ENC-MED-HDU-01')->firstOrFail();
        $this->assertTrue($tx->requires_hdu);
        $this->assertSame('Routing in Progress', $tx->overall_status);

        ClearanceTransaction::create([
            'enccode' => 'ENC-MED-NO-HDU',
            'hospital_number' => '000000777002',
            'patient_name' => 'CRUZ, NO HDU',
            'room_ward' => 'Male Medical Ward',
            'overall_status' => 'Routing in Progress',
            'requires_hdu' => false,
        ]);

        // HDU queue includes admitted patient with requires_hdu=true and excludes requires_hdu=false
        $this->actingAs($hduUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Ward')
                ->where('routingTargetWard', 'Outpatient')
                ->has('incomingClearancePending', 1)
                ->where('incomingClearancePending.0.enccode', 'ENC-MED-HDU-01')
            );

        // Clear all standard ward stations (still waiting on HDU)
        foreach (['Pharmacy', 'Laboratory', 'Radiology', 'Cardio Pulmo', 'CSR', 'Credit and Collection'] as $dept) {
            ClearanceLog::create([
                'enccode' => 'ENC-MED-HDU-01',
                'department' => $dept,
                'user_id' => $wardUser->id,
            ]);
        }

        ClearanceController::recalculateStatus('ENC-MED-HDU-01');
        $this->assertSame('Routing in Progress', $tx->fresh()->overall_status);

        // HDU clears -> overall_status becomes Cleared and moves to HDU history
        $this->actingAs($hduUser)
            ->post('/clearance', ['enccode' => 'ENC-MED-HDU-01', 'department' => 'HDU'])
            ->assertRedirect();
        $this->assertSame('Cleared', $tx->fresh()->overall_status);

        $this->actingAs($hduUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Ward')
                ->has('incomingClearancePending', 0)
                ->has('incomingClearanceHistory', 1)
                ->where('incomingClearanceHistory.0.enccode', 'ENC-MED-HDU-01')
            );
    }

    public function test_admin_can_auto_clear_all_required_cost_centers_for_a_routed_patient(): void
    {
        $admin = User::factory()->create(['department' => 'ICT / Admin']);
        $pharmaStaff = User::factory()->create(['department' => 'Pharmacy']);
        $wardStaff = User::factory()->create(['department' => 'OB Ward']);

        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-ADMIN-CLEAR-01',
            'hospital_number' => '000000400001',
            'patient_name' => 'ADMIN, TEST PATIENT',
            'room_ward' => 'OB Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
            'requires_or' => true,
            'requires_nicu' => true,
            'requires_hdu' => true,
        ]);

        // Pharmacy already cleared beforehand
        ClearanceLog::create([
            'enccode' => 'ENC-ADMIN-CLEAR-01',
            'department' => 'Pharmacy',
            'user_id' => $pharmaStaff->id,
        ]);

        // Non-admin is forbidden
        $this->actingAs($wardStaff)
            ->post("/admin/transactions/{$tx->id}/clear-all")
            ->assertForbidden();

        // Admin auto-clears all remaining stations
        $this->actingAs($admin)
            ->post("/admin/transactions/{$tx->id}/clear-all")
            ->assertRedirect();

        $this->assertSame('Cleared', $tx->fresh()->overall_status);

        $logs = ClearanceLog::where('enccode', 'ENC-ADMIN-CLEAR-01')->get()->keyBy('department');
        $expected = ['Pharmacy', 'Laboratory', 'Radiology', 'Cardio Pulmo', 'CSR', 'Credit and Collection', 'LR/DR', 'OR', 'NICU', 'HDU'];
        foreach ($expected as $dept) {
            $this->assertTrue($logs->has($dept), "Missing clearance log for {$dept}");
        }
        // Existing Pharmacy log preserves original staff user_id
        $this->assertSame($pharmaStaff->id, $logs->get('Pharmacy')->user_id);
        // Newly auto-cleared stations use admin user_id
        $this->assertSame($admin->id, $logs->get('NICU')->user_id);
    }

    public function test_outpatient_routing_does_not_auto_clear_any_cost_center(): void
    {
        $opdUser = User::factory()->create(['department' => 'Outpatient']);
        $supervisor = User::factory()->create(['department' => 'Supervisor']);
        $admin = User::factory()->create(['department' => 'ICT / Admin']);

        $this->actingAs($opdUser)
            ->post('/transactions', [
                'enccode' => 'ENC-OPD-NO-AUTO-01',
                'hospital_number' => '000000888010',
                'patient_name' => 'OPD, MANUAL CLEAR',
                'disposition' => 'Improved',
            ])
            ->assertRedirect();

        $tx = ClearanceTransaction::where('enccode', 'ENC-OPD-NO-AUTO-01')->firstOrFail();
        $this->assertSame('Routing in Progress', $tx->overall_status);
        $this->assertSame(0, ClearanceLog::where('enccode', 'ENC-OPD-NO-AUTO-01')->count());

        ClearanceController::recalculateStatus('ENC-OPD-NO-AUTO-01');
        $this->assertSame(0, ClearanceLog::where('enccode', 'ENC-OPD-NO-AUTO-01')->count());

        // Supervisor and Admin ward updates to Outpatient also do not auto-clear
        $this->actingAs($supervisor)
            ->put("/supervisor/transactions/{$tx->id}", [
                'hospital_number' => $tx->hospital_number,
                'patient_name' => $tx->patient_name,
                'room_ward' => 'Outpatient',
                'disposition' => 'Improved',
                'overall_status' => 'Routing in Progress',
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->put("/admin/transactions/{$tx->id}", [
                'hospital_number' => $tx->hospital_number,
                'patient_name' => $tx->patient_name,
                'room_ward' => 'Outpatient',
                'disposition' => 'Improved',
                'overall_status' => 'Routing in Progress',
            ])
            ->assertRedirect();

        $this->assertSame(0, ClearanceLog::where('enccode', 'ENC-OPD-NO-AUTO-01')->count());

        // Clearing only HDU is no longer enough while standard stations remain pending
        $hduUser = User::factory()->create(['department' => 'HDU']);
        $this->actingAs($hduUser)
            ->post('/clearance', ['enccode' => 'ENC-OPD-NO-AUTO-01', 'department' => 'HDU'])
            ->assertRedirect();
        $this->assertSame('Routing in Progress', $tx->fresh()->overall_status);

        foreach (['Pharmacy', 'Laboratory', 'Radiology', 'Cardio Pulmo', 'CSR'] as $dept) {
            $staff = User::factory()->create(['department' => $dept]);
            $this->actingAs($staff)
                ->post('/clearance', ['enccode' => 'ENC-OPD-NO-AUTO-01', 'department' => $dept])
                ->assertRedirect();
        }

        $this->assertSame('Cleared', $tx->fresh()->overall_status);
    }

    public function test_admin_undo_clearance_reverts_selected_stations_and_archived_status(): void
    {
        $admin = User::factory()->create(['department' => 'ICT / Admin']);
        $wardStaff = User::factory()->create(['department' => 'Surgical Ward']);
        $labStaff = User::factory()->create(['department' => 'Laboratory']);
        $csrStaff = User::factory()->create(['department' => 'CSR']);

        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-ADMIN-UNDO-01',
            'hospital_number' => '000000400099',
            'patient_name' => 'UNDO, TEST PATIENT',
            'room_ward' => 'Surgical Ward',
            'disposition' => 'Died',
            'overall_status' => 'Cleared',
            'cleared_at' => now(),
        ]);

        foreach (['Pharmacy', 'Radiology', 'CSR', 'Credit and Collection', 'OR'] as $dept) {
            ClearanceLog::create([
                'enccode' => $tx->enccode,
                'department' => $dept,
                'user_id' => $csrStaff->id,
            ]);
        }
        foreach (['Laboratory', 'Cardio Pulmo'] as $dept) {
            ClearanceLog::create([
                'enccode' => $tx->enccode,
                'department' => $dept,
                'user_id' => $labStaff->id,
            ]);
        }

        // Non-admin cannot undo clearance
        $this->actingAs($wardStaff)
            ->post("/admin/transactions/{$tx->id}/undo-clearance", [
                'departments' => ['Laboratory'],
            ])
            ->assertForbidden();

        // Empty selection is rejected
        $this->actingAs($admin)
            ->post("/admin/transactions/{$tx->id}/undo-clearance", [
                'departments' => [],
            ])
            ->assertSessionHasErrors('departments');

        // Undo Laboratory and Cardio Pulmo only -> reverts Cleared to Routing in Progress and keeps the other 5
        $this->actingAs($admin)
            ->post("/admin/transactions/{$tx->id}/undo-clearance", [
                'departments' => ['Laboratory', 'Cardio Pulmo'],
            ])
            ->assertRedirect();

        $tx->refresh();
        $this->assertSame('Routing in Progress', $tx->overall_status);
        $this->assertNull($tx->cleared_at);
        $remaining = ClearanceLog::where('enccode', $tx->enccode)->pluck('department')->all();
        $this->assertEqualsCanonicalizing(['Pharmacy', 'Radiology', 'CSR', 'Credit and Collection', 'OR'], $remaining);

        // Also supports reverting Archived transactions when stations are undone
        $tx->update([
            'overall_status' => 'Archived',
            'cleared_at' => now(),
            'billing_received_at' => now(),
            'billing_received_by' => 'Billing Clerk',
        ]);

        $this->actingAs($admin)
            ->post("/admin/transactions/{$tx->id}/undo-clearance", [
                'departments' => ['CSR'],
            ])
            ->assertRedirect();

        $tx->refresh();
        $this->assertSame('Routing in Progress', $tx->overall_status);
        $this->assertNull($tx->cleared_at);
        $this->assertNull($tx->billing_received_at);
        $this->assertNull($tx->billing_received_by);
        $this->assertDatabaseMissing('clearance_logs', [
            'enccode' => $tx->enccode,
            'department' => 'CSR',
        ]);
    }
}
