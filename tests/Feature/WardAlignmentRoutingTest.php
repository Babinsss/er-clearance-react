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
        Department::create(['name' => 'ICU', 'category' => 'Ward']);
        Department::create(['name' => 'NICU', 'category' => 'Ward']);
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
                ->where('patient.arrival_datetime', '2026-12-10')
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

    public function test_philhealth_status_shows_on_admitted_ward_lookup_and_tracker_only_excluding_er_and_outpatient(): void
    {
        $schema = Schema::connection('ihomis');
        $schema->table('henctr', function (Blueprint $table) {
            $table->string('phicclaim')->nullable();
        });
        $schema->table('hadmlog', function (Blueprint $table) {
            $table->string('disnotice')->nullable();
        });
        $schema->create('hpatcon', function (Blueprint $table) {
            $table->string('enccode')->primary();
            $table->string('nbb')->nullable();
        });

        $db = DB::connection('ihomis');
        $db->table('hperson')->insert([
            ['hpercode' => '000005001', 'patlast' => 'CRUZ', 'patfirst' => 'MARTA'],
            ['hpercode' => '000005002', 'patlast' => 'REYES', 'patfirst' => 'JOSE'],
            ['hpercode' => '000005003', 'patlast' => 'LOPEZ', 'patfirst' => 'CARLA'],
            ['hpercode' => '000005004', 'patlast' => 'RAMOS', 'patfirst' => 'PEDRO'],
            ['hpercode' => '000005005', 'patlast' => 'CASTRO', 'patfirst' => 'TERESA'],
        ]);
        $db->table('henctr')->insert([
            ['enccode' => 'ENC-PHIC-CLAIM', 'hpercode' => '000005001', 'encdate' => '2026-12-15 08:00:00', 'toecode' => 'ADM', 'phicclaim' => 'Y'],
            ['enccode' => 'ENC-PHIC-HPATCON', 'hpercode' => '000005002', 'encdate' => '2026-12-15 08:10:00', 'toecode' => 'ADM', 'phicclaim' => 'N'],
            ['enccode' => 'ENC-NON-PHIC', 'hpercode' => '000005003', 'encdate' => '2026-12-15 08:20:00', 'toecode' => 'ADM', 'phicclaim' => 'N'],
            ['enccode' => 'ENC-ER-PHIC', 'hpercode' => '000005004', 'encdate' => '2026-12-15 08:30:00', 'toecode' => 'ER', 'phicclaim' => 'Y'],
            ['enccode' => 'ENC-OPD-PHIC', 'hpercode' => '000005005', 'encdate' => '2026-12-15 08:40:00', 'toecode' => 'OPD', 'phicclaim' => 'Y'],
        ]);
        $db->table('hadmlog')->insert([
            ['enccode' => 'ENC-PHIC-CLAIM', 'hpercode' => '000005001', 'admdate' => '2026-12-15 08:00:00', 'admstat' => 'A'],
            ['enccode' => 'ENC-PHIC-HPATCON', 'hpercode' => '000005002', 'admdate' => '2026-12-15 08:10:00', 'admstat' => 'A'],
            ['enccode' => 'ENC-NON-PHIC', 'hpercode' => '000005003', 'admdate' => '2026-12-15 08:20:00', 'admstat' => 'A'],
        ]);
        $db->table('hpatroom')->insert([
            ['enccode' => 'ENC-PHIC-CLAIM', 'wardcode' => 'FMSUR', 'patrmstat' => 'A', 'hprdate' => '2026-12-15'],
            ['enccode' => 'ENC-PHIC-HPATCON', 'wardcode' => 'MLSUR', 'patrmstat' => 'A', 'hprdate' => '2026-12-15'],
            ['enccode' => 'ENC-NON-PHIC', 'wardcode' => 'FMSUR', 'patrmstat' => 'A', 'hprdate' => '2026-12-15'],
        ]);
        $db->table('hpatcon')->insert([
            ['enccode' => 'ENC-PHIC-HPATCON', 'nbb' => 'N'],
        ]);

        ClearanceTransaction::create([
            'enccode' => 'ENC-PHIC-HPATCON',
            'hospital_number' => '000005002',
            'patient_name' => 'REYES, JOSE',
            'room_ward' => 'Surgical Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
        ]);
        ClearanceTransaction::create([
            'enccode' => 'ENC-NON-PHIC',
            'hospital_number' => '000005003',
            'patient_name' => 'LOPEZ, CARLA',
            'room_ward' => 'Surgical Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Cleared',
        ]);
        ClearanceTransaction::create([
            'enccode' => 'ENC-ER-PHIC',
            'hospital_number' => '000005004',
            'patient_name' => 'RAMOS, PEDRO',
            'room_ward' => 'Emergency Room',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
        ]);
        ClearanceTransaction::create([
            'enccode' => 'ENC-OPD-PHIC',
            'hospital_number' => '000005005',
            'patient_name' => 'CASTRO, TERESA',
            'room_ward' => 'Outpatient',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
        ]);

        $surgUser = User::factory()->create(['department' => 'Surgical Ward']);
        $erUser = User::factory()->create(['department' => 'Emergency Room']);
        $opdUser = User::factory()->create(['department' => 'Outpatient']);

        // Admitted ward gets PhilHealth status on both left lookup and right tracker (active & cleared)
        $this->actingAs($surgUser)
            ->get('/?search=000005001')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.is_philhealth', true)
                ->where('activeQueue.0.enccode', 'ENC-PHIC-HPATCON')
                ->where('activeQueue.0.is_philhealth', true)
                ->where('clearedQueue.0.enccode', 'ENC-NON-PHIC')
                ->where('clearedQueue.0.is_philhealth', false)
            );

        $this->actingAs($surgUser)
            ->get('/?search=000005003')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.is_philhealth', false)
            );

        // Emergency Room and Outpatient must NOT receive PhilHealth status on lookup or tracker
        $this->actingAs($erUser)
            ->get('/?search=000005004')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.is_philhealth', null)
                ->where('activeQueue.0.enccode', 'ENC-ER-PHIC')
                ->where('activeQueue.0.is_philhealth', null)
            );

        $this->actingAs($opdUser)
            ->get('/?search=000005005')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.is_philhealth', null)
                ->where('activeQueue.0.enccode', 'ENC-OPD-PHIC')
                ->where('activeQueue.0.is_philhealth', null)
            );
    }

    public function test_icu_acts_only_as_ward_to_route_while_nicu_can_both_route_and_clear(): void
    {
        $db = DB::connection('ihomis');
        $db->table('hperson')->insert([
            ['hpercode' => '000006001', 'patlast' => 'SANTOS', 'patfirst' => 'ICU'],
            ['hpercode' => '000006002', 'patlast' => 'REYES', 'patfirst' => 'NICU'],
        ]);
        $db->table('henctr')->insert([
            ['enccode' => 'ENC-ICU-WARD', 'hpercode' => '000006001', 'encdate' => '2026-12-16 08:00:00', 'toecode' => 'ADM'],
            ['enccode' => 'ENC-NICU-WARD', 'hpercode' => '000006002', 'encdate' => '2026-12-16 08:10:00', 'toecode' => 'ADM'],
        ]);
        $db->table('hadmlog')->insert([
            ['enccode' => 'ENC-ICU-WARD', 'hpercode' => '000006001', 'admdate' => '2026-12-16 08:00:00', 'admstat' => 'A'],
            ['enccode' => 'ENC-NICU-WARD', 'hpercode' => '000006002', 'admdate' => '2026-12-16 08:10:00', 'admstat' => 'A'],
        ]);
        $db->table('hpatroom')->insert([
            ['enccode' => 'ENC-ICU-WARD', 'wardcode' => 'ICU', 'patrmstat' => 'A', 'hprdate' => '2026-12-16'],
            ['enccode' => 'ENC-NICU-WARD', 'wardcode' => 'NICU', 'patrmstat' => 'A', 'hprdate' => '2026-12-16'],
        ]);

        // Incoming baby routed from OB Ward requiring NICU clearance
        ClearanceTransaction::create([
            'enccode' => 'ENC-OB-BABY-INCOMING',
            'hospital_number' => '000006099',
            'patient_name' => 'CRUZ, BABY',
            'room_ward' => 'OB Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
            'requires_nicu' => true,
        ]);

        $icuUser = User::factory()->create(['department' => 'ICU']);
        $nicuUser = User::factory()->create(['department' => 'NICU']);

        // ICU opens Ward dashboard, can look up and route patients, and cannot clear or post pending remarks
        $this->actingAs($icuUser)
            ->get('/?search=000006001')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Ward')
                ->where('patient.enccode', 'ENC-ICU-WARD')
                ->where('patient.can_route', true)
                ->has('incomingNicuPending', 0)
            );

        $this->actingAs($icuUser)
            ->post('/transactions', [
                'enccode' => 'ENC-ICU-WARD',
                'hospital_number' => '000006001',
                'patient_name' => 'SANTOS, ICU',
                'disposition' => 'Improved',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('clearance_transactions', [
            'enccode' => 'ENC-ICU-WARD',
            'room_ward' => 'ICU',
        ]);

        $this->actingAs($icuUser)
            ->post('/clearance', [
                'enccode' => 'ENC-OB-BABY-INCOMING',
                'department' => 'ICU',
            ])
            ->assertForbidden();

        $this->actingAs($icuUser)
            ->post('/clearance/pending-remarks', [
                'enccode' => 'ENC-OB-BABY-INCOMING',
                'department' => 'ICU',
                'remarks' => 'Test',
            ])
            ->assertForbidden();

        // NICU opens Ward dashboard, sees incoming NICU clearances, can route its own patient AND clear incoming baby
        $this->actingAs($nicuUser)
            ->get('/?search=000006002')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Ward')
                ->where('patient.enccode', 'ENC-NICU-WARD')
                ->where('patient.can_route', true)
                ->has('incomingNicuPending', 1)
                ->where('incomingNicuPending.0.enccode', 'ENC-OB-BABY-INCOMING')
            );

        $this->actingAs($nicuUser)
            ->post('/transactions', [
                'enccode' => 'ENC-NICU-WARD',
                'hospital_number' => '000006002',
                'patient_name' => 'REYES, NICU',
                'disposition' => 'Improved',
                'requires_nicu' => false,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('clearance_transactions', [
            'enccode' => 'ENC-NICU-WARD',
            'room_ward' => 'NICU',
            'requires_nicu' => true,
        ]);

        // Both the OB incoming baby and NICU's own routed patient appear in NICU Clearances
        $this->actingAs($nicuUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Ward')
                ->has('activeQueue', 1)
                ->where('activeQueue.0.enccode', 'ENC-NICU-WARD')
                ->has('incomingNicuPending', 2)
            );

        $this->actingAs($nicuUser)
            ->post('/clearance', [
                'enccode' => 'ENC-OB-BABY-INCOMING',
                'department' => 'NICU',
            ])
            ->assertRedirect();

        $this->actingAs($nicuUser)
            ->post('/clearance', [
                'enccode' => 'ENC-NICU-WARD',
                'department' => 'NICU',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('clearance_logs', [
            'enccode' => 'ENC-OB-BABY-INCOMING',
            'department' => 'NICU',
        ]);
        $this->assertDatabaseHas('clearance_logs', [
            'enccode' => 'ENC-NICU-WARD',
            'department' => 'NICU',
        ]);

        $this->actingAs($nicuUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Ward')
                ->has('activeQueue', 1)
                ->where('activeQueue.0.enccode', 'ENC-NICU-WARD')
                ->has('incomingNicuPending', 0)
                ->has('incomingNicuHistory', 2)
            );
    }

    public function test_live_admitted_wards_pull_currently_admitted_patients_and_print_f07_philhealth_status(): void
    {
        $schema = Schema::connection('ihomis');
        $schema->table('henctr', function (Blueprint $table) {
            $table->string('phicclaim')->nullable();
        });
        $schema->table('hadmlog', function (Blueprint $table) {
            $table->string('disnotice')->nullable();
        });
        $schema->create('hpatcon', function (Blueprint $table) {
            $table->string('enccode')->primary();
            $table->string('nbb')->nullable();
        });

        $db = DB::connection('ihomis');
        $db->table('hperson')->insert([
            ['hpercode' => '000007001', 'patlast' => 'ALBA', 'patfirst' => 'LUZ'],
            ['hpercode' => '000007002', 'patlast' => 'BESA', 'patfirst' => 'MARCO'],
            ['hpercode' => '000007003', 'patlast' => 'CRUZ', 'patfirst' => 'TRANSFERRED'],
            ['hpercode' => '000007004', 'patlast' => 'DIZON', 'patfirst' => 'DISCHARGED'],
            ['hpercode' => '000007005', 'patlast' => 'ESTEBAN', 'patfirst' => 'ER'],
        ]);
        $db->table('henctr')->insert([
            ['enccode' => 'ENC-LIVE-SUR-PHIC', 'hpercode' => '000007001', 'encdate' => '2026-12-16 08:00:00', 'toecode' => 'ADM', 'phicclaim' => 'Y'],
            ['enccode' => 'ENC-LIVE-SUR-NON', 'hpercode' => '000007002', 'encdate' => '2026-12-16 08:10:00', 'toecode' => 'ADM', 'phicclaim' => 'N'],
            ['enccode' => 'ENC-LIVE-XFER', 'hpercode' => '000007003', 'encdate' => '2026-12-16 08:20:00', 'toecode' => 'ADM', 'phicclaim' => 'Y'],
            ['enccode' => 'ENC-LIVE-DISCH', 'hpercode' => '000007004', 'encdate' => '2026-12-14 08:00:00', 'toecode' => 'ADM', 'phicclaim' => 'Y'],
            ['enccode' => 'ENC-LIVE-ER', 'hpercode' => '000007005', 'encdate' => '2026-12-16 09:00:00', 'toecode' => 'ER', 'phicclaim' => 'Y'],
        ]);
        $db->table('hadmlog')->insert([
            ['enccode' => 'ENC-LIVE-SUR-PHIC', 'hpercode' => '000007001', 'admdate' => '2026-12-16 08:00:00', 'admstat' => 'A', 'disnotice' => 'Y'],
            ['enccode' => 'ENC-LIVE-SUR-NON', 'hpercode' => '000007002', 'admdate' => '2026-12-16 08:10:00', 'admstat' => 'A', 'disnotice' => 'N'],
            ['enccode' => 'ENC-LIVE-XFER', 'hpercode' => '000007003', 'admdate' => '2026-12-16 08:20:00', 'admstat' => 'A', 'disnotice' => 'Y'],
            ['enccode' => 'ENC-LIVE-DISCH', 'hpercode' => '000007004', 'admdate' => '2026-12-14 08:00:00', 'admstat' => 'I', 'disnotice' => 'Y'],
        ]);
        $db->table('hpatroom')->insert([
            ['enccode' => 'ENC-LIVE-SUR-PHIC', 'wardcode' => 'FMSUR', 'patrmstat' => 'A', 'hprdate' => '2026-12-16', 'hprtime' => '08:00:00'],
            ['enccode' => 'ENC-LIVE-SUR-NON', 'wardcode' => 'MLSUR', 'patrmstat' => 'A', 'hprdate' => '2026-12-16', 'hprtime' => '08:10:00'],
            // Patient transferred out from FMSUR to OBGYN -> must NOT appear in Surgical Ward
            ['enccode' => 'ENC-LIVE-XFER', 'wardcode' => 'FMSUR', 'patrmstat' => 'I', 'hprdate' => '2026-12-16', 'hprtime' => '08:20:00'],
            ['enccode' => 'ENC-LIVE-XFER', 'wardcode' => 'OBGYN', 'patrmstat' => 'A', 'hprdate' => '2026-12-16', 'hprtime' => '10:00:00'],
            ['enccode' => 'ENC-LIVE-DISCH', 'wardcode' => 'FMSUR', 'patrmstat' => 'A', 'hprdate' => '2026-12-14', 'hprtime' => '08:00:00'],
        ]);

        ClearanceTransaction::create([
            'enccode' => 'ENC-LIVE-SUR-PHIC',
            'hospital_number' => '000007001',
            'patient_name' => 'ALBA, LUZ',
            'room_ward' => 'Surgical Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
        ]);
        ClearanceTransaction::create([
            'enccode' => 'ENC-LIVE-SUR-NON',
            'hospital_number' => '000007002',
            'patient_name' => 'BESA, MARCO',
            'room_ward' => 'Surgical Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Cleared',
        ]);
        ClearanceTransaction::create([
            'enccode' => 'ENC-LIVE-ER',
            'hospital_number' => '000007005',
            'patient_name' => 'ESTEBAN, ER',
            'room_ward' => 'Emergency Room',
            'disposition' => 'Improved',
            'overall_status' => 'Cleared',
        ]);

        $surgUser = User::factory()->create(['department' => 'Surgical Ward']);
        $erUser = User::factory()->create(['department' => 'Emergency Room']);
        $hduUser = User::factory()->create(['department' => 'HDU']);

        // Surgical Ward pulls only its 2 current active admissions (excludes transferred & discharged)
        $this->actingAs($surgUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Ward')
                ->has('admittedPatients', 2)
                ->where('admittedPatients', fn ($list) => collect($list)->contains('enccode', 'ENC-LIVE-SUR-PHIC')
                    && collect($list)->contains('enccode', 'ENC-LIVE-SUR-NON')
                    && ! collect($list)->contains('enccode', 'ENC-LIVE-XFER')
                    && ! collect($list)->contains('enccode', 'ENC-LIVE-DISCH')
                    && collect($list)->firstWhere('enccode', 'ENC-LIVE-SUR-PHIC')['is_philhealth'] === true
                    && collect($list)->firstWhere('enccode', 'ENC-LIVE-SUR-PHIC')['has_mgh'] === true
                    && collect($list)->firstWhere('enccode', 'ENC-LIVE-SUR-NON')['is_philhealth'] === false
                    && collect($list)->firstWhere('enccode', 'ENC-LIVE-SUR-NON')['has_mgh'] === false)
            );

        // ER and HDU/Outpatient do not pull admittedPatients
        $this->actingAs($erUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('admittedPatients', 0));

        $this->actingAs($hduUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('admittedPatients', 0));

        // Live F07 print receives isPhilHealth for admitted wards and null for ER
        $this->actingAs($surgUser)
            ->get('/print-clearance/document?enccode=ENC-LIVE-SUR-PHIC')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Clearance/PrintF07')
                ->where('isPhilHealth', true)
            );

        $this->actingAs($surgUser)
            ->get('/print-clearance/document?enccode=ENC-LIVE-SUR-NON')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Clearance/PrintF07')
                ->where('isPhilHealth', false)
            );

        $this->actingAs($erUser)
            ->get('/print-clearance/document?enccode=ENC-LIVE-ER')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Clearance/PrintF07')
                ->where('isPhilHealth', null)
            );
    }

    public function test_both_male_and_female_medical_wards_can_route_both_male_and_female_medical_isolation(): void
    {
        Department::updateOrCreate(
            ['name' => 'Male Medical Ward'],
            ['category' => 'Ward', 'ihomis_ward_codes' => ['MEDML', 'MISOM', 'MISOF']]
        );
        Department::updateOrCreate(
            ['name' => 'Female Medical Ward'],
            ['category' => 'Ward', 'ihomis_ward_codes' => ['MEDFM', 'MISOM', 'MISOF']]
        );

        $db = DB::connection('ihomis');
        $db->table('hward')->insert([
            ['wardcode' => 'MEDML', 'wardname' => 'MEDICAL WARD (MALE)', 'wardstat' => 'A'],
            ['wardcode' => 'MEDFM', 'wardname' => 'MEDICAL WARD (FEMALE)', 'wardstat' => 'A'],
            ['wardcode' => 'MISOF', 'wardname' => 'MEDICAL ISOLATION (FEMALE)', 'wardstat' => 'A'],
        ]);

        $db->table('hperson')->insert([
            ['hpercode' => '000008001', 'patlast' => 'CRUZ', 'patfirst' => 'JUAN'],
            ['hpercode' => '000008002', 'patlast' => 'REYES', 'patfirst' => 'MARIA'],
            ['hpercode' => '000008003', 'patlast' => 'SANTOS', 'patfirst' => 'PEDRO'],
            ['hpercode' => '000008004', 'patlast' => 'DIAZ', 'patfirst' => 'ELENA'],
        ]);
        $db->table('henctr')->insert([
            ['enccode' => 'ENC-MED-M', 'hpercode' => '000008001', 'encdate' => '2026-12-10 08:00:00', 'toecode' => 'ADM'],
            ['enccode' => 'ENC-MED-F', 'hpercode' => '000008002', 'encdate' => '2026-12-10 08:05:00', 'toecode' => 'ADM'],
            ['enccode' => 'ENC-ISO-M', 'hpercode' => '000008003', 'encdate' => '2026-12-10 08:10:00', 'toecode' => 'ADM'],
            ['enccode' => 'ENC-ISO-F', 'hpercode' => '000008004', 'encdate' => '2026-12-10 08:15:00', 'toecode' => 'ADM'],
        ]);
        $db->table('hadmlog')->insert([
            ['enccode' => 'ENC-MED-M', 'hpercode' => '000008001', 'admdate' => '2026-12-10 08:00:00', 'admstat' => 'A'],
            ['enccode' => 'ENC-MED-F', 'hpercode' => '000008002', 'admdate' => '2026-12-10 08:05:00', 'admstat' => 'A'],
            ['enccode' => 'ENC-ISO-M', 'hpercode' => '000008003', 'admdate' => '2026-12-10 08:10:00', 'admstat' => 'A'],
            ['enccode' => 'ENC-ISO-F', 'hpercode' => '000008004', 'admdate' => '2026-12-10 08:15:00', 'admstat' => 'A'],
        ]);
        $db->table('hpatroom')->insert([
            ['enccode' => 'ENC-MED-M', 'wardcode' => 'MEDML', 'patrmstat' => 'A', 'hprdate' => '2026-12-10'],
            ['enccode' => 'ENC-MED-F', 'wardcode' => 'MEDFM', 'patrmstat' => 'A', 'hprdate' => '2026-12-10'],
            ['enccode' => 'ENC-ISO-M', 'wardcode' => 'MISOM', 'patrmstat' => 'A', 'hprdate' => '2026-12-10'],
            ['enccode' => 'ENC-ISO-F', 'wardcode' => 'MISOF', 'patrmstat' => 'A', 'hprdate' => '2026-12-10'],
        ]);

        $maleWardUser = User::factory()->create(['department' => 'Male Medical Ward']);
        $femaleWardUser = User::factory()->create(['department' => 'Female Medical Ward']);

        // Male Medical Ward can look up and route MISOM and MISOF, and is blocked from MEDFM
        foreach (['000008003', '000008004'] as $hpercode) {
            $this->actingAs($maleWardUser)
                ->get("/?search={$hpercode}")
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('patient.can_route', true)
                    ->where('patient.ward_access_error', null)
                );
        }

        $this->actingAs($maleWardUser)
            ->post('/transactions', [
                'enccode' => 'ENC-ISO-F',
                'hospital_number' => '000008004',
                'patient_name' => 'DIAZ, ELENA',
                'disposition' => 'Improved',
            ])
            ->assertRedirect();

        $this->actingAs($maleWardUser)
            ->post('/transactions', [
                'enccode' => 'ENC-MED-F',
                'hospital_number' => '000008002',
                'patient_name' => 'REYES, MARIA',
                'disposition' => 'Improved',
            ])
            ->assertSessionHasErrors('enccode');

        // Female Medical Ward can look up and route MISOM and MISOF, and is blocked from MEDML
        foreach (['000008003', '000008004'] as $hpercode) {
            $this->actingAs($femaleWardUser)
                ->get("/?search={$hpercode}")
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('patient.can_route', true)
                    ->where('patient.ward_access_error', null)
                );
        }

        $this->actingAs($femaleWardUser)
            ->post('/transactions', [
                'enccode' => 'ENC-ISO-M',
                'hospital_number' => '000008003',
                'patient_name' => 'SANTOS, PEDRO',
                'disposition' => 'Improved',
            ])
            ->assertRedirect();

        $this->actingAs($femaleWardUser)
            ->post('/transactions', [
                'enccode' => 'ENC-MED-M',
                'hospital_number' => '000008001',
                'patient_name' => 'CRUZ, JUAN',
                'disposition' => 'Improved',
            ])
            ->assertSessionHasErrors('enccode');

        $this->assertDatabaseHas('clearance_transactions', [
            'enccode' => 'ENC-ISO-F',
            'room_ward' => 'Male Medical Ward',
        ]);
        $this->assertDatabaseHas('clearance_transactions', [
            'enccode' => 'ENC-ISO-M',
            'room_ward' => 'Female Medical Ward',
        ]);
    }

    public function test_admitted_ward_lookup_finds_active_adm_even_when_more_than_ten_newer_opd_encounters_exist(): void
    {
        $db = DB::connection('ihomis');
        $db->table('hperson')->insert([
            ['hpercode' => '000000000131356', 'patlast' => 'BEDES', 'patfirst' => 'JOEL'],
        ]);

        $admEnccode = '000031600000000013135611/27/202612:20:00';
        $db->table('henctr')->insert([
            ['enccode' => $admEnccode, 'hpercode' => '000000000131356', 'encdate' => '2026-11-27 12:20:00', 'toecode' => 'ADM'],
            ['enccode' => '000031600000000013135611/27/202612:37:15', 'hpercode' => '000000000131356', 'encdate' => '2026-11-27 12:37:15', 'toecode' => 'ERADM'],
        ]);

        // Add 10 newer OPD encounters so the active ADM falls outside a 10-row henctr limit
        for ($i = 1; $i <= 10; $i++) {
            $day = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $opdEnc = "000031600000000013135612/{$day}/202617:30:00";
            $db->table('henctr')->insert([
                'enccode' => $opdEnc,
                'hpercode' => '000000000131356',
                'encdate' => "2026-12-{$day} 17:30:00",
                'toecode' => 'OPD',
            ]);
        }

        $latestOpdEnc = '000031600000000013135612/10/202617:30:00';
        ClearanceTransaction::create([
            'enccode' => $latestOpdEnc,
            'hospital_number' => '000000000131356',
            'patient_name' => 'BEDES, JOEL',
            'room_ward' => 'Outpatient',
            'disposition' => 'Improved',
            'overall_status' => 'Archived',
        ]);

        $db->table('hadmlog')->insert([
            ['enccode' => $admEnccode, 'hpercode' => '000000000131356', 'admdate' => '2026-11-27 12:20:00', 'admstat' => 'A'],
        ]);
        $db->table('hpatroom')->insert([
            ['enccode' => $admEnccode, 'wardcode' => 'WRDEX', 'patrmstat' => 'A', 'hprdate' => '2026-12-16'],
        ]);

        $payWardUser = User::factory()->create(['department' => 'Pay Ward']);
        $opdUser = User::factory()->create(['department' => 'Outpatient']);

        // Searching by hospital number from Pay Ward resolves to the active ADM (not the archived OPD visit)
        $this->actingAs($payWardUser)
            ->get('/?search=000000000131356')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.enccode', $admEnccode)
                ->where('patient.toecode', 'ADM')
                ->where('patient.ihomis_ward_code', 'WRDEX')
                ->where('patient.is_routed', false)
                ->where('patient.can_route', true)
            );

        // Searching by exact enccode also resolves to the active ADM
        $this->actingAs($payWardUser)
            ->get('/?search=' . urlencode($admEnccode))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.enccode', $admEnccode)
                ->where('patient.is_routed', false)
                ->where('patient.can_route', true)
            );

        // Outpatient lookup still resolves to the newest OPD encounter
        $this->actingAs($opdUser)
            ->get('/?search=000000000131356')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.enccode', $latestOpdEnc)
                ->where('patient.toecode', 'OPD')
                ->where('patient.is_routed', true)
            );
    }
}
