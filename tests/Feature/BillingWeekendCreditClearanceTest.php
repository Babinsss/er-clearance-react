<?php

namespace Tests\Feature;

use App\Models\ClearanceLog;
use App\Models\ClearancePendingRemark;
use App\Models\ClearanceTransaction;
use App\Models\Department;
use App\Models\User;
use App\Services\DepartmentOperatingHours;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BillingWeekendCreditClearanceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedCacSchedule(): void
    {
        Department::updateOrCreate(
            ['name' => 'Credit and Collection'],
            ['category' => 'Cost Center', 'is_24_7' => false, 'open_time' => '08:00', 'close_time' => '17:00']
        );
    }

    public function test_department_operating_hours_treats_weekends_as_closed_for_cac(): void
    {
        $this->seedCacSchedule();
        $service = new DepartmentOperatingHours();

        // Friday 5:30 PM (closed for the weekend)
        $friNight = Carbon::create(2026, 12, 4, 17, 30, 0, 'Asia/Manila');
        $this->assertFalse($service->isOpenAt('Credit and Collection', $friNight));
        $this->assertSame('Opens Mon 8:00 AM', $service->getStatusAt('Credit and Collection', $friNight)['next_open_label']);

        // Saturday 10:00 AM (weekend)
        $saturday = Carbon::create(2026, 12, 5, 10, 0, 0, 'Asia/Manila');
        $this->assertFalse($service->isOpenAt('Credit and Collection', $saturday));
        $this->assertSame('Opens Mon 8:00 AM', $service->getStatusAt('Credit and Collection', $saturday)['next_open_label']);

        // Sunday 3:00 PM (weekend)
        $sunday = Carbon::create(2026, 12, 6, 15, 0, 0, 'Asia/Manila');
        $this->assertFalse($service->isOpenAt('Credit and Collection', $sunday));

        // Monday 10:00 AM (open)
        $monday = Carbon::create(2026, 12, 7, 10, 0, 0, 'Asia/Manila');
        $this->assertTrue($service->isOpenAt('Credit and Collection', $monday));

        // Effective seconds from Friday 4:30 PM to Monday 8:15 AM = 30m Fri + 15m Mon = 45m (Sat/Sun skipped)
        $friEvening = Carbon::create(2026, 12, 4, 16, 30, 0, 'Asia/Manila');
        $monMorning = Carbon::create(2026, 12, 7, 8, 15, 0, 'Asia/Manila');
        $this->assertSame(45 * 60, $service->calculateEffectiveSeconds('Credit and Collection', $friEvening, $monMorning));
    }

    public function test_billing_staff_can_clear_cac_on_weekends_and_weeknights_anytime(): void
    {
        $this->seedCacSchedule();

        $billingStaff = User::factory()->create([
            'name' => 'RITA BILLING',
            'department' => 'Billing & Claims',
        ]);

        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-WKND-001',
            'hospital_number' => '000000770001',
            'patient_name' => 'DELA CRUZ, ANA',
            'room_ward' => 'OB Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
        ]);

        ClearancePendingRemark::create([
            'enccode' => $tx->enccode,
            'department' => 'Credit and Collection',
            'user_id' => $billingStaff->id,
            'remarks' => 'Unsettled balance / promissory note needed',
        ]);

        // Saturday 11:00 AM: Billing & Claims staff sees canClearCacOffHours=true and can clear even while other stations are pending
        Carbon::setTestNow(Carbon::create(2026, 12, 5, 11, 0, 0, 'Asia/Manila'));

        $this->actingAs($billingStaff)
            ->get('/billing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Billing')
                ->where('canClearCacOffHours', true)
            );

        $this->actingAs($billingStaff)
            ->post('/billing/clear-credit', ['enccode' => $tx->enccode])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('clearance_logs', [
            'enccode' => $tx->enccode,
            'department' => 'Credit and Collection',
            'user_id' => $billingStaff->id,
        ]);
        $this->assertDatabaseMissing('clearance_pending_remarks', [
            'enccode' => $tx->enccode,
            'department' => 'Credit and Collection',
        ]);
        $this->assertSame('Routing in Progress', $tx->fresh()->overall_status);

        // Weeknight after 5:00 PM (Thursday 5:15 PM) is also allowed for another patient
        $tx2 = ClearanceTransaction::create([
            'enccode' => 'ENC-NIGHT-001',
            'hospital_number' => '000000770002',
            'patient_name' => 'SANTOS, LITO',
            'room_ward' => 'Medical Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 3, 17, 15, 0, 'Asia/Manila'));

        $this->actingAs($billingStaff)
            ->post('/billing/clear-credit', ['enccode' => $tx2->enccode])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('clearance_logs', [
            'enccode' => $tx2->enccode,
            'department' => 'Credit and Collection',
            'user_id' => $billingStaff->id,
        ]);
    }

    public function test_billing_staff_blocked_during_cac_office_hours_and_non_staff_roles_forbidden(): void
    {
        $this->seedCacSchedule();

        $billingStaff = User::factory()->create(['department' => 'Billing & Claims']);
        $billingHead = User::factory()->create(['department' => 'Head of Billing & Claims']);
        $adminUser = User::factory()->create(['department' => 'ICT / Admin']);
        $wardUser = User::factory()->create(['department' => 'OB Ward']);

        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-WKDAY-001',
            'hospital_number' => '000000770003',
            'patient_name' => 'REYES, MARIO',
            'room_ward' => 'OB Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
        ]);

        // Thursday 10:00 AM (CAC office hours): Billing staff is blocked
        Carbon::setTestNow(Carbon::create(2026, 12, 3, 10, 0, 0, 'Asia/Manila'));

        $this->actingAs($billingStaff)
            ->get('/billing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Billing')
                ->where('canClearCacOffHours', false)
            );

        $this->actingAs($billingStaff)
            ->post('/billing/clear-credit', ['enccode' => $tx->enccode])
            ->assertSessionHasErrors('credit_clearance');

        $this->assertDatabaseMissing('clearance_logs', [
            'enccode' => $tx->enccode,
            'department' => 'Credit and Collection',
        ]);

        // Saturday 11:00 AM: Head of Billing, Admin, and Ward users still cannot use Billing Staff's CAC off-hours clear
        Carbon::setTestNow(Carbon::create(2026, 12, 5, 11, 0, 0, 'Asia/Manila'));

        $this->actingAs($billingHead)
            ->get('/billing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Billing')
                ->where('canClearCacOffHours', false)
            );

        foreach ([$billingHead, $adminUser, $wardUser] as $nonStaff) {
            $this->actingAs($nonStaff)
                ->post('/billing/clear-credit', ['enccode' => $tx->enccode])
                ->assertForbidden();
        }
    }
}
