<?php

namespace Tests\Feature;

use App\Models\ClearanceTransaction;
use App\Models\Department;
use App\Models\User;
use App\Services\DepartmentRoleResolver;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CohDischargedReportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function setUpFakeIhomis(): void
    {
        Config::set('database.connections.ihomis', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('ihomis');

        $schema = Schema::connection('ihomis');
        $schema->create('hperson', function (Blueprint $table) {
            $table->string('hpercode')->primary();
            $table->string('patlast');
            $table->string('patfirst');
            $table->string('patmiddle')->nullable();
            $table->string('patsuffix')->nullable();
        });
        $schema->create('henctr', function (Blueprint $table) {
            $table->string('enccode')->primary();
            $table->string('hpercode');
            $table->string('encdate');
            $table->string('toecode')->nullable();
            $table->string('phicclaim')->nullable();
        });
        $schema->create('hadmlog', function (Blueprint $table) {
            $table->string('enccode')->primary();
            $table->string('hpercode');
            $table->string('admdate');
            $table->string('disdate')->nullable();
            $table->string('admstat')->nullable();
            $table->string('dispcode')->nullable();
            $table->string('disnotice')->nullable();
            $table->string('tscode')->nullable();
        });
        $schema->create('hpatcon', function (Blueprint $table) {
            $table->string('enccode')->primary();
            $table->string('nbb')->nullable();
            $table->string('oecbclaim')->nullable();
        });
        $schema->create('htypser', function (Blueprint $table) {
            $table->string('tscode')->primary();
            $table->string('tsdesc');
        });
        $schema->create('hward', function (Blueprint $table) {
            $table->string('wardcode')->primary();
            $table->string('wardname');
        });
        $schema->create('hpatroom', function (Blueprint $table) {
            $table->string('enccode');
            $table->string('wardcode');
            $table->string('patrmstat')->default('A');
            $table->string('hprdate')->nullable();
            $table->string('hprtime')->nullable();
            $table->string('rmintkey')->nullable();
            $table->string('bdintkey')->nullable();
        });
        $schema->create('hroom', function (Blueprint $table) {
            $table->string('rmintkey')->primary();
            $table->string('rmname')->nullable();
        });
        $schema->create('hbed', function (Blueprint $table) {
            $table->string('bdintkey')->primary();
            $table->string('bdname')->nullable();
        });
    }

    public function test_coh_department_is_seeded_and_classified_correctly(): void
    {
        $dept = Department::where('name', 'COH II (Chief of Hospital II)')->first();
        $this->assertNotNull($dept);
        $this->assertSame('Management', $dept->category);
        $this->assertTrue(DepartmentRoleResolver::isChiefOfHospital($dept->name));
        $this->assertFalse(DepartmentRoleResolver::isAdmittedWard($dept->name));
    }

    public function test_coh_access_control_and_strict_read_only_isolation(): void
    {
        $this->setUpFakeIhomis();

        $cohUser = User::factory()->create(['department' => 'COH II (Chief of Hospital II)']);
        $adminUser = User::factory()->create(['department' => 'ICT / Admin']);
        $qmoUser = User::factory()->create(['department' => 'Quality Management Office']);
        $wardUser = User::factory()->create(['department' => 'Surgical Ward']);
        $billingUser = User::factory()->create(['department' => 'Billing & Claims']);

        $this->actingAs($cohUser)
            ->get('/')
            ->assertRedirect('/coh');

        $this->actingAs($cohUser)
            ->get('/coh')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Dashboard/CohDischargedReport'));

        $this->actingAs($adminUser)
            ->get('/coh')
            ->assertOk();

        foreach ([$qmoUser, $wardUser, $billingUser] as $unauthorized) {
            $this->actingAs($unauthorized)->get('/coh')->assertForbidden();
            $this->actingAs($unauthorized)->get('/coh/discharged-patients')->assertForbidden();
            $this->actingAs($unauthorized)->get('/coh/discharged-patients/print')->assertForbidden();
            $this->actingAs($unauthorized)->get('/coh/discharged-patients/csv')->assertForbidden();
        }

        // COH II cannot mutate clearance transactions or open unrelated portals
        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-COH-RO-1',
            'hospital_number' => '000000100100',
            'patient_name' => 'TEST, PATIENT',
            'room_ward' => 'Surgical Ward',
            'overall_status' => 'Routing in Progress',
        ]);

        $this->actingAs($cohUser)->post('/transactions', [
            'enccode' => 'ENC-COH-NEW',
            'hospital_number' => '000000100101',
            'patient_name' => 'NEW, PATIENT',
        ])->assertForbidden();

        $this->actingAs($cohUser)->post('/clearance', [
            'enccode' => $tx->enccode,
            'department' => 'Pharmacy',
        ])->assertForbidden();

        $this->actingAs($cohUser)->post('/clearance/reroute', [
            'enccode' => $tx->enccode,
        ])->assertForbidden();

        $this->actingAs($cohUser)->post('/clearance/archive', [
            'enccode' => $tx->enccode,
        ])->assertForbidden();

        $this->actingAs($cohUser)->get('/admin')->assertForbidden();
        $this->actingAs($cohUser)->get('/qmo')->assertForbidden();
    }

    public function test_coh_discharged_report_filters_philhealth_non_philhealth_print_and_csv(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 22, 18, 0, 0, 'Asia/Manila'));
        $this->setUpFakeIhomis();

        $db = DB::connection('ihomis');
        $db->table('htypser')->insert([
            ['tscode' => 'MED', 'tsdesc' => 'Medicine'],
            ['tscode' => 'SUR', 'tsdesc' => 'Surgery'],
        ]);
        $db->table('hward')->insert([
            ['wardcode' => 'MEDML', 'wardname' => 'MEDICAL WARD (MALE)'],
            ['wardcode' => 'FMSUR', 'wardname' => 'SURGICAL WARD (FEMALE)'],
        ]);
        $db->table('hperson')->insert([
            ['hpercode' => '000001', 'patlast' => 'CRUZ', 'patfirst' => 'JUAN', 'patmiddle' => 'SANTOS', 'patsuffix' => null],
            ['hpercode' => '000002', 'patlast' => 'REYES', 'patfirst' => 'ANA', 'patmiddle' => null, 'patsuffix' => null],
            ['hpercode' => '000003', 'patlast' => 'LOPEZ', 'patfirst' => 'MARIA', 'patmiddle' => null, 'patsuffix' => null],
            ['hpercode' => '000004', 'patlast' => 'GOMEZ', 'patfirst' => 'ACTIVE', 'patmiddle' => null, 'patsuffix' => null],
        ]);
        $db->table('henctr')->insert([
            // Discharged PhilHealth NBB (no disnotice='Y' to prove all discharged admissions are captured)
            ['enccode' => 'ENC-D-PHIC', 'hpercode' => '000001', 'encdate' => '2026-12-18 08:00:00', 'toecode' => 'ADM', 'phicclaim' => 'N'],
            // Discharged Non-PhilHealth
            ['enccode' => 'ENC-D-NON', 'hpercode' => '000002', 'encdate' => '2026-12-20 09:00:00', 'toecode' => 'ADM', 'phicclaim' => 'N'],
            // Discharged PhilHealth via phicclaim='Y' from previous month
            ['enccode' => 'ENC-D-NOV', 'hpercode' => '000003', 'encdate' => '2026-11-25 10:00:00', 'toecode' => 'ADM', 'phicclaim' => 'Y'],
            // Still admitted (admstat='A') -> must NOT appear in discharged report
            ['enccode' => 'ENC-ACTIVE', 'hpercode' => '000004', 'encdate' => '2026-12-21 10:00:00', 'toecode' => 'ADM', 'phicclaim' => 'Y'],
        ]);
        $db->table('hadmlog')->insert([
            ['enccode' => 'ENC-D-PHIC', 'hpercode' => '000001', 'admdate' => '2026-12-18 08:00:00', 'disdate' => '2026-12-21 14:00:00', 'admstat' => 'I', 'dispcode' => 'DISCH', 'disnotice' => 'N', 'tscode' => 'MED'],
            ['enccode' => 'ENC-D-NON', 'hpercode' => '000002', 'admdate' => '2026-12-20 09:00:00', 'disdate' => '2026-12-22 10:00:00', 'admstat' => 'I', 'dispcode' => 'DAMA', 'disnotice' => 'Y', 'tscode' => 'SUR'],
            ['enccode' => 'ENC-D-NOV', 'hpercode' => '000003', 'admdate' => '2026-11-25 10:00:00', 'disdate' => '2026-11-28 11:00:00', 'admstat' => 'I', 'dispcode' => 'DISCH', 'disnotice' => 'Y', 'tscode' => 'MED'],
            ['enccode' => 'ENC-ACTIVE', 'hpercode' => '000004', 'admdate' => '2026-12-21 10:00:00', 'disdate' => null, 'admstat' => 'A', 'dispcode' => null, 'disnotice' => 'Y', 'tscode' => 'MED'],
        ]);
        $db->table('hpatcon')->insert([
            ['enccode' => 'ENC-D-PHIC', 'nbb' => 'Y', 'oecbclaim' => 'N'],
        ]);
        $db->table('hpatroom')->insert([
            ['enccode' => 'ENC-D-PHIC', 'wardcode' => 'MEDML', 'patrmstat' => 'I', 'hprdate' => '2026-12-18'],
            ['enccode' => 'ENC-D-NON', 'wardcode' => 'FMSUR', 'patrmstat' => 'I', 'hprdate' => '2026-12-20'],
            ['enccode' => 'ENC-D-NOV', 'wardcode' => 'MEDML', 'patrmstat' => 'I', 'hprdate' => '2026-11-25'],
            ['enccode' => 'ENC-ACTIVE', 'wardcode' => 'MEDML', 'patrmstat' => 'A', 'hprdate' => '2026-12-21'],
        ]);

        $cohUser = User::factory()->create(['department' => 'COH II (Chief of Hospital II)']);

        // Default 'month' period returns December discharged patients only (1 PhilHealth, 1 Non-PhilHealth)
        $this->actingAs($cohUser)
            ->getJson('/coh/discharged-patients?period=month')
            ->assertOk()
            ->assertJsonPath('summary.total', 2)
            ->assertJsonPath('summary.philhealth', 1)
            ->assertJsonPath('summary.non_philhealth', 1)
            ->assertJsonPath('summary.nbb', 1)
            ->assertJsonCount(2, 'records');

        // PhilHealth-only filter
        $this->actingAs($cohUser)
            ->getJson('/coh/discharged-patients?period=month&philhealth=philhealth')
            ->assertOk()
            ->assertJsonPath('filtered_summary.total', 1)
            ->assertJsonPath('records.0.enccode', 'ENC-D-PHIC')
            ->assertJsonPath('records.0.is_philhealth', true)
            ->assertJsonPath('records.0.is_nbb', true);

        // Custom range covering November + December returns all 3 discharged patients
        $this->actingAs($cohUser)
            ->getJson('/coh/discharged-patients?period=custom&date_from=2026-11-01&date_to=2026-12-22')
            ->assertOk()
            ->assertJsonPath('summary.total', 3)
            ->assertJsonPath('summary.philhealth', 2)
            ->assertJsonPath('summary.non_philhealth', 1);

        // Unpaginated print payload (all=1) returns full filtered dataset for in-page print preview
        $this->actingAs($cohUser)
            ->getJson('/coh/discharged-patients?period=custom&date_from=2026-11-01&date_to=2026-12-22&all=1')
            ->assertOk()
            ->assertJsonPath('pagination.per_page', 5000)
            ->assertJsonCount(3, 'records');

        // Printable view renders cleanly
        $this->actingAs($cohUser)
            ->get('/coh/discharged-patients/print?period=month&philhealth=non_philhealth')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Coh/PrintDischargedReport')
                ->where('report.filtered_summary.total', 1)
                ->where('report.records.0.enccode', 'ENC-D-NON')
            );

        // CSV export streams expected rows
        $csvResponse = $this->actingAs($cohUser)
            ->get('/coh/discharged-patients/csv?period=month')
            ->assertOk();

        $csvText = $csvResponse->streamedContent();
        $this->assertStringContainsString('CHIEF OF HOSPITAL II (COH II)', $csvText);
        $this->assertStringContainsString('CRUZ, JUAN S.', $csvText);
        $this->assertStringContainsString('REYES, ANA', $csvText);
        $this->assertStringNotContainsString('GOMEZ, ACTIVE', $csvText);
    }
}
