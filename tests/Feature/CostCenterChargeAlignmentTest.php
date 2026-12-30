<?php

namespace Tests\Feature;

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

class CostCenterChargeAlignmentTest extends TestCase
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
            $table->string('patlast')->nullable();
            $table->string('patfirst')->nullable();
        });
        $schema->create('hadmlog', function (Blueprint $table) {
            $table->string('enccode')->primary();
            $table->string('hpercode');
            $table->string('admdate');
            $table->string('disdate')->nullable();
            $table->string('admstat')->nullable();
        });
        $schema->create('hdocord', function (Blueprint $table) {
            $table->string('enccode');
            $table->string('dodate');
            $table->string('orcode')->nullable();
            $table->string('doctype')->nullable();
            $table->string('proccode')->nullable();
            $table->string('pcchrgcod')->nullable();
            $table->string('estatus')->nullable();
            $table->string('ordcon')->nullable();
            $table->string('orderupd')->nullable();
        });
        $schema->create('hprocm', function (Blueprint $table) {
            $table->string('proccode');
            $table->string('procdesc')->nullable();
        });
        $schema->create('hcharge', function (Blueprint $table) {
            $table->string('chrgcode');
            $table->string('chrgdesc')->nullable();
        });
        $schema->create('hdmhdr', function (Blueprint $table) {
            $table->string('dmdcomb');
            $table->string('dmdctr')->nullable();
            $table->string('grpcode')->nullable();
            $table->string('brandname')->nullable();
        });
        $schema->create('hdruggrp', function (Blueprint $table) {
            $table->string('grpcode');
            $table->string('gencode')->nullable();
        });
        $schema->create('hgen', function (Blueprint $table) {
            $table->string('gencode');
            $table->string('gendesc')->nullable();
        });
        $schema->create('hclass2', function (Blueprint $table) {
            $table->string('cl2comb');
            $table->string('cl1comb')->nullable();
            $table->string('cl2desc')->nullable();
            $table->string('pharmaceutical')->nullable();
        });
        $schema->create('hrxo', function (Blueprint $table) {
            $table->string('enccode');
            $table->string('dodate');
            $table->string('dmdcomb');
            $table->string('estatus')->nullable();
            $table->string('rxostatus')->nullable();
            $table->decimal('qtybal', 10, 2)->default(0);
            $table->decimal('qtyissued', 10, 2)->default(0);
            $table->string('ordcon')->nullable();
            $table->string('orderupd')->nullable();
        });
        $schema->create('hpatchrg', function (Blueprint $table) {
            $table->string('enccode');
            $table->string('pcchrgdte');
            $table->string('chargcode')->nullable();
            $table->string('srcchrg')->nullable();
            $table->string('itemcode')->nullable();
            $table->string('pcstat')->nullable();
            $table->string('deleted_at')->nullable();
        });
        $schema->create('hproc', function (Blueprint $table) {
            $table->string('prikey');
            $table->string('proccode')->nullable();
        });
    }

    public function test_uncharged_eradm_order_does_not_shadow_charged_adm_order_and_repeat_unserved_adm_order_is_preserved(): void
    {
        $user = User::factory()->create(['department' => 'Laboratory']);

        $admEnc = '000031600000000005476611/27/202612:15:00';
        $erEnc = '000031600000000005476611/27/202612:06:48';
        $hpercode = '000000000054766';

        ClearanceTransaction::create([
            'enccode' => $admEnc,
            'hospital_number' => $hpercode,
            'patient_name' => 'VILLACOTE, LOVELYN',
            'room_ward' => 'OB Ward',
            'overall_status' => 'Routing in Progress',
        ]);

        $db = DB::connection('ihomis');
        $db->table('henctr')->insert([
            ['enccode' => $erEnc, 'hpercode' => $hpercode, 'encdate' => '2026-11-27 12:06:48', 'toecode' => 'ERADM', 'encstat' => 'I'],
            ['enccode' => $admEnc, 'hpercode' => $hpercode, 'encdate' => '2026-11-27 12:15:00', 'toecode' => 'ADM', 'encstat' => 'A'],
        ]);
        $db->table('hadmlog')->insert([
            'enccode' => $admEnc,
            'hpercode' => $hpercode,
            'admdate' => '2026-11-27 12:15:00',
            'disdate' => null,
        ]);
        $db->table('hprocm')->insert([
            ['proccode' => 'LAB537', 'procdesc' => 'URINALYSIS (0154)'],
            ['proccode' => 'LABOR00486', 'procdesc' => 'CBC (CONSIGNMENT)'],
            ['proccode' => 'LAB999', 'procdesc' => 'SERUM ELECTROLYTES'],
        ]);

        $db->table('hdocord')->insert([
            // Uncharged ERADM order (should be skipped for admitted Ward patient)
            ['enccode' => $erEnc, 'dodate' => '2026-11-27 13:27:31', 'orcode' => 'LABOR', 'proccode' => 'LAB537', 'pcchrgcod' => null, 'estatus' => 'U', 'ordcon' => 'NEWOR', 'orderupd' => 'ACTIV'],
            // Charged, served ADM order
            ['enccode' => $admEnc, 'dodate' => '2026-11-27 16:34:28', 'orcode' => 'LABOR', 'proccode' => 'LAB537', 'pcchrgcod' => 'L26-025778', 'estatus' => 'S', 'ordcon' => 'NEWOR', 'orderupd' => 'ACTIV'],
            // Repeat ADM order: older served, newer unserved -> must remain UNSERVED
            ['enccode' => $admEnc, 'dodate' => '2026-11-27 12:23:38', 'orcode' => 'LABO2', 'proccode' => 'LABOR00486', 'pcchrgcod' => 'L26-025758', 'estatus' => 'S', 'ordcon' => 'NEWOR', 'orderupd' => 'ACTIV'],
            ['enccode' => $admEnc, 'dodate' => '2026-11-28 08:00:00', 'orcode' => 'LABO2', 'proccode' => 'LABOR00486', 'pcchrgcod' => null, 'estatus' => 'U', 'ordcon' => 'NEWOR', 'orderupd' => 'ACTIV'],
            // Charged ERADM order that is still unserved -> must remain UNSERVED
            ['enccode' => $erEnc, 'dodate' => '2026-11-27 12:10:00', 'orcode' => 'LABOR', 'proccode' => 'LAB999', 'pcchrgcod' => 'L26-025700', 'estatus' => 'U', 'ordcon' => 'NEWOR', 'orderupd' => 'ACTIV'],
            // Cancelled order -> must be excluded
            ['enccode' => $admEnc, 'dodate' => '2026-11-27 15:00:00', 'orcode' => 'LABOR', 'proccode' => 'LAB999', 'pcchrgcod' => null, 'estatus' => 'C', 'ordcon' => 'CANOR', 'orderupd' => 'INACT'],
        ]);

        $response = $this->actingAs($user)
            ->getJson('/clearance-data/fetch?enccode=' . urlencode($admEnc));

        $response->assertOk();
        $labOrders = collect($response->json('labOrders'))->keyBy('item_description');

        $this->assertEquals('S', $labOrders['URINALYSIS (0154)']['status']);
        $this->assertEquals('U', $labOrders['CBC (CONSIGNMENT)']['status']);
        $this->assertEquals('U', $labOrders['SERUM ELECTROLYTES']['status']);
        $this->assertCount(3, $labOrders);
    }

    public function test_charge_classification_and_partial_pharmacy_status_work_correctly(): void
    {
        $user = User::factory()->create(['department' => 'Pharmacy']);
        $enc = 'ENC-PHARMA-001';
        $hpercode = '000000000099901';

        ClearanceTransaction::create([
            'enccode' => $enc,
            'hospital_number' => $hpercode,
            'patient_name' => 'TEST, PATIENT',
            'room_ward' => 'Medical Ward',
            'overall_status' => 'Routing in Progress',
        ]);

        $db = DB::connection('ihomis');
        $db->table('henctr')->insert([
            'enccode' => $enc,
            'hpercode' => $hpercode,
            'encdate' => '2026-12-01 08:00:00',
            'toecode' => 'ADM',
            'encstat' => 'A',
        ]);
        $db->table('hadmlog')->insert([
            'enccode' => $enc,
            'hpercode' => $hpercode,
            'admdate' => '2026-12-01 08:00:00',
            'disdate' => null,
        ]);

        $db->table('hdmhdr')->insert([
            ['dmdcomb' => 'DRUG01', 'dmdctr' => '01', 'grpcode' => 'G1', 'brandname' => 'AMOXICILLIN'],
            ['dmdcomb' => 'DRUG02', 'dmdctr' => '01', 'grpcode' => 'G1', 'brandname' => 'PARACETAMOL'],
            ['dmdcomb' => 'DRUG03', 'dmdctr' => '01', 'grpcode' => 'G1', 'brandname' => 'CANCELLED MED'],
        ]);

        $db->table('hrxo')->insert([
            ['enccode' => $enc, 'dodate' => '2026-12-01 09:00:00', 'dmdcomb' => 'DRUG01', 'estatus' => 'P', 'rxostatus' => 'A', 'qtybal' => 2, 'qtyissued' => 1, 'ordcon' => 'NEWOR', 'orderupd' => 'ACTIV'],
            ['enccode' => $enc, 'dodate' => '2026-12-01 09:05:00', 'dmdcomb' => 'DRUG02', 'estatus' => 'S', 'rxostatus' => 'A', 'qtybal' => 0, 'qtyissued' => 3, 'ordcon' => 'SERV', 'orderupd' => 'ACTIV'],
            ['enccode' => $enc, 'dodate' => '2026-12-01 09:10:00', 'dmdcomb' => 'DRUG03', 'estatus' => 'U', 'rxostatus' => 'A', 'qtybal' => 1, 'qtyissued' => 0, 'ordcon' => 'CANOR', 'orderupd' => 'INACT'],
        ]);

        $db->table('hcharge')->insert([
            ['chrgcode' => 'DRUM1', 'chrgdesc' => 'Oxygen (Consignment)'],
            ['chrgcode' => 'MISC', 'chrgdesc' => 'Miscellaneous'],
            ['chrgcode' => 'DRUMF', 'chrgdesc' => 'Medical Supplies (Consignment)'],
            ['chrgcode' => 'DRUME', 'chrgdesc' => 'Drugs and Medicine'],
        ]);

        $db->table('hpatchrg')->insert([
            ['enccode' => $enc, 'pcchrgdte' => '2026-12-01 10:00:00', 'chargcode' => 'DRUM1', 'itemcode' => '018250 0003', 'pcstat' => 'A', 'deleted_at' => null],
            ['enccode' => $enc, 'pcchrgdte' => '2026-12-01 10:01:00', 'chargcode' => 'MISC', 'itemcode' => 'ERFEE', 'pcstat' => 'A', 'deleted_at' => null],
            ['enccode' => $enc, 'pcchrgdte' => '2026-12-01 10:02:00', 'chargcode' => 'DRUMF', 'itemcode' => 'SUP001', 'pcstat' => 'A', 'deleted_at' => null],
            ['enccode' => $enc, 'pcchrgdte' => '2026-12-01 10:03:00', 'chargcode' => 'DRUME', 'itemcode' => 'DRUG02', 'pcstat' => 'A', 'deleted_at' => null],
            ['enccode' => $enc, 'pcchrgdte' => '2026-12-01 10:04:00', 'chargcode' => 'DRUME', 'itemcode' => 'DRUG01', 'pcstat' => 'V', 'deleted_at' => null],
        ]);

        $response = $this->actingAs($user)
            ->getJson('/clearance-data/fetch?enccode=' . urlencode($enc))
            ->assertOk();

        $pharma = $response->json('pharmacyOrders');
        $cardio = $response->json('cardioOrders');
        $csr = $response->json('csrOrders');

        $this->assertCount(3, $pharma);
        $this->assertEquals('P', $pharma[1]['status']);
        $this->assertStringContainsString('(PARTIAL)', $pharma[1]['item_description']);
        $this->assertEquals('S', $pharma[0]['status']);

        $pharmaDescs = array_column($pharma, 'item_description');
        $this->assertFalse(collect($pharmaDescs)->contains(fn ($d) => str_contains($d, 'OXYGEN')));
        $this->assertFalse(collect($pharmaDescs)->contains(fn ($d) => str_contains($d, 'ERFEE')));
        $this->assertFalse(collect($pharmaDescs)->contains(fn ($d) => str_contains($d, 'CANCELLED')));

        $this->assertCount(1, $cardio);
        $this->assertStringContainsString('OXYGEN', $cardio[0]['item_description']);

        $this->assertCount(1, $csr);
        $this->assertStringContainsString('SUP001', $csr[0]['item_description']);
    }

    public function test_post_clearance_unserved_order_reopens_patient_into_pending_queue(): void
    {
        $pharmaUser = User::factory()->create(['department' => 'Pharmacy']);
        $enc = 'ENC-POST-001';
        $hpercode = '000000000099902';

        ClearanceTransaction::create([
            'enccode' => $enc,
            'hospital_number' => $hpercode,
            'patient_name' => 'BERNABE, SOFIA',
            'room_ward' => 'OB Ward',
            'overall_status' => 'Routing in Progress',
        ]);

        $log = ClearanceLog::create([
            'enccode' => $enc,
            'department' => 'Pharmacy',
            'user_id' => $pharmaUser->id,
        ]);
        $log->created_at = now('Asia/Manila')->subHour();
        $log->save();

        $db = DB::connection('ihomis');
        $db->table('henctr')->insert([
            'enccode' => $enc,
            'hpercode' => $hpercode,
            'encdate' => now('Asia/Manila')->subHours(5)->format('Y-m-d H:i:s'),
            'toecode' => 'ADM',
            'encstat' => 'A',
        ]);
        $db->table('hadmlog')->insert([
            'enccode' => $enc,
            'hpercode' => $hpercode,
            'admdate' => now('Asia/Manila')->subHours(5)->format('Y-m-d H:i:s'),
            'disdate' => null,
        ]);
        $db->table('hdmhdr')->insert([
            'dmdcomb' => 'PYTO01',
            'dmdctr' => '01',
            'grpcode' => 'G1',
            'brandname' => 'PYTOCARE(UNIQURE)',
        ]);
        $db->table('hrxo')->insert([
            'enccode' => $enc,
            'dodate' => now('Asia/Manila')->subMinutes(10)->format('Y-m-d H:i:s'),
            'dmdcomb' => 'PYTO01',
            'estatus' => 'U',
            'rxostatus' => 'A',
            'qtybal' => 1,
            'qtyissued' => 0,
            'ordcon' => 'NEWOR',
            'orderupd' => '',
        ]);

        $this->actingAs($pharmaUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/CostCenter')
                ->has('pendingPatients', 1)
                ->where('pendingPatients.0.enccode', $enc)
                ->has('historyPatients', 0)
            );

        $this->assertDatabaseMissing('clearance_logs', [
            'enccode' => $enc,
            'department' => 'Pharmacy',
        ]);
    }

    public function test_ward_transaction_routed_under_eradm_still_ignores_uncharged_eradm_orders_when_adm_exists(): void
    {
        $user = User::factory()->create(['department' => 'Laboratory']);

        $erEnc = '000031600000000005569012/07/202601:50:40';
        $admEnc = '000031600000000005569012/07/202601:30:00';
        $hpercode = '000000000055690';

        ClearanceTransaction::create([
            'enccode' => $erEnc,
            'hospital_number' => $hpercode,
            'patient_name' => 'MATILLANO, KHILLA',
            'room_ward' => 'OB Ward',
            'overall_status' => 'Routing in Progress',
        ]);

        $db = DB::connection('ihomis');
        $db->table('henctr')->insert([
            ['enccode' => $erEnc, 'hpercode' => $hpercode, 'encdate' => '2026-12-07 01:50:40', 'toecode' => 'ERADM', 'encstat' => 'I'],
            ['enccode' => $admEnc, 'hpercode' => $hpercode, 'encdate' => '2026-12-07 01:30:00', 'toecode' => 'ADM', 'encstat' => 'A'],
        ]);
        $db->table('hadmlog')->insert([
            'enccode' => $admEnc,
            'hpercode' => $hpercode,
            'admdate' => '2026-12-07 01:30:00',
            'disdate' => null,
            'admstat' => 'A',
        ]);
        $db->table('hprocm')->insert([
            ['proccode' => 'LABOR00486', 'procdesc' => 'CBC (CONSIGNMENT)'],
            ['proccode' => 'LABOR500', 'procdesc' => 'BLOOD TYPING (0073)'],
        ]);
        $db->table('hdocord')->insert([
            ['enccode' => $erEnc, 'dodate' => '2026-12-07 01:59:51', 'orcode' => 'LABO2', 'proccode' => 'LABOR00486', 'pcchrgcod' => null, 'estatus' => 'U', 'ordcon' => 'NEWOR', 'orderupd' => 'ACTIV'],
            ['enccode' => $erEnc, 'dodate' => '2026-12-07 01:59:51', 'orcode' => 'LABOR', 'proccode' => 'LABOR500', 'pcchrgcod' => null, 'estatus' => 'U', 'ordcon' => 'NEWOR', 'orderupd' => 'ACTIV'],
            ['enccode' => $admEnc, 'dodate' => '2026-12-07 02:58:51', 'orcode' => 'LABO2', 'proccode' => 'LABOR00486', 'pcchrgcod' => 'L26-026505', 'estatus' => 'S', 'ordcon' => 'NEWOR', 'orderupd' => 'ACTIV'],
            ['enccode' => $admEnc, 'dodate' => '2026-12-07 02:58:51', 'orcode' => 'LABOR', 'proccode' => 'LABOR500', 'pcchrgcod' => 'L26-026505', 'estatus' => 'S', 'ordcon' => 'NEWOR', 'orderupd' => 'ACTIV'],
        ]);

        $response = $this->actingAs($user)
            ->getJson('/clearance-data/fetch?enccode=' . urlencode($erEnc))
            ->assertOk();

        $labOrders = collect($response->json('labOrders'))->keyBy('item_description');
        $this->assertCount(2, $labOrders);
        $this->assertEquals('S', $labOrders['CBC (CONSIGNMENT)']['status']);
        $this->assertEquals('S', $labOrders['BLOOD TYPING (0073)']['status']);
    }

    public function test_admitted_ward_lookup_prefers_current_adm_encounter_over_newer_eradm_timestamp(): void
    {
        $hpercode = '000000000055690';
        $erEnc = '000031600000000005569012/07/202601:50:40';
        $admEnc = '000031600000000005569012/07/202601:30:00';
        $oldAdmEnc = '000031600000000005569001/20/202208:20:00';

        $db = DB::connection('ihomis');
        $db->table('hperson')->insert([
            'hpercode' => $hpercode,
            'patlast' => 'MATILLANO',
            'patfirst' => 'KHILLA',
        ]);
        $db->table('henctr')->insert([
            ['enccode' => $erEnc, 'hpercode' => $hpercode, 'encdate' => '2026-12-07 01:50:40', 'toecode' => 'ERADM', 'encstat' => 'I'],
            ['enccode' => $admEnc, 'hpercode' => $hpercode, 'encdate' => '2026-12-07 01:30:00', 'toecode' => 'ADM', 'encstat' => 'A'],
            ['enccode' => $oldAdmEnc, 'hpercode' => $hpercode, 'encdate' => '2022-01-20 08:20:00', 'toecode' => 'ADM', 'encstat' => 'I'],
        ]);
        $db->table('hadmlog')->insert([
            ['enccode' => $admEnc, 'hpercode' => $hpercode, 'admdate' => '2026-12-07 01:30:00', 'disdate' => null, 'admstat' => 'A'],
            ['enccode' => $oldAdmEnc, 'hpercode' => $hpercode, 'admdate' => '2022-01-20 08:20:00', 'disdate' => '2022-01-22 15:30:00', 'admstat' => 'I'],
        ]);

        // OB Ward lookup prefers the active ADM encounter despite ERADM having a newer encdate
        $obLookup = \App\Http\Controllers\ClearanceController::lookupPatientForRouting($hpercode, 'OB Ward');
        $this->assertEquals($admEnc, $obLookup['patient']['enccode']);

        // Emergency Room lookup still gets the latest ERADM encounter
        $erLookup = \App\Http\Controllers\ClearanceController::lookupPatientForRouting($hpercode, 'Emergency Room');
        $this->assertEquals($erEnc, $erLookup['patient']['enccode']);

        // Even if the current ADM encounter was just discharged before routing, OB Ward still picks it
        $db->table('hadmlog')->where('enccode', $admEnc)->update([
            'admstat' => 'I',
            'disdate' => '2026-12-10 10:00:00',
        ]);
        $dischargedAdmLookup = \App\Http\Controllers\ClearanceController::lookupPatientForRouting($hpercode, 'OB Ward');
        $this->assertEquals($admEnc, $dischargedAdmLookup['patient']['enccode']);

        // If no current ADM exists, a years-old discharged ADM must not override a new ERADM encounter
        $db->table('hadmlog')->where('enccode', $admEnc)->delete();
        $db->table('henctr')->where('enccode', $admEnc)->delete();
        $fallbackLookup = \App\Http\Controllers\ClearanceController::lookupPatientForRouting($hpercode, 'OB Ward');
        $this->assertEquals($erEnc, $fallbackLookup['patient']['enccode']);
    }

    public function test_prescription_status_r_does_not_shadow_served_order_or_reopen_cleared_department(): void
    {
        $radioUser = User::factory()->create(['department' => 'Radiology']);
        $enc = '000031600000000011910712/13/202616:37:57';
        $hpercode = '000000000119107';

        ClearanceTransaction::create([
            'enccode' => $enc,
            'hospital_number' => $hpercode,
            'patient_name' => 'DE DIOS, MICHAEL',
            'room_ward' => 'Emergency Room',
            'overall_status' => 'Routing in Progress',
        ]);

        $log = ClearanceLog::create([
            'enccode' => $enc,
            'department' => 'Radiology',
            'user_id' => $radioUser->id,
        ]);
        $log->created_at = now('Asia/Manila')->subHours(2);
        $log->save();

        $db = DB::connection('ihomis');
        $db->table('henctr')->insert([
            'enccode' => $enc,
            'hpercode' => $hpercode,
            'encdate' => now('Asia/Manila')->subHours(3)->format('Y-m-d H:i:s'),
            'toecode' => 'ER',
            'encstat' => 'I',
        ]);
        $db->table('hprocm')->insert([
            ['proccode' => 'RADIO00018', 'procdesc' => 'Chest PA Adult(Consignment)0048'],
            ['proccode' => 'RADIO06934', 'procdesc' => 'KUB ULTRASOUND'],
        ]);
        $db->table('hdocord')->insert([
            // Older Prescription (R) order + newer Served (S) order -> Served must win
            ['enccode' => $enc, 'dodate' => now('Asia/Manila')->subHours(2)->format('Y-m-d H:i:s'), 'orcode' => 'RAD3', 'proccode' => 'RADIO00018', 'pcchrgcod' => null, 'estatus' => 'R', 'ordcon' => 'NEWOR', 'orderupd' => 'ACTIV'],
            ['enccode' => $enc, 'dodate' => now('Asia/Manila')->subHour()->format('Y-m-d H:i:s'), 'orcode' => 'RAD3', 'proccode' => 'RADIO00018', 'pcchrgcod' => 'R26-015669', 'estatus' => 'S', 'ordcon' => 'NEWOR', 'orderupd' => 'ACTIV'],
            // Standalone Prescription (R) order placed after clearing -> stays R and does not reopen clearance
            ['enccode' => $enc, 'dodate' => now('Asia/Manila')->subMinutes(10)->format('Y-m-d H:i:s'), 'orcode' => 'RAD3', 'proccode' => 'RADIO06934', 'pcchrgcod' => null, 'estatus' => 'R', 'ordcon' => 'NEWOR', 'orderupd' => 'ACTIV'],
        ]);
        $db->table('hdmhdr')->insert([
            'dmdcomb' => 'RX001',
            'dmdctr' => '01',
            'grpcode' => 'G1',
            'brandname' => 'CEFUROXIME 500MG',
        ]);
        $db->table('hrxo')->insert([
            'enccode' => $enc,
            'dodate' => now('Asia/Manila')->subMinutes(15)->format('Y-m-d H:i:s'),
            'dmdcomb' => 'RX001',
            'estatus' => 'R',
            'rxostatus' => 'A',
            'qtybal' => 4,
            'qtyissued' => 0,
            'ordcon' => 'NEWOR',
            'orderupd' => null,
        ]);

        $response = $this->actingAs($radioUser)
            ->getJson('/clearance-data/fetch?enccode=' . urlencode($enc))
            ->assertOk();

        $radioOrders = collect($response->json('radioOrders'))->keyBy('item_description');
        $this->assertEquals('S', $radioOrders['CHEST PA ADULT(CONSIGNMENT)0048']['status']);
        $this->assertEquals('R', $radioOrders['KUB ULTRASOUND']['status']);

        $pharmacyOrders = collect($response->json('pharmacyOrders'))->keyBy('item_description');
        $this->assertEquals('R', $pharmacyOrders['CEFUROXIME 500MG']['status']);

        // Radiology must remain in history (not reopened by the post-clearance Prescription order)
        $this->actingAs($radioUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/CostCenter')
                ->has('pendingPatients', 0)
                ->has('historyPatients', 1)
                ->where('historyPatients.0.enccode', $enc)
            );
    }

    public function test_drug_master_prescriptions_and_pharmacy_iv_charges_route_to_pharmacy_instead_of_csr(): void
    {
        $user = User::factory()->create(['department' => 'Pharmacy']);
        $enc = 'ENC-IVFLUID-001';
        $hpercode = '000000000124846';

        ClearanceTransaction::create([
            'enccode' => $enc,
            'hospital_number' => $hpercode,
            'patient_name' => 'BANTILLO, KYLIE DHINE',
            'room_ward' => 'Pedia Ward',
            'overall_status' => 'Routing in Progress',
        ]);

        $db = DB::connection('ihomis');
        $db->table('henctr')->insert([
            'enccode' => $enc,
            'hpercode' => $hpercode,
            'encdate' => '2026-12-27 10:45:00',
            'toecode' => 'ADM',
            'encstat' => 'A',
        ]);
        $db->table('hadmlog')->insert([
            'enccode' => $enc,
            'hpercode' => $hpercode,
            'admdate' => '2026-12-27 10:45:00',
            'disdate' => null,
        ]);

        $db->table('hdmhdr')->insert([
            ['dmdcomb' => '000000002554', 'dmdctr' => '1', 'grpcode' => 'G1', 'brandname' => 'D5 0.3 NaCL'],
            ['dmdcomb' => '000000002551', 'dmdctr' => '1', 'grpcode' => 'G1', 'brandname' => 'D5 Water'],
            ['dmdcomb' => '000000002542', 'dmdctr' => '1', 'grpcode' => 'G1', 'brandname' => 'PNSS 1L'],
            ['dmdcomb' => '000000003295', 'dmdctr' => '1', 'grpcode' => 'G1', 'brandname' => 'EUROMED'],
            ['dmdcomb' => '000000000255', 'dmdctr' => '1', 'grpcode' => 'G1', 'brandname' => 'D5 IMB'],
        ]);

        $db->table('hrxo')->insert([
            ['enccode' => $enc, 'dodate' => '2026-12-29 08:38:21', 'dmdcomb' => '000000002554', 'estatus' => 'U', 'rxostatus' => 'A', 'qtybal' => 60, 'qtyissued' => 0, 'ordcon' => 'NEWOR', 'orderupd' => null],
            ['enccode' => $enc, 'dodate' => '2026-12-29 08:40:00', 'dmdcomb' => '000000002551', 'estatus' => 'S', 'rxostatus' => 'A', 'qtybal' => 0, 'qtyissued' => 1, 'ordcon' => 'SERV', 'orderupd' => null],
            ['enccode' => $enc, 'dodate' => '2026-12-29 08:41:00', 'dmdcomb' => '000000002542', 'estatus' => 'S', 'rxostatus' => 'A', 'qtybal' => 0, 'qtyissued' => 1, 'ordcon' => 'SERV', 'orderupd' => null],
            ['enccode' => $enc, 'dodate' => '2026-12-29 08:42:00', 'dmdcomb' => '000000003295', 'estatus' => 'S', 'rxostatus' => 'A', 'qtybal' => 0, 'qtyissued' => 1, 'ordcon' => 'SERV', 'orderupd' => null],
        ]);

        $db->table('hclass2')->insert([
            ['cl2comb' => '018261076', 'cl1comb' => '018261', 'cl2desc' => 'DISPOSABLE UNDER PADS(BEROVAN)', 'pharmaceutical' => 'N'],
            ['cl2comb' => '01813000001', 'cl1comb' => '018130', 'cl2desc' => 'Blood Set', 'pharmaceutical' => 'N'],
        ]);

        $db->table('hcharge')->insert([
            ['chrgcode' => 'DRUME', 'chrgdesc' => 'Drugs and Medicine'],
            ['chrgcode' => 'DRUMF', 'chrgdesc' => 'Medical Supplies (Consignment)'],
            ['chrgcode' => 'HOSPS', 'chrgdesc' => 'Supplies Pharmacy'],
            ['chrgcode' => 'DRUM1', 'chrgdesc' => 'Oxygen (Consignment)'],
        ]);

        $db->table('hpatchrg')->insert([
            ['enccode' => $enc, 'pcchrgdte' => '2026-12-29 09:00:00', 'chargcode' => 'DRUME', 'itemcode' => '0000000002551', 'pcstat' => 'A', 'deleted_at' => null],
            ['enccode' => $enc, 'pcchrgdte' => '2026-12-29 09:01:00', 'chargcode' => 'DRUMF', 'itemcode' => '018261076', 'pcstat' => 'A', 'deleted_at' => null],
            ['enccode' => $enc, 'pcchrgdte' => '2026-12-29 09:02:00', 'chargcode' => 'HOSPS', 'itemcode' => '01813000001', 'pcstat' => 'A', 'deleted_at' => null],
            ['enccode' => $enc, 'pcchrgdte' => '2026-12-29 09:03:00', 'chargcode' => 'DRUM1', 'itemcode' => '0182500003', 'pcstat' => 'A', 'deleted_at' => null],
        ]);

        $response = $this->actingAs($user)
            ->getJson('/clearance-data/fetch?enccode=' . urlencode($enc))
            ->assertOk();

        $pharma = collect($response->json('pharmacyOrders'));
        $csr = collect($response->json('csrOrders'));
        $cardio = collect($response->json('cardioOrders'));

        $pharmaDescs = $pharma->pluck('item_description')->all();
        $csrDescs = $csr->pluck('item_description')->all();

        $this->assertContains('D5 0.3 NACL', $pharmaDescs);
        $this->assertContains('D5 WATER', $pharmaDescs);
        $this->assertContains('PNSS 1L', $pharmaDescs);
        $this->assertContains('EUROMED', $pharmaDescs);
        $this->assertContains('D5 IMB (DRUGS AND MEDICINE)', $pharmaDescs);
        $this->assertEquals('U', $pharma->firstWhere('item_description', 'D5 0.3 NACL')['status']);

        $this->assertCount(2, $csr);
        $this->assertContains('DISPOSABLE UNDER PADS(BEROVAN) (MEDICAL SUPPLIES (CONSIGNMENT))', $csrDescs);
        $this->assertContains('BLOOD SET (SUPPLIES PHARMACY)', $csrDescs);

        $this->assertCount(1, $cardio);
        $this->assertStringContainsString('OXYGEN', $cardio->first()['item_description']);
    }

    public function test_csr_supplies_including_spriv_4supp_and_srcchrg_csr_appear_in_csr_while_hpriv_stays_in_pharmacy(): void
    {
        $csrUser = User::factory()->create(['department' => 'CSR']);
        $enc = 'ENC-CSR-SUPPLIES-001';
        $hpercode = '000000000124899';

        ClearanceTransaction::create([
            'enccode' => $enc,
            'hospital_number' => $hpercode,
            'patient_name' => 'DELA CRUZ, JUAN',
            'room_ward' => 'Medical Ward',
            'overall_status' => 'Routing in Progress',
        ]);

        $db = DB::connection('ihomis');
        $db->table('henctr')->insert([
            'enccode' => $enc,
            'hpercode' => $hpercode,
            'encdate' => '2026-12-28 08:00:00',
            'toecode' => 'ADM',
            'encstat' => 'A',
        ]);
        $db->table('hadmlog')->insert([
            'enccode' => $enc,
            'hpercode' => $hpercode,
            'admdate' => '2026-12-28 08:00:00',
            'disdate' => null,
        ]);

        $db->table('hcharge')->insert([
            ['chrgcode' => 'SPRIV', 'chrgdesc' => 'Excess - Supplies/CSR/OR'],
            ['chrgcode' => 'OTH-X', 'chrgdesc' => 'Excess - Others'],
            ['chrgcode' => 'HPRIV', 'chrgdesc' => 'Excess - Supplies/Pharmacy'],
        ]);

        $db->table('hpatchrg')->insert([
            ['enccode' => $enc, 'pcchrgdte' => '2026-12-28 09:00:00', 'chargcode' => 'SPRIV', 'srcchrg' => 'WARD', 'itemcode' => 'SPRIV', 'pcstat' => 'A', 'deleted_at' => null],
            ['enccode' => $enc, 'pcchrgdte' => '2026-12-28 09:01:00', 'chargcode' => 'OTH-X', 'srcchrg' => 'CSR', 'itemcode' => 'PRO14', 'pcstat' => 'A', 'deleted_at' => null],
            ['enccode' => $enc, 'pcchrgdte' => '2026-12-28 09:02:00', 'chargcode' => '4Supp', 'srcchrg' => 'CSR', 'itemcode' => 'ITEM4S', 'pcstat' => 'A', 'deleted_at' => null],
            ['enccode' => $enc, 'pcchrgdte' => '2026-12-28 09:03:00', 'chargcode' => 'HPRIV', 'srcchrg' => 'WARD', 'itemcode' => 'HPRIV', 'pcstat' => 'A', 'deleted_at' => null],
        ]);

        $response = $this->actingAs($csrUser)
            ->getJson('/clearance-data/fetch?enccode=' . urlencode($enc))
            ->assertOk();

        $csrDescs = collect($response->json('csrOrders'))->pluck('item_description')->all();
        $pharmaDescs = collect($response->json('pharmacyOrders'))->pluck('item_description')->all();
        $orOrders = $response->json('orOrders');

        $this->assertCount(3, $csrDescs);
        $this->assertContains('SPRIV (EXCESS - SUPPLIES/CSR/OR)', $csrDescs);
        $this->assertContains('PRO14 (EXCESS - OTHERS)', $csrDescs);
        $this->assertContains('ITEM4S', $csrDescs);
        $this->assertEmpty($orOrders);

        $this->assertCount(1, $pharmaDescs);
        $this->assertContains('HPRIV (EXCESS - SUPPLIES/PHARMACY)', $pharmaDescs);

        // Verify Clearance/Index Inertia payload also receives csrOrders
        $this->actingAs($csrUser)
            ->get('/clearance-data/fetch?enccode=' . urlencode($enc))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Clearance/Index')
                ->has('csrOrders', 3)
            );
    }
}
