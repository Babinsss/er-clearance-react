<?php

namespace App\Services;

use App\Models\CreditPromissoryNote;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class CreditPromissoryImporter
{
    private const DIALYSIS_SHEETS = [
        'daily trans  BUCAS CENTER',
        'daily transac  CT SCAN',
        'daily transaction  DIALYSIS',
    ];

    private const SKIP_NAMES = [
        'None',
        '',
        'NAME OF PATIENT',
        'PATIENT NAME',
    ];

    private const SKIP_PREFIXES = [
        'JANUARY',
        'FEBRUARY',
        'DAILY TRANSACTION',
        'CREDIT AND COLLECTION',
    ];

    public function import(string $path, ?callable $onProgress = null): int
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);

        $totalInserted = 0;

        try {
            $now = now();

            foreach ($spreadsheet->getAllSheets() as $sheet) {
                $sheetName = $sheet->getTitle();
                if ($sheetName === 'HYPERLINK') {
                    continue;
                }

                $isGuarantor = $sheetName === 'PN GAURANTOR RMPH EMPLOYEE';
                $hasDialysisCol = in_array($sheetName, self::DIALYSIS_SHEETS, true);
                $startRow = $isGuarantor ? 4 : 7;
                $batch = [];

                foreach ($sheet->getRowIterator($startRow) as $row) {
                    $values = [];
                    foreach ($row->getCellIterator() as $cell) {
                        $values[] = $cell->getValue();
                    }

                    if (!array_filter($values, fn ($v) => $v !== null && $v !== '')) {
                        continue;
                    }

                    $record = $isGuarantor
                        ? $this->mapGuarantorRow($sheetName, $values, $now)
                        : $this->mapDailyTransactionRow($sheetName, $values, $hasDialysisCol, $now);

                    if ($record === null) {
                        continue;
                    }

                    $batch[] = $record;

                    if (count($batch) >= 1000) {
                        $totalInserted += $this->flushBatch($batch);
                        $batch = [];
                        if ($onProgress !== null) {
                            $onProgress($totalInserted, $sheetName);
                        }
                    }
                }

                if (!empty($batch)) {
                    $totalInserted += $this->flushBatch($batch);
                    if ($onProgress !== null) {
                        $onProgress($totalInserted, $sheetName);
                    }
                }
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        return $totalInserted;
    }

    private function flushBatch(array $batch): int
    {
        DB::transaction(function () use ($batch) {
            CreditPromissoryNote::insert($batch);
        });

        return count($batch);
    }

    private function mapGuarantorRow(string $sheetName, array $row, Carbon $now): ?array
    {
        $patientName = $this->cleanString($row[1] ?? null, 255);
        if ($patientName === null || in_array($patientName, ['None', '', 'NAME OF PATIENT'], true)) {
            return null;
        }

        $pnAmount = $this->parseNumber($row[3] ?? 0);
        $remainingBalance = $this->parseNumber($row[4] ?? 0);

        return [
            'sheet_category' => mb_substr($sheetName, 0, 50),
            'entry_date' => $this->parseDate($row[0] ?? null),
            'patient_name' => $patientName,
            'address' => null,
            'hospital_bill_balance' => $pnAmount,
            'is_absconded' => false,
            'is_pn' => true,
            'pn_amount' => $pnAmount,
            'is_nbb' => false,
            'is_vawc_er' => false,
            'is_non_nbb' => false,
            'age' => null,
            'sex' => null,
            'fa_amount' => 0.0,
            'fa_grantor' => null,
            'fa_date' => null,
            'cash_paid' => 0.0,
            'or_number' => null,
            'or_date' => null,
            'discount' => 0.0,
            'dialysis_fee' => 0.0,
            'remaining_balance' => $remainingBalance,
            'guarantor_name' => $this->cleanString($row[2] ?? null, 255),
            'remarks' => $this->cleanString($row[5] ?? null),
            'status' => $remainingBalance <= 0 ? 'Settled' : 'Active',
            'created_by' => 'Excel Import',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function mapDailyTransactionRow(string $sheetName, array $row, bool $hasDialysisCol, Carbon $now): ?array
    {
        $patientName = $this->cleanString($row[3] ?? null, 255);
        if ($patientName === null || in_array($patientName, self::SKIP_NAMES, true)) {
            return null;
        }

        foreach (self::SKIP_PREFIXES as $prefix) {
            if (str_starts_with($patientName, $prefix)) {
                return null;
            }
        }

        $pnAmount = $this->parseNumber($row[8] ?? 0);
        $isPn = $this->isTruthyFlag($row[7] ?? null) || $pnAmount > 0;

        if ($hasDialysisCol) {
            $dialysisFee = $this->parseNumber($row[21] ?? 0);
            $remainingBalance = $this->parseNumber($row[22] ?? 0);
            $rem1 = $this->cleanString($row[23] ?? null);
            $rem2 = $this->cleanString($row[24] ?? null);
        } else {
            $dialysisFee = 0.0;
            $remainingBalance = $this->parseNumber($row[21] ?? 0);
            $rem1 = $this->cleanString($row[22] ?? null);
            $rem2 = $this->cleanString($row[23] ?? null);
        }

        $remarksList = array_values(array_filter([$rem1, $rem2], fn ($x) => $x !== null));

        return [
            'sheet_category' => mb_substr($sheetName, 0, 50),
            'entry_date' => $this->parseDate($row[2] ?? null),
            'patient_name' => $patientName,
            'address' => $this->cleanString($row[4] ?? null),
            'hospital_bill_balance' => $this->parseNumber($row[5] ?? 0),
            'is_absconded' => $this->isTruthyFlag($row[6] ?? null),
            'is_pn' => $isPn,
            'pn_amount' => $pnAmount,
            'is_nbb' => $this->isTruthyFlag($row[9] ?? null),
            'is_vawc_er' => $this->isTruthyFlag($row[10] ?? null),
            'is_non_nbb' => $this->isTruthyFlag($row[11] ?? null),
            'age' => $this->cleanString($row[12] ?? null, 20),
            'sex' => $this->cleanString($row[13] ?? null, 10),
            'fa_amount' => $this->parseNumber($row[14] ?? 0),
            'fa_grantor' => $this->cleanString($row[15] ?? null, 255),
            'fa_date' => $this->parseDate($row[16] ?? null),
            'cash_paid' => $this->parseNumber($row[17] ?? 0),
            'or_number' => $this->cleanString($row[18] ?? null, 100),
            'or_date' => $this->parseDate($row[19] ?? null),
            'discount' => $this->parseNumber($row[20] ?? 0),
            'dialysis_fee' => $dialysisFee,
            'remaining_balance' => $remainingBalance,
            'guarantor_name' => null,
            'remarks' => !empty($remarksList) ? implode(' | ', $remarksList) : null,
            'status' => $remainingBalance <= 0 ? 'Settled' : 'Active',
            'created_by' => 'Excel Import',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function parseDate(mixed $val): ?string
    {
        if ($val === null || $val === '') {
            return null;
        }

        if ($val instanceof DateTimeInterface) {
            return $val->format('Y-m-d');
        }

        if (is_numeric($val)) {
            try {
                return ExcelDate::excelToDateTimeObject((float) $val)->format('Y-m-d');
            } catch (\Throwable $e) {
                return null;
            }
        }

        $str = trim((string) $val);
        foreach (['Y-m-d', 'm/d/Y', 'd/m/Y', 'Y-m-d H:i:s'] as $fmt) {
            try {
                $dt = Carbon::createFromFormat($fmt, $str);
                if ($dt !== false) {
                    return $dt->format('Y-m-d');
                }
            } catch (\Throwable $e) {
                // Try next format
            }
        }

        return null;
    }

    private function parseNumber(mixed $val): float
    {
        if ($val === null || $val === '' || $val === '-') {
            return 0.0;
        }

        if (is_int($val) || is_float($val)) {
            return round((float) $val, 2);
        }

        $cleaned = trim(str_replace([',', '₱'], '', (string) $val));

        return is_numeric($cleaned) ? round((float) $cleaned, 2) : 0.0;
    }

    private function isTruthyFlag(mixed $val): bool
    {
        if (!$val) {
            return false;
        }

        return in_array(trim((string) $val), ['ü', 'u', 'Y', 'YES', '1', 'TRUE', 'True', 'x', 'X', 'P', 'p'], true);
    }

    private function cleanString(mixed $val, ?int $maxLen = null): ?string
    {
        if ($val === null) {
            return null;
        }

        $str = trim((string) $val);
        if ($str === '' || $str === 'None') {
            return null;
        }

        return $maxLen !== null ? mb_substr($str, 0, $maxLen) : $str;
    }
}
