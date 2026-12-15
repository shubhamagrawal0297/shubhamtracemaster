<?php

namespace App\Services;

use App\Models\CustomerLabel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerLabelBlockService
{
  private const SAMPLE_FILENAME = 'block-customer-serial-sample.xlsx';

  private const HEADER_SERIAL = 'Customer Serial';

  private const HEADER_REASON = 'Reason';

  public function downloadSampleExcel(): StreamedResponse
  {
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Block Serials');

    $sheet->setCellValue('A1', self::HEADER_SERIAL);
    $sheet->setCellValue('B1', self::HEADER_REASON);

    $sheet->setCellValue('A2', 'UC007PICLOC00001');
    $sheet->setCellValue('B2', 'Quality defect found');
    $sheet->setCellValue('A3', 'UC007PICLOC00002');
    $sheet->setCellValue('B3', 'Customer complaint');
    $sheet->setCellValue('A4', 'UC007PICLOC00003');
    $sheet->setCellValue('B4', 'Warranty return');

    $sheet->getColumnDimension('A')->setWidth(32);
    $sheet->getColumnDimension('B')->setWidth(40);

    $headerStyle = [
      'font' => ['bold' => true],
    ];
    $sheet->getStyle('A1:B1')->applyFromArray($headerStyle);

    return response()->streamDownload(function () use ($spreadsheet) {
      $writer = new Xlsx($spreadsheet);
      $writer->save('php://output');
      $spreadsheet->disconnectWorksheets();
    }, self::SAMPLE_FILENAME, [
      'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ]);
  }

  /**
   * @return array{
   *   labels_blocked: int,
   *   labels_already_blocked: int,
   *   labels_not_found: int,
   *   not_found_serials: list<string>
   * }
   */
  public function uploadBlockExcel(UploadedFile $file, int $userId, string $action = 'block'): array
  {
    if ($userId <= 0) {
      throw new \RuntimeException('Authenticated user is required.', 401);
    }

    if (! in_array($action, ['block', 'unblock'], true)) {
      throw new \InvalidArgumentException('Action must be "block" or "unblock".', 422);
    }

    $rows = $this->readRowsFromExcel($file);
    if ($rows === []) {
      throw new \InvalidArgumentException('No customer serial numbers found in the Excel file.', 422);
    }

    if ($action === 'unblock') {
      return $this->processUnblockRows($rows, $userId);
    }

    return $this->processBlockRows($rows, $userId);
  }

  /**
   * Unblock a single customer label by its ID.
   *
   * @return array{customer_label: string, unblocked: bool}
   */
  public function unblockSingleLabel(int $labelId, int $userId, string $reason): array
  {
    if ($userId <= 0) {
      throw new \RuntimeException('Authenticated user is required.', 401);
    }

    $reason = trim($reason);
    if ($reason === '') {
      throw new \InvalidArgumentException('A reason is required to unblock a customer serial.', 422);
    }

    $label = CustomerLabel::query()->find($labelId);

    if (! $label) {
      throw new \InvalidArgumentException('Customer serial not found.', 404);
    }

    if (! $label->is_blocked) {
      throw new \InvalidArgumentException('This customer serial is not blocked.', 422);
    }

    $now = now();
    $label->is_blocked = false;
    $label->blocked_at = null;
    $label->blocked_by = null;
    $label->blocked_reason = null;
    $label->unblocked_at = $now;
    $label->unblocked_by = $userId;
    $label->unblocked_reason = $reason;
    $label->save();

    return [
      'customer_label' => (string) $label->customer_label,
      'unblocked' => true,
    ];
  }

  // [Kiran-Designx | 2026-06-30] Added status param to support listing unblocked serials alongside blocked ones
  /**
   * @return array{
   *   rows: list<array{
   *     customer_label_id: int,
   *     customer_label: string,
   *     model_name: string|null,
   *     blocked_at: string|null,
   *     blocked_by_name: string|null,
   *     blocked_reason: string|null,
   *     unblocked_at: string|null,
   *     unblocked_by_name: string|null,
   *     unblocked_reason: string|null
   *   }>,
   *   total: int,
   *   limit: int,
   *   offset: int,
   *   search: string,
   *   status: string
   * }
   */
  public function listBlockedLabels(int $limit = 10, int $offset = 0, string $search = '', string $status = 'blocked'): array
  {
    $loggedInUser = auth()->user();
    $limit = max(1, min($limit, 100));
    $offset = max(0, $offset);
    $search = trim($search);
    $showUnblocked = $status === 'unblocked';

    $query = CustomerLabel::query()
      ->leftJoin('production_models', 'production_models.id', '=', 'customer_labels.production_model_id')
      ->leftJoin('users as blocked_by_users', 'blocked_by_users.id', '=', 'customer_labels.blocked_by')
      ->leftJoin('users as unblocked_by_users', 'unblocked_by_users.id', '=', 'customer_labels.unblocked_by')
      ->select(
        'customer_labels.*',
        'production_models.name as _model_name',
        'blocked_by_users.name as _blocked_by_name',
        'unblocked_by_users.name as _unblocked_by_name'
      )
      ->where('customer_labels.is_blocked', ! $showUnblocked)
      ->when($showUnblocked, function ($q) {
        $q->whereNotNull('customer_labels.unblocked_at');
      })
      // [Kiran-Designx | 2026-07-27] Only restrict Operator to a line when line_id is assigned; Quality-only users see all
      ->when($loggedInUser && (int) $loggedInUser->role_id === 3 && (int) ($loggedInUser->line_id ?? 0) > 0, function ($q) use ($loggedInUser) {
        $q->whereHas('productionPlanning', function ($planningQuery) use ($loggedInUser) {
          $planningQuery->where('line_id', (int) $loggedInUser->line_id);
        });
      })
      ->when($search !== '', function ($q) use ($search, $showUnblocked) {
        $like = '%'.addcslashes($search, '%_\\').'%';
        $q->where(function ($inner) use ($like, $showUnblocked) {
          $inner->where('customer_labels.customer_label', 'like', $like)
            ->orWhere('production_models.name', 'like', $like);
          if ($showUnblocked) {
            $inner->orWhere('customer_labels.unblocked_reason', 'like', $like)
              ->orWhere('unblocked_by_users.name', 'like', $like)
              ->orWhereRaw("DATE_FORMAT(customer_labels.unblocked_at, '%d %b %Y') like ?", [$like])
              ->orWhereRaw("DATE_FORMAT(customer_labels.unblocked_at, '%Y-%m-%d') like ?", [$like]);
          } else {
            $inner->orWhere('customer_labels.blocked_reason', 'like', $like)
              ->orWhere('blocked_by_users.name', 'like', $like)
              ->orWhereRaw("DATE_FORMAT(customer_labels.blocked_at, '%d %b %Y') like ?", [$like])
              ->orWhereRaw("DATE_FORMAT(customer_labels.blocked_at, '%Y-%m-%d') like ?", [$like]);
          }
        });
      });

    $total = (clone $query)->count('customer_labels.id');

    $orderColumn = $showUnblocked ? 'customer_labels.unblocked_at' : 'customer_labels.blocked_at';

    $rows = $query
      ->orderByDesc($orderColumn)
      ->orderByDesc('customer_labels.id')
      ->offset($offset)
      ->limit($limit)
      ->get()
      ->map(fn (CustomerLabel $label) => [
        'customer_label_id' => (int) $label->id,
        'customer_label' => (string) ($label->customer_label ?? ''),
        'model_name' => (string) ($label->_model_name ?? ''),
        'blocked_at' => $label->blocked_at?->toIso8601String(),
        'blocked_by_name' => (string) ($label->_blocked_by_name ?? ''),
        'blocked_reason' => $label->blocked_reason ? (string) $label->blocked_reason : null,
        'unblocked_at' => $label->unblocked_at?->toIso8601String(),
        'unblocked_by_name' => (string) ($label->_unblocked_by_name ?? ''),
        'unblocked_reason' => $label->unblocked_reason ? (string) $label->unblocked_reason : null,
      ])
      ->values()
      ->all();

    return [
      'rows' => $rows,
      'total' => $total,
      'limit' => $limit,
      'offset' => $offset,
      'search' => $search,
      'status' => $showUnblocked ? 'unblocked' : 'blocked',
    ];
  }

  /**
   * @param  list<array{serial: string, reason: string|null}>  $rows
   * @return array{
   *   labels_blocked: int,
   *   labels_already_blocked: int,
   *   labels_not_found: int,
   *   not_found_serials: list<string>
   * }
   */
  private function processBlockRows(array $rows, int $userId): array
  {
    $labelsBlocked = 0;
    $labelsAlreadyBlocked = 0;
    $notFoundSerials = [];

    DB::transaction(function () use ($rows, $userId, &$labelsBlocked, &$labelsAlreadyBlocked, &$notFoundSerials) {
      $now = now();

      foreach ($rows as $row) {
        $serial = $row['serial'];
        $reason = $row['reason'];

        $label = CustomerLabel::query()
          ->where('customer_label', $serial)
          ->first();

        if (! $label) {
          $notFoundSerials[] = $serial;
          continue;
        }

        if ($label->is_blocked) {
          $labelsAlreadyBlocked++;
          continue;
        }

        $label->is_blocked = true;
        $label->blocked_at = $now;
        $label->blocked_by = $userId;
        $label->blocked_reason = $reason;
        $label->save();
        $labelsBlocked++;
      }
    });

    return [
      'labels_blocked' => $labelsBlocked,
      'labels_already_blocked' => $labelsAlreadyBlocked,
      'labels_not_found' => count($notFoundSerials),
      'not_found_serials' => array_values($notFoundSerials),
    ];
  }

  /**
   * @param  list<array{serial: string, reason: string|null}>  $rows
   * @return array{
   *   labels_unblocked: int,
   *   labels_not_blocked: int,
   *   labels_not_found: int,
   *   not_found_serials: list<string>
   * }
   */
  private function processUnblockRows(array $rows, int $userId): array
  {
    $labelsUnblocked = 0;
    $labelsNotBlocked = 0;
    $notFoundSerials = [];

    DB::transaction(function () use ($rows, $userId, &$labelsUnblocked, &$labelsNotBlocked, &$notFoundSerials) {
      $now = now();

      foreach ($rows as $row) {
        $serial = $row['serial'];
        $reason = $row['reason'];

        $label = CustomerLabel::query()
          ->where('customer_label', $serial)
          ->first();

        if (! $label) {
          $notFoundSerials[] = $serial;
          continue;
        }

        if (! $label->is_blocked) {
          $labelsNotBlocked++;
          continue;
        }

        $label->is_blocked = false;
        $label->blocked_at = null;
        $label->blocked_by = null;
        $label->blocked_reason = null;
        $label->unblocked_at = $now;
        $label->unblocked_by = $userId;
        $label->unblocked_reason = $reason;
        $label->save();
        $labelsUnblocked++;
      }
    });

    return [
      'labels_unblocked' => $labelsUnblocked,
      'labels_not_blocked' => $labelsNotBlocked,
      'labels_not_found' => count($notFoundSerials),
      'not_found_serials' => array_values($notFoundSerials),
    ];
  }

  /**
   * @return list<array{serial: string, reason: string|null}>
   */
  private function readRowsFromExcel(UploadedFile $file): array
  {
    $path = $file->getRealPath();
    if (! $path) {
      throw new \RuntimeException('Could not read the uploaded Excel file.', 422);
    }

    $reader = IOFactory::createReaderForFile($path);
    $reader->setReadDataOnly(true);
    $spreadsheet = $reader->load($path);
    $sheet = $spreadsheet->getSheet(0);
    $highestRow = (int) $sheet->getHighestDataRow();

    $rows = [];
    $seen = [];

    for ($row = 1; $row <= $highestRow; $row++) {
      $serial = trim((string) $sheet->getCell('A'.$row)->getValue());
      if ($serial === '') {
        continue;
      }

      if ($row === 1 && $this->isHeaderValue($serial)) {
        continue;
      }

      $normalized = $this->normalizeSerial($serial);
      if ($normalized === '' || isset($seen[$normalized])) {
        continue;
      }

      $reason = trim((string) $sheet->getCell('B'.$row)->getValue());
      $reason = $reason !== '' ? $reason : null;

      $seen[$normalized] = true;
      $rows[] = ['serial' => $normalized, 'reason' => $reason];
    }

    $spreadsheet->disconnectWorksheets();
    unset($spreadsheet);

    return $rows;
  }

  private function isHeaderValue(string $value): bool
  {
    $normalized = strtolower(preg_replace('/\s+/', ' ', trim($value)) ?? '');

    return in_array($normalized, [
      'customer serial',
      'customer serial number',
      'customer label',
      'serial',
      'serial number',
    ], true);
  }

  private function normalizeSerial(string $value): string
  {
    return trim($value);
  }
}
