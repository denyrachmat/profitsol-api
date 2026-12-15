<?php

namespace App\Http\Controllers\STXI\EMS2;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Services\STXI\EMS2\YeidPoAdvanceExcelWriter;
use App\Services\STXI\EMS2\YeidPoAdvanceService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

class YeidPoAdvanceController extends BaseController
{
    public function __construct(
        private YeidPoAdvanceService $service,
        private YeidPoAdvanceExcelWriter $excelWriter
    ) {
    }

    /**
     * JSON preview for the CMS form action.
     */
    public function generate(Request $request)
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(600);

        try {
            $report = $this->service->build(
                $this->validatedInput($request),
                $this->username($request)
            );

            return $this->handleResponse($report, 'Data Found !!');
        } catch (ValidationException $e) {
            return $this->handleError('Validation failed.', $e->errors(), 422);
        } catch (Throwable $e) {
            return $this->handleError(
                'Failed to generate YEID PO Advance: ' . $e->getMessage(),
                [],
                422
            );
        }
    }

    /**
     * XLSX export using the same generated report.
     */
    public function export(Request $request)
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(600);

        try {
            $report = $this->service->build(
                $this->validatedInput($request),
                $this->username($request)
            );

            $spreadsheet = $this->excelWriter->build($report);
            $filename = 'YEID_PO_Advance_' . now()->format('Ymd_His') . '.xlsx';

            $tempBase = tempnam(sys_get_temp_dir(), 'yeid_po_advance_');
            if ($tempBase === false) {
                throw new \RuntimeException('Unable to create a temporary export file.');
            }

            @unlink($tempBase);
            $tempPath = $tempBase . '.xlsx';

            try {
                (new Xlsx($spreadsheet))->save($tempPath);
            } catch (Throwable $e) {
                @unlink($tempPath);
                throw $e;
            } finally {
                $spreadsheet->disconnectWorksheets();
            }

            return response()
                ->download($tempPath, $filename)
                ->deleteFileAfterSend(true);
        } catch (ValidationException $e) {
            return $this->handleError('Validation failed.', $e->errors(), 422);
        } catch (Throwable $e) {
            return $this->handleError(
                'Failed to export YEID PO Advance: ' . $e->getMessage(),
                [],
                422
            );
        }
    }

    /**
     * @return array{fc_month: int, grp_files: array<int, mixed>, forecast_files: array<int, mixed>, po_eta_offset_days: int, as_of_date: string, mrp_received: string, duplicate_strategy: string}
     */
    private function validatedInput(Request $request): array
    {
        $fcMonth = $request->input('fc_month');

        if (!is_numeric($fcMonth) || (int) $fcMonth < 1 || (int) $fcMonth > 36) {
            throw ValidationException::withMessages([
                'fc_month' => 'Number of FC Month is required and must be between 1 and 36.',
            ]);
        }

        $grpFiles = $this->normalizeList($request->input('grp_files'));
        $forecastFiles = $this->normalizeList($request->input('forecast_files'));

        if ($grpFiles === [] && $forecastFiles === []) {
            throw ValidationException::withMessages([
                'forecast_files' => 'Select at least one forecast file or GRP file.',
            ]);
        }

        $poEtaOffset = $request->input('po_eta_offset_days', 75);
        if (!is_numeric($poEtaOffset) || (int) $poEtaOffset < 0 || (int) $poEtaOffset > 365) {
            throw ValidationException::withMessages([
                'po_eta_offset_days' => 'PO ETA offset must be between 0 and 365 days.',
            ]);
        }

        $asOf = $this->parseDate($request->input('as_of_date'), 'as_of_date') ?? now()->startOfDay();
        $mrpReceived = $this->parseDate($request->input('mrp_received'), 'mrp_received')
            ?? $asOf->copy();

        $duplicateStrategy = $request->input('duplicate_strategy');
        if (!in_array($duplicateStrategy, ['latest', 'sum'], true)) {
            $duplicateStrategy = 'latest';
        }

        return [
            'fc_month' => (int) $fcMonth,
            'grp_files' => $grpFiles,
            'forecast_files' => $forecastFiles,
            'po_eta_offset_days' => (int) $poEtaOffset,
            'as_of_date' => $asOf->toDateString(),
            'mrp_received' => $mrpReceived->toDateString(),
            'duplicate_strategy' => $duplicateStrategy,
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function normalizeList(mixed $input): array
    {
        if (is_string($input)) {
            $decoded = json_decode($input, true);
            $input = json_last_error() === JSON_ERROR_NONE && is_array($decoded) ? $decoded : [$input];
        }

        if (!is_array($input)) {
            return [];
        }

        if (
            isset($input['path']) || isset($input['id']) || isset($input['value'])
            || isset($input['file']) || isset($input['file_path'])
        ) {
            $input = [$input];
        }

        $list = [];
        foreach ($input as $entry) {
            if (is_string($entry)) {
                $entry = trim($entry);
                if ($entry !== '') {
                    $list[] = $entry;
                }
                continue;
            }

            if (is_array($entry)) {
                $list[] = $entry;
            }
        }

        return array_slice($list, 0, 10);
    }

    private function parseDate(mixed $value, string $field): ?Carbon
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->startOfDay();
        } catch (Throwable $e) {
            throw ValidationException::withMessages([
                $field => 'Invalid date format.',
            ]);
        }
    }

    private function username(Request $request): ?string
    {
        $username = $request->header('username')
            ?? $request->input('u_username')
            ?? $request->input('username');

        return is_string($username) && trim($username) !== '' ? trim($username) : null;
    }
}
