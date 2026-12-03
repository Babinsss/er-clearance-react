<?php

namespace Tests\Feature;

use App\Models\CreditPromissoryNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class CreditPromissoryImporterTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_daily_and_guarantor_sheets_without_external_script(): void
    {
        $spreadsheet = new Spreadsheet();

        // Sheet 1: Standard daily transactions sheet (data starts on row 7)
        $daily = $spreadsheet->getActiveSheet();
        $daily->setTitle('daily trans  2026');
        $daily->setCellValue('D6', 'PATIENT NAME');
        $daily->setCellValue('C7', '2026-12-01');
        $daily->setCellValue('D7', 'DELA CRUZ, JUAN');
        $daily->setCellValue('E7', 'Roxas City');
        $daily->setCellValue('F7', '₱1,500.50');
        $daily->setCellValue('H7', 'Y');
        $daily->setCellValue('I7', '1,000.00');
        $daily->setCellValue('O7', '500.00');
        $daily->setCellValue('P7', 'DSWD');
        $daily->setCellValue('V7', '1000');
        $daily->setCellValue('W7', 'Initial remark');

        // Sheet 2: Guarantor sheet (data starts on row 4)
        $guarantor = $spreadsheet->createSheet();
        $guarantor->setTitle('PN GAURANTOR RMPH EMPLOYEE');
        $guarantor->setCellValue('A4', '2026-12-02');
        $guarantor->setCellValue('B4', 'SANTOS, MARIA');
        $guarantor->setCellValue('C4', 'RMPH NURSE');
        $guarantor->setCellValue('D4', 800);
        $guarantor->setCellValue('E4', 0);
        $guarantor->setCellValue('F4', 'Paid in full');

        $tmpPath = storage_path('app/test_credit_import.xlsx');
        (new Xlsx($spreadsheet))->save($tmpPath);
        $spreadsheet->disconnectWorksheets();

        try {
            $this->artisan('credit:import-excel', ['path' => $tmpPath])
                ->assertSuccessful();

            $this->assertSame(2, CreditPromissoryNote::count());

            $dailyRecord = CreditPromissoryNote::where('patient_name', 'DELA CRUZ, JUAN')->firstOrFail();
            $this->assertSame('daily trans  2026', $dailyRecord->sheet_category);
            $this->assertEquals(1500.50, (float) $dailyRecord->hospital_bill_balance);
            $this->assertTrue((bool) $dailyRecord->is_pn);
            $this->assertEquals(1000.00, (float) $dailyRecord->remaining_balance);
            $this->assertSame('Active', $dailyRecord->status);
            $this->assertSame('Initial remark', $dailyRecord->remarks);

            $guarantorRecord = CreditPromissoryNote::where('patient_name', 'SANTOS, MARIA')->firstOrFail();
            $this->assertSame('RMPH NURSE', $guarantorRecord->guarantor_name);
            $this->assertSame('Settled', $guarantorRecord->status);
        } finally {
            if (file_exists($tmpPath)) {
                unlink($tmpPath);
            }
        }
    }
}
