<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-01
// Description : Reads serial rows from the customer label Excel
//               upload file. Detects column positions from the
//               header row; supports any column order.
//               Expected columns: SNO, SerialNo, M LOT NUMBER,
//               MaterialCode.
// ============================================================

namespace App\Services;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class CustomerLabelExcelSerialReader
{
    /** Accepted header aliases (lowercase) → canonical key */
    private const COLUMN_MAP = [
        'sno'          => 'sno',
        's.no'         => 'sno',
        's no'         => 'sno',
        'sr no'        => 'sno',
        'sr.no'        => 'sno',
        'serialno'     => 'serial_no',
        'serial no'    => 'serial_no',
        'serial_no'    => 'serial_no',
        'serial number'=> 'serial_no',
        'm lot number' => 'm_lot_number',
        'm_lot_number' => 'm_lot_number',
        'mlot number'  => 'm_lot_number',
        'm lot no'     => 'm_lot_number',
        'materialcode' => 'material_code',
        'material code'=> 'material_code',
        'material_code'=> 'material_code',
    ];

    /**
     * Parse all data rows from the uploaded Excel.
     *
     * @return array<int, array{sno: int, serial_no: string, m_lot_number: string|null, material_code: string|null}>
     *
     * @throws \RuntimeException if required columns are missing or no data rows found
     */
    public function readRows(string $absolutePath): array
    {
        $reader = IOFactory::createReaderForFile($absolutePath);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($absolutePath);
        $sheet = $spreadsheet->getSheet(0);

        [$colMap, $headerRow] = $this->detectHeaders($sheet);

        $this->assertRequired($colMap);

        $rows = $this->parseDataRows($sheet, $colMap, $headerRow);

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        if (empty($rows)) {
            throw new \RuntimeException('No data rows found in the Excel file.', 422);
        }

        return $rows;
    }

    /**
     * Scan rows 1-10 to find the header row.
     * Returns [colMap, headerRowNumber] where colMap is col-letter → canonical-key.
     *
     * @return array{0: array<string,string>, 1: int}
     */
    private function detectHeaders(Worksheet $sheet): array
    {
        $highestCol = $sheet->getHighestDataColumn();
        $highestColIdx = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestCol);

        for ($row = 1; $row <= 10; $row++) {
            $map = [];
            for ($colIdx = 1; $colIdx <= $highestColIdx; $colIdx++) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx);
                $cellVal = $sheet->getCell($colLetter . $row)->getValue();
                if ($cellVal === null || trim((string) $cellVal) === '') {
                    continue;
                }
                $normalized = strtolower(trim((string) $cellVal));
                if (isset(self::COLUMN_MAP[$normalized])) {
                    $map[$colLetter] = self::COLUMN_MAP[$normalized];
                }
            }
            // Require at least SerialNo header to treat this row as the header
            if (in_array('serial_no', $map, true)) {
                return [$map, $row];
            }
        }

        throw new \RuntimeException(
            'Could not find a header row with a "SerialNo" column in the first 10 rows of the Excel file.',
            422
        );
    }

    /** @param array<string,string> $colMap */
    private function assertRequired(array $colMap): void
    {
        $keys = array_values($colMap);
        $missing = [];
        if (! in_array('serial_no', $keys, true)) {
            $missing[] = 'SerialNo';
        }
        if (! in_array('material_code', $keys, true)) {
            $missing[] = 'MaterialCode';
        }
        if (! empty($missing)) {
            throw new \RuntimeException(
                'Missing required columns in Excel: ' . implode(', ', $missing) . '.',
                422
            );
        }
    }

    /**
     * @param  array<string,string>  $colMap  col-letter → canonical-key
     * @return array<int, array{sno: int, serial_no: string, m_lot_number: string|null, material_code: string|null}>
     */
    private function parseDataRows(Worksheet $sheet, array $colMap, int $headerRow): array
    {
        $highestRow = $sheet->getHighestDataRow();
        $rows = [];
        $autoSno = 0;

        for ($row = $headerRow + 1; $row <= $highestRow; $row++) {
            $data = [];
            foreach ($colMap as $col => $key) {
                $raw = $sheet->getCell($col . $row)->getCalculatedValue();
                $data[$key] = ($raw === null || trim((string) $raw) === '')
                    ? null
                    : trim((string) $raw);
            }

            // Skip completely empty rows
            if (($data['serial_no'] ?? null) === null) {
                continue;
            }

            $autoSno++;
            $rows[] = [
                'sno'           => isset($data['sno']) && $data['sno'] !== null
                    ? (int) preg_replace('/\D/', '', $data['sno'])
                    : $autoSno,
                'serial_no'     => (string) $data['serial_no'],
                'm_lot_number'  => $data['m_lot_number'] ?? null,
                'material_code' => $data['material_code'] ?? null,
            ];
        }

        return $rows;
    }
}
