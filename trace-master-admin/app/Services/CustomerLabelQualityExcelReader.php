<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Reads only the two configured cells (serial + OK/NG) from the first sheet.
 * Used for both OQC and ELT uploads — same Excel layout.
 * Both cells must be configured on the production model; no defaults are applied.
 */
class CustomerLabelQualityExcelReader
{
    /**
     * @return array{
     *   excel_serial_value: string|null,
     *   excel_defect_rate_value: string|null,
     *   resolved_serial_cell: string,
     *   resolved_defect_cell: string
     * }
     */
    public function readSerialAndDefect(
        string $absolutePath,
        ?string $serialCell,
        ?string $defectCell
    ): array {
        $serialRef = $this->requireCellRef($serialCell, 'Serial No');
        $defectRef = $this->requireCellRef($defectCell, 'Defect Rate');

        $reader = IOFactory::createReaderForFile($absolutePath);
        $reader->setReadDataOnly(false);
        $spreadsheet = $reader->load($absolutePath);
        $sheet = $spreadsheet->getSheet(0);

        $excelSerial = $this->cellStringValue($sheet, $serialRef);
        $excelDefect = $this->cellStringValue($sheet, $defectRef);

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        return [
            'excel_serial_value' => $excelSerial,
            'excel_defect_rate_value' => $excelDefect,
            'resolved_serial_cell' => $serialRef,
            'resolved_defect_cell' => $defectRef,
        ];
    }

    private function requireCellRef(?string $configured, string $columnLabel): string
    {
        if ($configured === null || trim($configured) === '') {
            throw new \RuntimeException(
                'Please add Serial No & Defect Rate columns to production model.',
                422
            );
        }

        $normalized = $this->normalizeCellRef($configured);
        if ($normalized === null) {
            throw new \RuntimeException(
                "Invalid Excel cell configured for {$columnLabel} on production model (expected format like R12).",
                422
            );
        }

        return $normalized;
    }

    private function normalizeCellRef(?string $ref): ?string
    {
        if ($ref === null) {
            return null;
        }
        $t = strtoupper(trim($ref));
        if ($t === '') {
            return null;
        }

        return preg_match('/^[A-Z]+[1-9][0-9]*$/', $t) ? $t : null;
    }

    private function cellStringValue(Worksheet $sheet, string $coordinate): ?string
    {
        $cell = $sheet->getCell($coordinate);
        $value = $cell->getCalculatedValue();

        if ($value === null) {
            return null;
        }
        if (is_numeric($value)) {
            return (string) $value;
        }

        return trim((string) $value) === '' ? null : trim((string) $value);
    }
}
