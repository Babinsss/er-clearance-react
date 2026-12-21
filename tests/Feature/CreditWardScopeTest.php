<?php

namespace Tests\Feature;

use App\Http\Controllers\BillingController;
use App\Models\ClearanceLog;
use App\Models\ClearanceTransaction;
use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CreditWardScopeTest extends TestCase
{
    use RefreshDatabase;

    private function seedCreditDepartment(): void
    {
        Department::updateOrCreate(
            ['name' => 'Credit and Collection'],
            ['category' => 'Cost Center', 'is_24_7' => true]
        );
    }

    public function test_credit_and_collection_sees_veterans_and_other_admitted_wards_containing_er_substring(): void
    {
        $this->seedCreditDepartment();
        $creditUser = User::factory()->create(['department' => 'Credit and Collection']);

        $admittedWards = [
            'ENC-VET-01' => 'Veterans Ward',
            'ENC-MAT-01' => 'Maternity Ward',
            'ENC-GER-01' => 'Geriatric Ward',
            'ENC-SURG-01' => 'Surgical Ward',
            'ENC-OB-01' => 'OB Ward',
        ];

        foreach ($admittedWards as $enccode => $ward) {
            ClearanceTransaction::create([
                'enccode' => $enccode,
                'hospital_number' => '000000132039',
                'patient_name' => 'DEITA, VICTORIANO',
                'room_ward' => $ward,
                'overall_status' => 'Routing in Progress',
            ]);
        }

        // Non-admitted wards must stay excluded from Credit and Collection
        foreach ([
            'ENC-ER-01' => 'Emergency Room',
            'ENC-ER-02' => 'ER',
            'ENC-OPD-01' => 'Outpatient',
            'ENC-OPD-02' => 'OPD',
            'ENC-HDU-01' => 'Hemodialysis Ward',
        ] as $enccode => $ward) {
            ClearanceTransaction::create([
                'enccode' => $enccode,
                'hospital_number' => '000000999000',
                'patient_name' => 'EXCLUDED, PATIENT',
                'room_ward' => $ward,
                'overall_status' => 'Routing in Progress',
            ]);
        }

        $this->actingAs($creditUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/CostCenter')
                ->where('department', 'Credit and Collection')
                ->has('pendingPatients', count($admittedWards))
                ->where('pendingPatients', function ($patients) use ($admittedWards) {
                    $returned = collect($patients)->pluck('enccode')->sort()->values()->all();
                    $expected = collect(array_keys($admittedWards))->sort()->values()->all();
                    return $returned === $expected;
                })
            );
    }

    public function test_credit_and_collection_history_includes_cleared_and_archived_veterans_ward_patient(): void
    {
        $this->seedCreditDepartment();
        $creditUser = User::factory()->create(['department' => 'Credit and Collection']);
        $adminUser = User::factory()->create(['department' => 'ICT / Admin']);

        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-VET-HIST-01',
            'hospital_number' => '000000000132039',
            'patient_name' => 'DEITA, VICTORIANO',
            'room_ward' => 'Veterans Ward',
            'overall_status' => 'Archived',
        ]);

        ClearanceLog::create([
            'enccode' => $tx->enccode,
            'department' => 'Credit and Collection',
            'user_id' => $adminUser->id,
        ]);

        $this->assertContains('Credit and Collection', BillingController::getRequiredDepartmentsForWard($tx->room_ward));

        $this->actingAs($creditUser)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/CostCenter')
                ->has('pendingPatients', 0)
                ->has('historyPatients', 1)
                ->where('historyPatients.0.enccode', $tx->enccode)
                ->where('historyPatients.0.ward', 'Veterans Ward')
            );
    }
}
