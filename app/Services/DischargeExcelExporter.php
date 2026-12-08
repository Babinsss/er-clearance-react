<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class DischargeExcelExporter
{
    /**
     * Build and return a filled RMH-BCS-F01 Excel (.xlsx) workbook as binary bytes.
     *
     * @param  array<string, mixed>  $payload
     */
    public function buildWorkbook(array $payload, ?string $assetsDir = null): string
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('RMPH Clearance & Billing System')
            ->setTitle('RMH-BCS-F01 Discharge Slip');

        $this->buildInputSheet($spreadsheet, $payload);
        $this->buildFormSheet($spreadsheet, $assetsDir ?: public_path('images'));

        $spreadsheet->setActiveSheetIndexByName('RMH-BCS-F01');

        return $this->writeSpreadsheet($spreadsheet);
    }

    private function writeSpreadsheet(Spreadsheet $spreadsheet): string
    {
        $writer = new Xlsx($spreadsheet);
        $tmpPath = tempnam(sys_get_temp_dir(), 'rmph_bcs_');
        if ($tmpPath === false) {
            throw new \RuntimeException('Unable to allocate temporary file for Excel export.');
        }

        try {
            $writer->save($tmpPath);

            return (string) file_get_contents($tmpPath);
        } finally {
            @unlink($tmpPath);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function buildInputSheet(Spreadsheet $spreadsheet, array $payload): void
    {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('INPUT');

        $slipDate = DischargeFormatters::formatSlipDate($payload['slip_date'] ?? null);
        $billingDate = DischargeFormatters::formatSlipDate($payload['billing_discharge_date'] ?? null);
        $billingTime = DischargeFormatters::formatTime12Hour($payload['billing_discharge_time'] ?? null);
        $wardDate = DischargeFormatters::formatSlipDate($payload['ward_discharge_date'] ?? null);
        $wardTime = DischargeFormatters::formatTime12Hour($payload['ward_discharge_time'] ?? null);

        $isPhilhealth = (bool) ($payload['is_philhealth'] ?? false);
        $isNonPhilhealth = (bool) ($payload['is_non_philhealth'] ?? false);
        $isMemberDependent = (bool) ($payload['is_member_dependent'] ?? false);
        $isIndigent = (bool) ($payload['is_indigent'] ?? false);
        $disposition = strtoupper(trim((string) ($payload['disposition'] ?? '')));

        $rows = [
            ['FIELD', 'VALUE'],
            ['Slip Number', (string) ($payload['slip_number'] ?? '')],
            ['Date', $slipDate],
            ['Patient Name', mb_strtoupper(trim((string) ($payload['patient_name'] ?? '')))],
            ['Hospital No.', trim((string) ($payload['hospital_number'] ?? ''))],
            ['Ward / Room', mb_strtoupper(trim((string) ($payload['ward_room'] ?? '')))],
            ['PhilHealth', $isPhilhealth ? 'YES' : 'NO'],
            ['Non-PhilHealth', $isNonPhilhealth ? 'YES' : 'NO'],
            ['Member/Dependent', $isMemberDependent ? 'YES' : 'NO'],
            ['Indigent', $isIndigent ? 'YES' : 'NO'],
            ['Billing Staff (Top)', mb_strtoupper(trim((string) ($payload['billing_staff_name'] ?? '')))],
            ['Disposition', $disposition],
            ['Nurse Date of Discharge', $wardDate],
            ['Nurse Time of Discharge', $wardTime],
            ['Nurse on Duty', mb_strtoupper(trim((string) ($payload['nurse_staff_name'] ?? '')))],
            ['Billing Date of Discharge', $billingDate],
            ['Billing Time of Discharge', $billingTime],
            ['Billing Staff (Section)', mb_strtoupper(trim((string) ($payload['billing_discharge_staff_name'] ?? '')))],
        ];

        $sheet->fromArray($rows, null, 'A1');
        $sheet->getStyle('A1:B1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F766E']],
        ]);
        $sheet->getColumnDimension('A')->setWidth(28);
        $sheet->getColumnDimension('B')->setWidth(42);
    }

    private function buildFormSheet(Spreadsheet $spreadsheet, string $assetsDir): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('RMH-BCS-F01');
        $sheet->setShowGridlines(false);

        $pageSetup = $sheet->getPageSetup();
        $pageSetup->setOrientation(PageSetup::ORIENTATION_PORTRAIT);
        $pageSetup->setPaperSize(PageSetup::PAPERSIZE_LETTER);
        $pageSetup->setFitToWidth(1);
        $pageSetup->setFitToHeight(0);
        $sheet->getPageMargins()->setTop(0.05)->setBottom(0.05)->setLeft(0.05)->setRight(0.05);

        $widths = [
            'A' => 4,
            'B' => 22,
            'C' => 4,
            'D' => 22,
            'E' => 18,
            'F' => 16,
            'G' => 18,
            'H' => 18,
        ];
        foreach ($widths as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        $heights = [
            1 => 18, 2 => 26, 3 => 18, 4 => 10,
            5 => 20, 6 => 20, 7 => 22, 8 => 20,
            9 => 18, 10 => 20, 11 => 20, 12 => 28,
            13 => 20, 14 => 20, 15 => 20, 16 => 20,
            17 => 20, 18 => 22, 19 => 18,
        ];
        foreach ($heights as $row => $h) {
            $sheet->getRowDimension($row)->setRowHeight($h);
        }

        $thinBox = [
            'borders' => [
                'outline' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '000000']],
            ],
        ];
        $cellGrid = [
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '000000']],
            ],
        ];

        $sheet->mergeCells('A1:A3');
        $sheet->mergeCells('B1:F1');
        $sheet->mergeCells('B2:F2');
        $sheet->mergeCells('B3:F3');
        $sheet->mergeCells('G1:G3');
        $sheet->mergeCells('H1:H2');

        $sheet->setCellValue('B1', 'Document Title:');
        $sheet->setCellValue('B2', 'DISCHARGE SLIP');
        $sheet->setCellValue('B3', 'Document No:  RMH – BCS – F01');
        $sheet->setCellValue('G1', "Rev No\n01");
        $sheet->setCellValue('H3', "PHILHEALTH\nACCREDITED");

        $sheet->getStyle('A1:H3')->applyFromArray($cellGrid);
        $sheet->getStyle('B1')->getFont()->setName('Times New Roman')->setSize(9);
        $sheet->getStyle('B2')->applyFromArray([
            'font' => ['name' => 'Times New Roman', 'size' => 14, 'bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getStyle('B3')->getFont()->setName('Times New Roman')->setSize(10);
        $sheet->getStyle('G1:G3')->applyFromArray([
            'font' => ['name' => 'Times New Roman', 'size' => 11, 'bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getStyle('H3')->applyFromArray([
            'font' => ['name' => 'Times New Roman', 'size' => 7, 'bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);

        $this->addLogo($sheet, $assetsDir . DIRECTORY_SEPARATOR . 'capiz.jpg', 'A1', 50, 4, 4);
        $this->addLogo($sheet, $assetsDir . DIRECTORY_SEPARATOR . 'rmph.jpg', 'H1', 38, 36, 2);

        $sheet->setCellValue('F5', 'Date:');
        $sheet->mergeCells('G5:H5');
        $sheet->setCellValue('G5', '=INPUT!B3');
        $sheet->getStyle('F5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle('G5:H5')->applyFromArray([
            'font' => ['name' => 'Times New Roman', 'size' => 10, 'bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]],
        ]);

        $sheet->mergeCells('A6:H6');
        $sheet->setCellValue('A6', 'TO: NURSE ON DUTY');
        $sheet->getStyle('A6')->getFont()->setName('Times New Roman')->setSize(10.5)->setBold(true);

        $sheet->mergeCells('A7:B7');
        $sheet->setCellValue('A7', '    Please release patient');
        $sheet->mergeCells('C7:E7');
        $sheet->setCellValue('C7', '=INPUT!B4');
        $sheet->setCellValue('F7', 'with Hospital No.:');
        $sheet->mergeCells('G7:H7');
        $sheet->setCellValue('G7', '=INPUT!B5');

        $sheet->getStyle('C7:E7')->applyFromArray([
            'font' => ['name' => 'Times New Roman', 'size' => 10.5, 'bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]],
        ]);
        $sheet->getStyle('G7:H7')->applyFromArray([
            'font' => ['name' => 'Times New Roman', 'size' => 10.5, 'bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]],
        ]);

        $sheet->mergeCells('A8:H8');
        $sheet->setCellValue('A8', 'who has been cleared of his/her account.');

        $sheet->mergeCells('A9:B9');
        $sheet->setCellValue('A9', 'MEMBERSHIP:');
        $sheet->getStyle('A9')->getFont()->setName('Times New Roman')->setSize(10)->setBold(true);

        $sheet->setCellValue('A10', '=IF(INPUT!B7="YES","☑","☐")');
        $sheet->setCellValue('B10', 'PHILHEALTH');
        $sheet->setCellValue('C10', '=IF(INPUT!B8="YES","☑","☐")');
        $sheet->setCellValue('D10', 'NON-PHILHEALTH');
        $sheet->setCellValue('A11', '=IF(INPUT!B9="YES","☑","☐")');
        $sheet->setCellValue('B11', 'MEMBER/DEPENDENT');
        $sheet->setCellValue('A12', '=IF(INPUT!B10="YES","☑","☐")');
        $sheet->setCellValue('B12', 'INDIGENT');

        $sheet->mergeCells('F11:H11');
        $sheet->setCellValue('F11', '=INPUT!B11');
        $sheet->getStyle('F11:H11')->applyFromArray([
            'font' => ['name' => 'Times New Roman', 'size' => 10, 'bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]],
        ]);
        $sheet->mergeCells('F12:H12');
        $sheet->setCellValue('F12', "Signature over Printed Name\nBilling and Claims Section");
        $sheet->getStyle('F12:H12')->applyFromArray([
            'font' => ['name' => 'Times New Roman', 'size' => 9, 'italic' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_TOP, 'wrapText' => true],
        ]);

        $sheet->mergeCells('A14:B14');
        $sheet->setCellValue('A14', 'DISPOSITION:');
        $sheet->getStyle('A14')->getFont()->setName('Times New Roman')->setSize(10)->setBold(true);

        $dispositions = [
            15 => 'IMPROVED',
            16 => 'HAMA',
            17 => 'TRANSFERRED',
            18 => 'DIED',
            19 => 'ABSCONDED',
        ];
        foreach ($dispositions as $row => $label) {
            $sheet->setCellValue("A{$row}", "=IF(INPUT!B12=\"{$label}\",\"☑\",\"☐\")");
            $sheet->setCellValue("B{$row}", $label);
            $sheet->getStyle("B{$row}")->getFont()->setName('Times New Roman')->setSize(9.5)->setBold(true);
        }

        $sheet->mergeCells('C14:E14');
        $sheet->setCellValue('C14', 'To be filled up by Nurse on Duty:');
        $sheet->getStyle('C14')->getFont()->setName('Times New Roman')->setSize(9.5)->setBold(true)->setItalic(true);

        $sheet->mergeCells('C15:D15');
        $sheet->setCellValue('C15', 'Date of Discharge:');
        $sheet->setCellValue('E15', '=INPUT!B13');
        $sheet->getStyle('E15')->applyFromArray([
            'font' => ['bold' => true],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]],
        ]);

        $sheet->mergeCells('C16:D16');
        $sheet->setCellValue('C16', 'Time of Discharge from The Ward:');
        $sheet->setCellValue('E16', '=INPUT!B14');
        $sheet->getStyle('E16')->applyFromArray([
            'font' => ['bold' => true],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]],
        ]);

        $sheet->mergeCells('C18:E18');
        $sheet->setCellValue('C18', '=INPUT!B15');
        $sheet->getStyle('C18:E18')->applyFromArray([
            'font' => ['bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]],
        ]);
        $sheet->mergeCells('C19:E19');
        $sheet->setCellValue('C19', 'Signature over Printed Name');
        $sheet->getStyle('C19:E19')->applyFromArray([
            'font' => ['size' => 9, 'italic' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $sheet->mergeCells('F14:H14');
        $sheet->setCellValue('F14', 'To be filled up by Billing and Claims Section:');
        $sheet->getStyle('F14')->getFont()->setName('Times New Roman')->setSize(9.5)->setBold(true)->setItalic(true);

        $sheet->setCellValue('F15', 'Date of Discharge:');
        $sheet->mergeCells('G15:H15');
        $sheet->setCellValue('G15', '=INPUT!B16');
        $sheet->getStyle('G15:H15')->applyFromArray([
            'font' => ['bold' => true],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]],
        ]);

        $sheet->setCellValue('F16', 'Time of Discharge:');
        $sheet->mergeCells('G16:H16');
        $sheet->setCellValue('G16', '=INPUT!B17');
        $sheet->getStyle('G16:H16')->applyFromArray([
            'font' => ['bold' => true],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]],
        ]);

        $sheet->mergeCells('F18:H18');
        $sheet->setCellValue('F18', '=INPUT!B18');
        $sheet->getStyle('F18:H18')->applyFromArray([
            'font' => ['bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]],
        ]);
        $sheet->mergeCells('F19:H19');
        $sheet->setCellValue('F19', 'Signature over Printed Name');
        $sheet->getStyle('F19:H19')->applyFromArray([
            'font' => ['size' => 9, 'italic' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $sheet->getStyle('A5:H13')->applyFromArray($thinBox);
        $sheet->getStyle('A14:B19')->applyFromArray($thinBox);
        $sheet->getStyle('C14:E19')->applyFromArray($thinBox);
        $sheet->getStyle('F14:H19')->applyFromArray($thinBox);

        $sheet->getStyle('A5:H19')->getFont()->setName('Times New Roman');
        $sheet->getStyle('A10:A12')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('C10')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('A15:A19')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    }

    private function addLogo(
        Worksheet $sheet,
        string $path,
        string $coordinates,
        int $height,
        int $offsetX,
        int $offsetY,
    ): void {
        if (! is_file($path)) {
            return;
        }

        $drawing = new Drawing();
        $drawing->setPath($path);
        $drawing->setCoordinates($coordinates);
        $drawing->setHeight($height);
        $drawing->setOffsetX($offsetX);
        $drawing->setOffsetY($offsetY);
        $drawing->setWorksheet($sheet);
    }
}
