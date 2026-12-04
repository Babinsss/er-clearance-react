<?php

namespace Tests\Feature;

use App\Models\ClearanceLog;
use App\Models\ClearancePendingRemark;
use App\Models\ClearanceTransaction;
use App\Models\Department;
use App\Models\Holiday;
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
                ->where('isBillingStaff', true)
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
                ->where('isBillingStaff', true)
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
                ->where('isBillingStaff', false)
                ->where('canClearCacOffHours', false)
            );

        foreach ([$billingHead, $adminUser, $wardUser] as $nonStaff) {
            $this->actingAs($nonStaff)
                ->post('/billing/clear-credit', ['enccode' => $tx->enccode])
                ->assertForbidden();
        }
    }

    public function test_ict_admin_can_manage_holidays_and_unlock_billing_cac_clearance_on_weekday_holiday(): void
    {
        $this->seedCacSchedule();

        $adminUser = User::factory()->create(['name' => 'ICT Admin', 'department' => 'ICT / Admin']);
        $billingStaff = User::factory()->create(['name' => 'RITA BILLING', 'department' => 'Billing & Claims']);

        // Non-admin cannot add holidays
        $this->actingAs($billingStaff)
            ->post('/admin/holidays', [
                'holiday_date' => '2026-12-08',
                'name' => 'Local Holiday',
            ])
            ->assertForbidden();

        // ICT Admin adds Tuesday Dec 8, 2026 as a local holiday
        $this->actingAs($adminUser)
            ->post('/admin/holidays', [
                'holiday_date' => '2026-12-08',
                'name' => 'Capiz Local Holiday',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $holiday = Holiday::whereDate('holiday_date', '2026-12-08')->firstOrFail();
        $this->assertSame('Capiz Local Holiday', $holiday->name);
        $this->assertSame('ICT Admin', $holiday->created_by);

        // ICT portal renders holidays list
        $this->actingAs($adminUser)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Index')
                ->has('holidays', 1)
                ->where('holidays.0.holiday_date', '2026-12-08')
                ->where('holidays.0.name', 'Capiz Local Holiday')
            );

        $service = new DepartmentOperatingHours();
        // Tuesday Dec 8 at 10:00 AM (normal office hour on a weekday, but marked holiday)
        $holidayMorning = Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Manila');
        $this->assertFalse($service->isOpenAt('Credit and Collection', $holidayMorning));

        $status = $service->getStatusAt('Credit and Collection', $holidayMorning);
        $this->assertTrue($status['is_holiday']);
        $this->assertSame('Capiz Local Holiday', $status['holiday_name']);
        $this->assertSame('Opens tomorrow 8:00 AM', $status['next_open_label']);

        // Turnaround calculation pauses across the holiday (Mon 4:30 PM -> Wed 8:15 AM = 30m + 15m = 45m)
        $monEvening = Carbon::create(2026, 12, 7, 16, 30, 0, 'Asia/Manila');
        $wedMorning = Carbon::create(2026, 12, 9, 8, 15, 0, 'Asia/Manila');
        $this->assertSame(45 * 60, $service->calculateEffectiveSeconds('Credit and Collection', $monEvening, $wedMorning));

        // Billing & Claims staff gets CAC unlock during Tuesday Dec 8 10:00 AM
        $tx = ClearanceTransaction::create([
            'enccode' => 'ENC-HOLIDAY-001',
            'hospital_number' => '000000770099',
            'patient_name' => 'FERNANDEZ, LUZ',
            'room_ward' => 'OB Ward',
            'disposition' => 'Improved',
            'overall_status' => 'Routing in Progress',
        ]);

        Carbon::setTestNow($holidayMorning);

        $this->actingAs($billingStaff)
            ->get('/billing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Billing')
                ->where('isBillingStaff', true)
                ->where('canClearCacOffHours', true)
                ->where('cacSchedule.is_holiday', true)
                ->where('cacSchedule.holiday_name', 'Capiz Local Holiday')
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

        // ICT Admin can delete the holiday; Tuesday Dec 8 reverts to regular open hours
        $this->actingAs($adminUser)
            ->delete("/admin/holidays/{$holiday->id}")
            ->assertRedirect();

        $this->assertDatabaseCount('holidays', 0);

        $freshService = new DepartmentOperatingHours();
        $this->assertTrue($freshService->isOpenAt('Credit and Collection', $holidayMorning));
    }

    public function test_philippine_holiday_seeder_preloads_2026_to_2030_holidays_idempotently(): void
    {
        $this->seedCacSchedule();
        $this->seed(\Database\Seeders\PhilippineHolidaySeeder::class);
        $firstCount = Holiday::count();
        $this->assertGreaterThanOrEqual(95, $firstCount);

        // Re-running seeder does not duplicate entries
        $this->seed(\Database\Seeders\PhilippineHolidaySeeder::class);
        $this->assertSame($firstCount, Holiday::count());

        $service = new DepartmentOperatingHours();
        foreach (['2026-12-08', '2026-12-25', '2027-01-01', '2028-04-14', '2029-08-27', '2030-12-30'] as $dateStr) {
            $at = Carbon::createFromFormat('Y-m-d H:i:s', "{$dateStr} 10:00:00", 'Asia/Manila');
            $this->assertFalse($service->isOpenAt('Credit and Collection', $at), "Expected {$dateStr} to be closed for CAC");
        }
    }
}
