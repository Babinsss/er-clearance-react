<?php

namespace Tests\Feature;

use App\Models\ClearanceTransaction;
use App\Models\Department;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WardAlignmentRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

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
        $schema->create('hadmlog', function (Blueprint $table) {
            $table->string('enccode')->primary();
            $table->string('hpercode');
            $table->string('admdate');
            $table->string('disdate')->nullable();
            $table->string('admstat')->nullable();
        });
        $schema->create('hward', function (Blueprint $table) {
            $table->string('wardcode')->primary();
            $table->string('wardname');
            $table->string('wardstat')->default('A');
        });
        $schema->create('hpatroom', function (Blueprint $table) {
            $table->string('enccode');
            $table->string('wardcode');
            $table->string('patrmstat')->default('A');
            $table->string('hprdate')->nullable();
            $table->string('hprtime')->nullable();
        });

        $ihomis->table('hward')->insert([
            ['wardcode' => 'FMSUR', 'wardname' => 'SURGICAL WARD (FEMALE)', 'wardstat' => 'A'],
            ['wardcode' => 'MLSUR', 'wardname' => 'SURGICAL WARD (MALE)', 'wardstat' => 'A'],
            ['wardcode' => 'OBGYN', 'wardname' => 'OB-GYNE WARD', 'wardstat' => 'A'],
            ['wardcode' => 'WRDEX', 'wardname' => 'WARD EXTENSION', 'wardstat' => 'A'],
            ['wardcode' => 'MISOM', 'wardname' => 'MEDICAL ISOLATION (MALE)', 'wardstat' => 'A'],
            ['wardcode' => 'PRIV', 'wardname' => 'PRIVATE ROOM', 'wardstat' => 'A'],
            ['wardcode' => 'ICU', 'wardname' => 'ICU ROOM', 'wardstat' => 'A'],
            ['wardcode' => 'NICU', 'wardname' => 'NICU WARD', 'wardstat' => 'A'],
        ]);

        Department::create(['name' => 'Surgical Ward', 'category' => 'Ward', 'ihomis_ward_codes' => ['FMSUR', 'MLSUR']]);
        Department::create(['name' => 'OB Ward', 'category' => 'Ward', 'ihomis_ward_codes' => ['OBGYN']]);
        Department::create(['name' => 'Pay Ward', 'category' => 'Ward', 'ihomis_ward_codes' => ['PAY', 'WRDEX', 'MISOM', 'MISOF', 'PRIV', 'INF', 'PWRD']]);
        Department::create(['name' => 'Emergency Room', 'category' => 'Ward']);
        Department::create(['name' => 'Outpatient', 'category' => 'Ward']);
        Department::create(['name' => 'ICU', 'category' => 'Cost Center']);
        Department::create(['name' => 'NICU', 'category' => 'Cost Center']);
        Department::create(['name' => 'OR', 'category' => 'Cost Center']);
    }

    public function test_surgical_ward_maps_to_both_fmsur_and_mlsur_and_blocks_other_wards(): void
    {
        $db = DB::connection('ihomis');
        $db->table('hperson')->insert([
            ['hpercode' => '000001001', 'patlast' => 'CRUZ', 'patfirst' => 'ANA'],
            ['hpercode' => '000001002', 'patlast' => 'REYES', 'patfirst' => 'MARK'],
            ['hpercode' => '000001003', 'patlast' => 'SANTOS', 'patfirst' => 'ROSA'],
        ]);
        $db->table('henctr')->insert([
            ['enccode' => 'ENC-FMSUR', 'hpercode' => '000001001', 'encdate' => '2026-12-10 08:00:00', 'toecode' => 'ADM'],
            ['enccode' => 'ENC-MLSUR', 'hpercode' => '000001002', 'encdate' => '2026-12-10 08:10:00', 'toecode' => 'ADM'],
            ['enccode' => 'ENC-OBGYN', 'hpercode' => '000001003', 'encdate' => '2026-12-10 08:20:00', 'toecode' => 'ADM'],
        ]);
        $db->table('hadmlog')->insert([
            ['enccode' => 'ENC-FMSUR', 'hpercode' => '000001001', 'admdate' => '2026-12-10 08:00:00', 'admstat' => 'A'],
            ['enccode' => 'ENC-MLSUR', 'hpercode' => '000001002', 'admdate' => '2026-12-10 08:10:00', 'admstat' => 'A'],
            ['enccode' => 'ENC-OBGYN', 'hpercode' => '000001003', 'admdate' => '2026-12-10 08:20:00', 'admstat' => 'A'],
        ]);
        $db->table('hpatroom')->insert([
            ['enccode' => 'ENC-FMSUR', 'wardcode' => 'FMSUR', 'patrmstat' => 'A', 'hprdate' => '2026-12-10'],
            ['enccode' => 'ENC-MLSUR', 'wardcode' => 'MLSUR', 'patrmstat' => 'A', 'hprdate' => '2026-12-10'],
            ['enccode' => 'ENC-OBGYN', 'wardcode' => 'OBGYN', 'patrmstat' => 'A', 'hprdate' => '2026-12-10'],
        ]);

        $surgUser = User::factory()->create(['department' => 'Surgical Ward']);

        // Lookup allows FMSUR and MLSUR
        $this->actingAs($surgUser)
            ->get('/?search=000001001')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.can_route', true)
                ->where('patient.ward_access_error', null)
                ->where('patient.ihomis_ward_code', 'FMSUR')
            );

        $this->actingAs($surgUser)
            ->post('/transactions', [
                'enccode' => 'ENC-FMSUR',
                'hospital_number' => '000001001',
                'patient_name' => 'CRUZ, ANA',
                'disposition' => 'Improved',
            ])
            ->assertRedirect();

        $this->actingAs($surgUser)
            ->post('/transactions', [
                'enccode' => 'ENC-MLSUR',
                'hospital_number' => '000001002',
                'patient_name' => 'REYES, MARK',
                'disposition' => 'Improved',
            ])
            ->assertRedirect();

        // Lookup and POST block OBGYN patient from Surgical Ward
        $this->actingAs($surgUser)
            ->get('/?search=000001003')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.can_route', false)
                ->where('patient.ihomis_ward_code', 'OBGYN')
            );

        $this->actingAs($surgUser)
            ->post('/transactions', [
                'enccode' => 'ENC-OBGYN',
                'hospital_number' => '000001003',
                'patient_name' => 'SANTOS, ROSA',
                'disposition' => 'Improved',
            ])
            ->assertSessionHasErrors('enccode');

        $this->assertDatabaseMissing('clearance_transactions', ['enccode' => 'ENC-OBGYN']);
    }

    public function test_pay_ward_handles_unmapped_active_wards_and_all_wards_can_access_icu_and_nicu(): void
    {
        $db = DB::connection('ihomis');
        $db->table('hperson')->insert([
            ['hpercode' => '000002001', 'patlast' => 'LOPEZ', 'patfirst' => 'JOSE'],
            ['hpercode' => '000002002', 'patlast' => 'DIZON', 'patfirst' => 'CLARA'],
            ['hpercode' => '000002003', 'patlast' => 'GARCIA', 'patfirst' => 'LEO'],
            ['hpercode' => '000002004', 'patlast' => 'BABY', 'patfirst' => 'MIA'],
        ]);
        $db->table('henctr')->insert([
            ['enccode' => 'ENC-WRDEX', 'hpercode' => '000002001', 'encdate' => '2026-12-10 08:00:00', 'toecode' => 'ADM'],
            ['enccode' => 'ENC-MISOM', 'hpercode' => '000002002', 'encdate' => '2026-12-10 08:05:00', 'toecode' => 'ADM'],
            ['enccode' => 'ENC-ICU', 'hpercode' => '000002003', 'encdate' => '2026-12-10 08:10:00', 'toecode' => 'ADM'],
            ['enccode' => 'ENC-NICU', 'hpercode' => '000002004', 'encdate' => '2026-12-10 08:15:00', 'toecode' => 'ADM'],
        ]);
        $db->table('hadmlog')->insert([
            ['enccode' => 'ENC-WRDEX', 'hpercode' => '000002001', 'admdate' => '2026-12-10 08:00:00', 'admstat' => 'A'],
            ['enccode' => 'ENC-MISOM', 'hpercode' => '000002002', 'admdate' => '2026-12-10 08:05:00', 'admstat' => 'A'],
            ['enccode' => 'ENC-ICU', 'hpercode' => '000002003', 'admdate' => '2026-12-10 08:10:00', 'admstat' => 'A'],
            ['enccode' => 'ENC-NICU', 'hpercode' => '000002004', 'admdate' => '2026-12-10 08:15:00', 'admstat' => 'A'],
        ]);
        $db->table('hpatroom')->insert([
            ['enccode' => 'ENC-WRDEX', 'wardcode' => 'WRDEX', 'patrmstat' => 'A', 'hprdate' => '2026-12-10'],
            ['enccode' => 'ENC-MISOM', 'wardcode' => 'MISOM', 'patrmstat' => 'A', 'hprdate' => '2026-12-10'],
            ['enccode' => 'ENC-ICU', 'wardcode' => 'ICU', 'patrmstat' => 'A', 'hprdate' => '2026-12-10'],
            ['enccode' => 'ENC-NICU', 'wardcode' => 'NICU', 'patrmstat' => 'A', 'hprdate' => '2026-12-10'],
        ]);

        $payWardUser = User::factory()->create(['department' => 'Pay Ward']);
        $obWardUser = User::factory()->create(['department' => 'OB Ward']);
        $surgUser = User::factory()->create(['department' => 'Surgical Ward']);

        // Pay Ward can route WRDEX and MISOM
        $this->actingAs($payWardUser)
            ->post('/transactions', [
                'enccode' => 'ENC-WRDEX',
                'hospital_number' => '000002001',
                'patient_name' => 'LOPEZ, JOSE',
                'disposition' => 'Improved',
            ])
            ->assertRedirect();

        $this->actingAs($payWardUser)
            ->post('/transactions', [
                'enccode' => 'ENC-MISOM',
                'hospital_number' => '000002002',
                'patient_name' => 'DIZON, CLARA',
                'disposition' => 'Improved',
            ])
            ->assertRedirect();

        // OB Ward cannot route WRDEX
        $this->actingAs($obWardUser)
            ->post('/transactions', [
                'enccode' => 'ENC-WRDEX',
                'hospital_number' => '000002001',
                'patient_name' => 'LOPEZ, JOSE',
                'disposition' => 'Improved',
            ])
            ->assertSessionHasErrors('enccode');

        // Any admitted ward can access & route ICU and NICU patients
        $this->actingAs($surgUser)
            ->get('/?search=000002003')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.can_route', true)
                ->where('patient.ihomis_ward_code', 'ICU')
            );

        $this->actingAs($surgUser)
            ->post('/transactions', [
                'enccode' => 'ENC-ICU',
                'hospital_number' => '000002003',
                'patient_name' => 'GARCIA, LEO',
                'disposition' => 'Improved',
            ])
            ->assertRedirect();

        $this->actingAs($obWardUser)
            ->post('/transactions', [
                'enccode' => 'ENC-NICU',
                'hospital_number' => '000002004',
                'patient_name' => 'BABY, MIA',
                'disposition' => 'Improved',
                'requires_nicu' => true,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('clearance_transactions', [
            'enccode' => 'ENC-ICU',
            'room_ward' => 'Surgical Ward',
        ]);
        $this->assertDatabaseHas('clearance_transactions', [
            'enccode' => 'ENC-NICU',
            'room_ward' => 'OB Ward',
        ]);
    }

    public function test_er_and_opd_restrictions_and_live_transaction_protection(): void
    {
        $db = DB::connection('ihomis');
        $db->table('hperson')->insert([
            ['hpercode' => '000003001', 'patlast' => 'ER', 'patfirst' => 'PATIENT'],
            ['hpercode' => '000003002', 'patlast' => 'OPD', 'patfirst' => 'PATIENT'],
            ['hpercode' => '000003003', 'patlast' => 'ADM', 'patfirst' => 'PATIENT'],
        ]);
        $db->table('henctr')->insert([
            ['enccode' => 'ENC-ER-1', 'hpercode' => '000003001', 'encdate' => '2026-12-10 08:00:00', 'toecode' => 'ER'],
            ['enccode' => 'ENC-OPD-1', 'hpercode' => '000003002', 'encdate' => '2026-12-10 08:05:00', 'toecode' => 'OPD'],
            ['enccode' => 'ENC-ADM-1', 'hpercode' => '000003003', 'encdate' => '2026-12-10 08:10:00', 'toecode' => 'ADM'],
        ]);
        $db->table('hadmlog')->insert([
            ['enccode' => 'ENC-ADM-1', 'hpercode' => '000003003', 'admdate' => '2026-12-10 08:10:00', 'admstat' => 'A'],
        ]);
        $db->table('hpatroom')->insert([
            ['enccode' => 'ENC-ADM-1', 'wardcode' => 'OBGYN', 'patrmstat' => 'A', 'hprdate' => '2026-12-10'],
        ]);

        $erUser = User::factory()->create(['department' => 'Emergency Room']);
        $opdUser = User::factory()->create(['department' => 'Outpatient']);
        $obUser = User::factory()->create(['department' => 'OB Ward']);

        // ER cannot route OPD or ADM
        $this->actingAs($erUser)
            ->post('/transactions', [
                'enccode' => 'ENC-OPD-1',
                'hospital_number' => '000003002',
                'patient_name' => 'OPD, PATIENT',
                'disposition' => 'Improved',
            ])
            ->assertSessionHasErrors('enccode');

        $this->actingAs($erUser)
            ->post('/transactions', [
                'enccode' => 'ENC-ADM-1',
                'hospital_number' => '000003003',
                'patient_name' => 'ADM, PATIENT',
                'disposition' => 'Improved',
            ])
            ->assertSessionHasErrors('enccode');

        // Outpatient cannot route ER
        $this->actingAs($opdUser)
            ->post('/transactions', [
                'enccode' => 'ENC-ER-1',
                'hospital_number' => '000003001',
                'patient_name' => 'ER, PATIENT',
                'disposition' => 'Improved',
            ])
            ->assertSessionHasErrors('enccode');

        // Existing live transaction already routed under OB Ward stays accessible to OB Ward and cannot be overwritten by Pay Ward
        ClearanceTransaction::create([
            'enccode' => 'ENC-ADM-1',
            'hospital_number' => '000003003',
            'patient_name' => 'ADM, PATIENT',
            'room_ward' => 'OB Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
        ]);

        $this->actingAs($obUser)
            ->get('/?search=000003003')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.is_routed', true)
                ->where('patient.can_route', true)
            );

        $payWardUser = User::factory()->create(['department' => 'Pay Ward']);
        $this->actingAs($payWardUser)
            ->post('/transactions', [
                'enccode' => 'ENC-ADM-1',
                'hospital_number' => '000003003',
                'patient_name' => 'ADM, PATIENT',
                'disposition' => 'Improved',
            ])
            ->assertSessionHasErrors('enccode');
    }

    public function test_admin_can_update_ihomis_ward_codes(): void
    {
        $admin = User::factory()->create(['department' => 'ICT / Admin']);
        $payWard = Department::where('name', 'Pay Ward')->firstOrFail();

        $this->actingAs($admin)
            ->put("/admin/departments/{$payWard->id}", [
                'name' => 'Pay Ward',
                'category' => 'Ward',
                'ihomis_ward_codes' => ['pay', 'wrdex', 'priv'],
            ])
            ->assertRedirect();

        $this->assertSame(['PAY', 'WRDEX', 'PRIV'], $payWard->fresh()->ihomis_ward_codes);
    }

    public function test_discharged_admstat_i_is_blocked_for_new_routing_while_readmission_and_existing_tx_work(): void
    {
        Department::create(['name' => 'Female Medical Ward', 'category' => 'Ward', 'ihomis_ward_codes' => ['MEDFM']]);

        $db = DB::connection('ihomis');
        $db->table('hward')->insert([
            ['wardcode' => 'MEDFM', 'wardname' => 'MEDICAL  WARD (FEMALE)', 'wardstat' => 'A'],
        ]);
        $db->table('hperson')->insert([
            ['hpercode' => '000004001', 'patlast' => 'VALDEZ', 'patfirst' => 'ELENA'],
            ['hpercode' => '000004002', 'patlast' => 'TORRES', 'patfirst' => 'NORA'],
        ]);
        $db->table('henctr')->insert([
            ['enccode' => 'ENC-OLD-DISCH', 'hpercode' => '000004001', 'encdate' => '2026-12-01 08:00:00', 'toecode' => 'ADM'],
            ['enccode' => 'ENC-NEW-READM', 'hpercode' => '000004001', 'encdate' => '2026-12-10 09:00:00', 'toecode' => 'ADM'],
            ['enccode' => 'ENC-ALREADY-ROUTED', 'hpercode' => '000004002', 'encdate' => '2026-12-09 10:00:00', 'toecode' => 'ADM'],
        ]);
        $db->table('hadmlog')->insert([
            ['enccode' => 'ENC-OLD-DISCH', 'hpercode' => '000004001', 'admdate' => '2026-12-01 08:00:00', 'admstat' => 'I'],
            ['enccode' => 'ENC-NEW-READM', 'hpercode' => '000004001', 'admdate' => '2026-12-10 09:00:00', 'admstat' => 'A'],
            ['enccode' => 'ENC-ALREADY-ROUTED', 'hpercode' => '000004002', 'admdate' => '2026-12-09 10:00:00', 'admstat' => 'I'],
        ]);
        $db->table('hpatroom')->insert([
            ['enccode' => 'ENC-OLD-DISCH', 'wardcode' => 'OBGYN', 'patrmstat' => 'I', 'hprdate' => '2026-12-01'],
            ['enccode' => 'ENC-NEW-READM', 'wardcode' => 'MEDFM', 'patrmstat' => 'A', 'hprdate' => '2026-12-10'],
            ['enccode' => 'ENC-ALREADY-ROUTED', 'wardcode' => 'OBGYN', 'patrmstat' => 'I', 'hprdate' => '2026-12-09'],
        ]);

        $obUser = User::factory()->create(['department' => 'OB Ward']);
        $medFmUser = User::factory()->create(['department' => 'Female Medical Ward']);

        // Searching the old discharged enccode directly is blocked for new routing
        $this->actingAs($obUser)
            ->get('/?search=ENC-OLD-DISCH')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.can_route', false)
                ->where('patient.adm_status', 'I')
            );

        $this->actingAs($obUser)
            ->post('/transactions', [
                'enccode' => 'ENC-OLD-DISCH',
                'hospital_number' => '000004001',
                'patient_name' => 'VALDEZ, ELENA',
                'disposition' => 'Improved',
            ])
            ->assertSessionHasErrors('enccode');

        // Searching by hospital number picks the new readmission in MEDFM; Female Medical Ward can route it, OB Ward cannot
        $this->actingAs($medFmUser)
            ->get('/?search=000004001')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.enccode', 'ENC-NEW-READM')
                ->where('patient.can_route', true)
                ->where('patient.adm_status', 'A')
                ->where('patient.ihomis_ward_code', 'MEDFM')
            );

        $this->actingAs($medFmUser)
            ->post('/transactions', [
                'enccode' => 'ENC-NEW-READM',
                'hospital_number' => '000004001',
                'patient_name' => 'VALDEZ, ELENA',
                'disposition' => 'Improved',
            ])
            ->assertRedirect();

        $this->actingAs($obUser)
            ->post('/transactions', [
                'enccode' => 'ENC-NEW-READM',
                'hospital_number' => '000004001',
                'patient_name' => 'VALDEZ, ELENA',
                'disposition' => 'Improved',
            ])
            ->assertSessionHasErrors('enccode');

        // Existing live transaction already routed under OB Ward stays accessible even after admstat becomes 'I'
        ClearanceTransaction::create([
            'enccode' => 'ENC-ALREADY-ROUTED',
            'hospital_number' => '000004002',
            'patient_name' => 'TORRES, NORA',
            'room_ward' => 'OB Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Cleared',
        ]);

        $this->actingAs($obUser)
            ->get('/?search=000004002')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.is_routed', true)
                ->where('patient.can_route', true)
            );
    }
}
