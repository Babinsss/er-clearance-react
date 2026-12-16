<?php

namespace Tests\Feature;

use App\Http\Controllers\BillingController;
use App\Http\Controllers\ClearanceController;
use App\Models\ClearanceLog;
use App\Models\ClearanceTransaction;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrDualRoleRoutingTest extends TestCase
{
    use RefreshDatabase;

    private function setUpFakeIhomis(): void
    {
        Config::set('database.connections.ihomis', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('ihomis');

        $ihomis = DB::connection('ihomis');
        $pdo = $ihomis->getPdo();
        if (method_exists($pdo, 'sqliteCreateFunction')) {
            $pdo->sqliteCreateFunction('CONCAT', fn (...$args) => implode('', $args), -1);
        }

        $schema = Schema::connection('ihomis');
        $schema->create('henctr', function (Blueprint $table) {
            $table->string('enccode')->primary();
            $table->string('hpercode');
            $table->string('encdate');
            $table->string('toecode')->nullable();
            $table->string('encstat')->nullable();
        });
        $schema->create('hperson', function (Blueprint $table) {
            $table->string('hpercode')->primary();
            $table->string('patlast');
            $table->string('patfirst');
        });
        $schema->create('hdocord', function (Blueprint $table) {
            $table->string('enccode');
            $table->string('dodate');
            $table->string('estatus')->nullable();
        });
        $schema->create('hrxo', function (Blueprint $table) {
            $table->string('enccode');
            $table->string('dodate');
            $table->string('estatus')->nullable();
        });
    }

    public function test_or_staff_routes_patient_as_emergency_room_with_standard_five_cost_centers(): void
    {
        $orUser = User::factory()->create([
            'name' => 'OR STAFF USER',
            'department' => 'OR',
        ]);

        // ER procedure validation applies when OR routes from ER
        $this->actingAs($orUser)
            ->post('/transactions', [
                'enccode' => 'ENC-OR-ER-ERR',
                'hospital_number' => '000000991001',
                'patient_name' => 'ER, MISSING PROC',
                'disposition' => 'Improved',
                'is_oecb' => false,
                'is_for_procedure' => true,
                'procedure_type' => '',
            ])
            ->assertSessionHasErrors('procedure_type');

        $this->actingAs($orUser)
            ->post('/transactions', [
                'enccode' => 'ENC-OR-ER-001',
                'hospital_number' => '000000991002',
                'patient_name' => 'DELA CRUZ, JUAN',
                'arrival_datetime' => '2026-12-03 08:00:00',
                'disposition' => 'Improved',
                'diagnosis' => 'Should not save ward diagnosis for ER',
                'is_oecb' => false,
                'is_for_procedure' => true,
                'procedure_type' => 'Emergency Debridement',
                'has_oxygen' => true,
                'oxygen_remarks' => '1 tank used',
                'requires_or' => true,
                'requires_nicu' => true,
                'requires_hdu' => true,
            ])
            ->assertRedirect();

        $tx = ClearanceTransaction::where('enccode', 'ENC-OR-ER-001')->firstOrFail();
        $this->assertSame('Emergency Room', $tx->room_ward);
        $this->assertSame('OR STAFF USER', $tx->encoded_by);
        $this->assertSame('2026-12-03 08:00:00', date('Y-m-d H:i:s', strtotime($tx->arrival_datetime)));
        $this->assertNull($tx->diagnosis);
        $this->assertFalse($tx->is_oecb);
        $this->assertTrue($tx->is_for_procedure);
        $this->assertSame('Emergency Debridement', $tx->procedure_type);
        $this->assertTrue($tx->has_oxygen);
        $this->assertFalse($tx->requires_or);
        $this->assertFalse($tx->requires_nicu);
        $this->assertFalse($tx->requires_hdu);
        $this->assertSame('Routing in Progress', $tx->overall_status);

        $required = BillingController::getRequiredDepartmentsForWard($tx->room_ward, $tx->requires_or, $tx->requires_nicu, $tx->requires_hdu);
        $this->assertSame(['Pharmacy', 'Laboratory', 'Radiology', 'Cardio Pulmo', 'CSR'], $required);

        foreach ($required as $dept) {
            ClearanceLog::create([
                'enccode' => $tx->enccode,
                'department' => $dept,
                'user_id' => $orUser->id,
            ]);
        }

        ClearanceController::recalculateStatus($tx->enccode);
        $this->assertSame('Cleared', $tx->fresh()->overall_status);
    }

    public function test_hdu_staff_routes_patient_as_outpatient_with_six_cost_centers_including_hdu(): void
    {
        $hduUser = User::factory()->create([
            'name' => 'HDU STAFF USER',
            'department' => 'HDU',
        ]);

        $this->actingAs($hduUser)
            ->post('/transactions', [
                'enccode' => 'ENC-HDU-OPD-001',
                'hospital_number' => '000000992001',
                'patient_name' => 'REYES, PEDRO',
                'arrival_datetime' => '2026-12-03 08:15:00',
                'disposition' => 'Improved',
                'diagnosis' => 'Should not save ward diagnosis for Outpatient',
                'is_oecb' => true,
                'is_for_procedure' => true,
                'procedure_type' => 'Should be ignored for Outpatient',
                'requires_or' => true,
                'requires_nicu' => true,
                'requires_hdu' => true,
            ])
            ->assertRedirect();

        $tx = ClearanceTransaction::where('enccode', 'ENC-HDU-OPD-001')->firstOrFail();
        $this->assertSame('Outpatient', $tx->room_ward);
        $this->assertSame('HDU STAFF USER', $tx->encoded_by);
        $this->assertSame('2026-12-03 00:00:00', date('Y-m-d H:i:s', strtotime($tx->arrival_datetime)));
        $this->assertNull($tx->diagnosis);
        $this->assertFalse($tx->is_for_procedure);
        $this->assertNull($tx->procedure_type);
        $this->assertFalse($tx->requires_or);
        $this->assertFalse($tx->requires_nicu);
        $this->assertFalse($tx->requires_hdu);
        $this->assertSame('Routing in Progress', $tx->overall_status);

        $required = BillingController::getRequiredDepartmentsForWard($tx->room_ward, $tx->requires_or, $tx->requires_nicu, $tx->requires_hdu);
        $this->assertSame(['Pharmacy', 'Laboratory', 'Radiology', 'Cardio Pulmo', 'CSR', 'HDU'], $required);

        // HDU clearing its own cost center is not enough until the other 5 clear
        $this->actingAs($hduUser)
            ->post('/clearance', ['enccode' => $tx->enccode, 'department' => 'HDU'])
            ->assertRedirect();
        $this->assertSame('Routing in Progress', $tx->fresh()->overall_status);

        foreach (['Pharmacy', 'Laboratory', 'Radiology', 'Cardio Pulmo', 'CSR'] as $dept) {
            ClearanceLog::create([
                'enccode' => $tx->enccode,
                'department' => $dept,
                'user_id' => $hduUser->id,
            ]);
        }

        ClearanceController::recalculateStatus($tx->enccode);
        $this->assertSame('Cleared', $tx->fresh()->overall_status);
    }

    public function test_or_and_hdu_dashboards_receive_their_cost_center_and_routing_props(): void
    {
        $this->setUpFakeIhomis();

        $orUser = User::factory()->create(['department' => 'OR']);
        $hduUser = User::factory()->create(['department' => 'HDU']);
        $labUser = User::factory()->create(['department' => 'Laboratory']);

        $db = DB::connection('ihomis');
        $db->table('hperson')->insert([
            ['hpercode' => '000000991003', 'patlast' => 'SANTOS', 'patfirst' => 'MARIA'],
            ['hpercode' => '000000992003', 'patlast' => 'GOMEZ', 'patfirst' => 'ANA'],
        ]);
        $db->table('henctr')->insert([
            ['enccode' => 'ENC-ER-LOOKUP-1', 'hpercode' => '000000991003', 'encdate' => '2026-12-03 08:30:00', 'toecode' => 'ER', 'encstat' => 'A'],
            ['enccode' => 'ENC-OPD-LOOKUP-1', 'hpercode' => '000000992003', 'encdate' => '2026-12-03 08:35:00', 'toecode' => 'OPD', 'encstat' => 'A'],
        ]);

        // Surgical ward patient needing OR clearance
        ClearanceTransaction::create([
            'enccode' => 'ENC-SURG-OR-1',
            'hospital_number' => '000000991004',
            'patient_name' => 'SURG, PATIENT',
            'room_ward' => 'Surgical Ward',
            'overall_status' => 'Routing in Progress',
        ]);

        // ER patient routed by OR
        ClearanceTransaction::create([
            'enccode' => 'ENC-ER-ACTIVE-1',
            'hospital_number' => '000000991005',
            'patient_name' => 'ER, PATIENT',
            'room_ward' => 'Emergency Room',
            'overall_status' => 'Routing in Progress',
            'encoded_by' => $orUser->name,
        ]);

        // Outpatient patient routed by HDU (appears in both HDU Pending queue and HDU Outpatient Tracker)
        ClearanceTransaction::create([
            'enccode' => 'ENC-OPD-ACTIVE-1',
            'hospital_number' => '000000992005',
            'patient_name' => 'OPD, PATIENT',
            'room_ward' => 'Outpatient',
            'overall_status' => 'Routing in Progress',
            'encoded_by' => $hduUser->name,
        ]);

        $this->actingAs($orUser)
            ->get('/?search=000000991003')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/CostCenter')
                ->where('department', 'OR')
                ->where('routingTargetWard', 'Emergency Room')
                ->has('pendingPatients', 1)
                ->where('pendingPatients.0.enccode', 'ENC-SURG-OR-1')
                ->where('routedPatient.enccode', 'ENC-ER-LOOKUP-1')
                ->where('routedPatient.name', 'SANTOS, MARIA')
                ->has('routedActiveQueue', 1)
                ->where('routedActiveQueue.0.enccode', 'ENC-ER-ACTIVE-1')
            );

        $this->actingAs($hduUser)
            ->get('/?search=000000992003')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/CostCenter')
                ->where('department', 'HDU')
                ->where('routingTargetWard', 'Outpatient')
                ->has('pendingPatients', 1)
                ->where('pendingPatients.0.enccode', 'ENC-OPD-ACTIVE-1')
                ->where('routedPatient.enccode', 'ENC-OPD-LOOKUP-1')
                ->where('routedPatient.name', 'GOMEZ, ANA')
                ->has('routedActiveQueue', 1)
                ->where('routedActiveQueue.0.enccode', 'ENC-OPD-ACTIVE-1')
            );

        // Non-OR/HDU cost centers do not receive ward routing props
        $this->actingAs($labUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/CostCenter')
                ->where('department', 'Laboratory')
                ->missing('routingTargetWard')
                ->missing('routedActiveQueue')
            );
    }
}
