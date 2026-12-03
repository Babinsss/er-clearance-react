<?php

namespace Tests\Feature;

use App\Models\ClearanceTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthorizationHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_unprivileged_ward_cannot_access_credit_promissory_or_archive_routes(): void
    {
        $wardUser = User::factory()->create(['department' => 'Medical Ward']);

        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-AUTH-001',
            'hospital_number' => '000000990001',
            'patient_name' => 'DOE, JANE',
            'room_ward' => 'Medical Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Cleared',
        ]);

        $this->actingAs($wardUser)->getJson('/credit-promissory/notes')->assertForbidden();
        $this->actingAs($wardUser)->postJson('/credit-promissory/notes', [
            'patient_name' => 'DOE, JANE',
            'sheet_category' => 'daily trans  2026',
        ])->assertForbidden();
        $this->actingAs($wardUser)->post('/clearance/archive', ['enccode' => $tx->enccode])->assertForbidden();
        $this->actingAs($wardUser)->post('/clearance', [
            'enccode' => $tx->enccode,
            'department' => 'Pharmacy',
        ])->assertForbidden();
    }

    public function test_billing_can_read_credit_promissory_but_cannot_mutate_and_credit_staff_can_manage(): void
    {
        $billingUser = User::factory()->create(['department' => 'Billing & Claims']);
        $creditUser = User::factory()->create(['department' => 'Credit and Collection']);

        $this->actingAs($billingUser)->getJson('/credit-promissory/notes')->assertOk();
        $this->actingAs($billingUser)->postJson('/credit-promissory/notes', [
            'patient_name' => 'DOE, JANE',
            'sheet_category' => 'daily trans  2026',
        ])->assertForbidden();

        $this->actingAs($creditUser)->postJson('/credit-promissory/notes', [
            'patient_name' => 'DOE, JANE',
            'sheet_category' => 'daily trans  2026',
        ])->assertCreated();
    }

    public function test_cancelled_transaction_cannot_be_cleared_or_archived(): void
    {
        $pharmaUser = User::factory()->create(['department' => 'Pharmacy']);
        $billingUser = User::factory()->create(['department' => 'Billing & Claims']);

        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-AUTH-002',
            'hospital_number' => '000000990002',
            'patient_name' => 'DOE, JOHN',
            'room_ward' => 'Emergency Room',
            'disposition' => 'Improved',
            'overall_status' => 'Cancelled',
        ]);

        $this->actingAs($pharmaUser)
            ->post('/clearance', ['enccode' => $tx->enccode, 'department' => 'Pharmacy'])
            ->assertSessionHasErrors('clearance');

        $this->actingAs($billingUser)
            ->post('/clearance/archive', ['enccode' => $tx->enccode])
            ->assertSessionHasErrors('archive');

        $this->assertDatabaseMissing('clearance_logs', ['enccode' => $tx->enccode]);
        $this->assertSame('Cancelled', $tx->fresh()->overall_status);
    }
}
