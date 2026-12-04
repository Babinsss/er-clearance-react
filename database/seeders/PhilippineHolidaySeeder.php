<?php

namespace Database\Seeders;

use App\Models\Holiday;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class PhilippineHolidaySeeder extends Seeder
{
    /**
     * Pre-load standard Philippine Regular Holidays and Special Non-Working Days (2026-2030).
     */
    public function run(): void
    {
        $lunarAndIslamicHolidays = [
            // 2026 (Proclamations No. 1006, 1189, 1264)
            '2026-02-17' => 'Chinese New Year',
            '2026-03-20' => "Eid'l Fitr",
            '2026-05-27' => "Eid'l Adha",

            // 2027 (Proclamation No. 1427 + tentative Islamic dates)
            '2027-02-06' => 'Chinese New Year',
            '2027-03-10' => "Eid'l Fitr (Tentative)",
            '2027-05-17' => "Eid'l Adha (Tentative)",

            // 2028
            '2028-01-26' => 'Chinese New Year',
            '2028-02-27' => "Eid'l Fitr (Tentative)",
            '2028-05-05' => "Eid'l Adha (Tentative)",

            // 2029
            '2029-02-13' => 'Chinese New Year',
            '2029-02-15' => "Eid'l Fitr (Tentative)",
            '2029-04-24' => "Eid'l Adha (Tentative)",

            // 2030
            '2030-02-03' => 'Chinese New Year',
            '2030-02-05' => "Eid'l Fitr (Tentative)",
            '2030-04-14' => "Eid'l Adha (Tentative)",
        ];

        $records = [];

        for ($year = 2026; $year <= 2030; $year++) {
            $fixed = [
                "{$year}-01-01" => "New Year's Day",
                "{$year}-04-09" => 'Araw ng Kagitingan (Day of Valor)',
                "{$year}-05-01" => 'Labor Day',
                "{$year}-06-12" => 'Independence Day',
                "{$year}-08-21" => 'Ninoy Aquino Day',
                "{$year}-11-01" => "All Saints' Day",
                "{$year}-11-02" => "All Souls' Day",
                "{$year}-11-30" => 'Bonifacio Day',
                "{$year}-12-08" => 'Feast of the Immaculate Conception of Mary',
                "{$year}-12-24" => 'Christmas Eve',
                "{$year}-12-25" => 'Christmas Day',
                "{$year}-12-30" => 'Rizal Day',
                "{$year}-12-31" => 'Last Day of the Year',
            ];

            foreach ($fixed as $date => $name) {
                $records[$date] = $name;
            }

            // Holy Week derived from Gregorian Easter Sunday
            $easter = $this->gregorianEaster($year);
            $records[$easter->copy()->subDays(3)->format('Y-m-d')] = 'Maundy Thursday';
            $records[$easter->copy()->subDays(2)->format('Y-m-d')] = 'Good Friday';
            $records[$easter->copy()->subDay()->format('Y-m-d')] = 'Black Saturday';

            // National Heroes Day: last Monday of August
            $augLast = Carbon::create($year, 8, 31, 0, 0, 0, 'Asia/Manila');
            $heroesDay = $augLast->isMonday() ? $augLast : $augLast->previous(Carbon::MONDAY);
            $records[$heroesDay->format('Y-m-d')] = 'National Heroes Day';
        }

        foreach ($lunarAndIslamicHolidays as $date => $name) {
            $records[$date] = $name;
        }

        ksort($records);

        foreach ($records as $date => $name) {
            Holiday::firstOrCreate(
                ['holiday_date' => $date],
                [
                    'name' => $name,
                    'created_by' => 'System (PH National)',
                ]
            );
        }
    }

    /**
     * Anonymous Gregorian Easter algorithm (does not require ext-calendar).
     */
    private function gregorianEaster(int $year): Carbon
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return Carbon::create($year, $month, $day, 0, 0, 0, 'Asia/Manila');
    }
}
