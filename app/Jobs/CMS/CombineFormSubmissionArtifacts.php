<?php

namespace App\Jobs\CMS;

use App\Models\CMS\FormSubmissionArtifact;
use App\Models\CMS\FormSubmissionItem;
use App\Services\CMS\ExcelArtifactCombiner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CombineFormSubmissionArtifacts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 180;

    public bool $failOnTimeout = true;

    public function __construct(
        public int $submissionId,
        public string $actionKey
    ) {
        $this->onQueue('cms_submissions');
    }

    public function handle(): void
    {
        $artifact = FormSubmissionArtifact::query()
            ->where('submission_id', $this->submissionId)
            ->where('action_key', $this->actionKey)
            ->first();

        if ($artifact === null || $artifact->status === FormSubmissionArtifact::STATUS_SUCCESS) {
            return;
        }

        $claimed = FormSubmissionArtifact::query()
            ->whereKey($artifact->id)
            ->where('status', FormSubmissionArtifact::STATUS_QUEUED)
            ->update([
                'status' => FormSubmissionArtifact::STATUS_PROCESSING,
                'error' => null,
            ]);

        if ($claimed === 0) {
            return;
        }

        try {
            $items = FormSubmissionItem::query()
                ->where('submission_id', $this->submissionId)
                ->where('action_key', $this->actionKey)
                ->where('status', FormSubmissionItem::STATUS_SUCCESS)
                ->orderBy('item_index')
                ->get();

            if ($items->isEmpty()) {
                throw new \RuntimeException('No successful queue items were found to combine.');
            }

            $files = [];
            foreach ($items as $item) {
                $result = json_decode((string) $item->result, true);
                $fileName = is_array($result) ? ($result['file_name'] ?? null) : null;

                if (!is_string($fileName) || $fileName === '') {
                    throw new \RuntimeException('A queue item is missing its downloaded file.');
                }

                $extension = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));
                if (!in_array($extension, ['xlsx', 'xls'], true)) {
                    throw new \RuntimeException('Only Excel (.xlsx/.xls) downloads can be combined.');
                }

                $path = Storage::disk('public')->path('downloads/' . $fileName);
                if (!is_file($path)) {
                    throw new \RuntimeException('A downloaded Excel file could not be found.');
                }

                $files[] = $path;
            }

            $directory = Storage::disk('public')->path('downloads');
            if (!is_dir($directory)) {
                @mkdir($directory, 0755, true);
            }

            $combinedName = 'combined_' . (string) Str::ulid() . '.xlsx';
            $combinedPath = $directory . DIRECTORY_SEPARATOR . $combinedName;
            $sheetCount = (new ExcelArtifactCombiner())->merge($files, $combinedPath);
            $baseUrl = rtrim((string) env('APP_URL_DOWNLOAD', config('app.url') . '/storage/'), '/');

            $artifact->update([
                'status' => FormSubmissionArtifact::STATUS_SUCCESS,
                'file_name' => $combinedName,
                'file_path' => $baseUrl . '/downloads/' . rawurlencode($combinedName),
                'item_count' => $items->count(),
                'error' => null,
            ]);

            if ($sheetCount <= 0) {
                throw new \RuntimeException('The combined Excel file contains no worksheets.');
            }
        } catch (\Throwable $e) {
            $artifact->update([
                'status' => FormSubmissionArtifact::STATUS_FAILED,
                'error' => mb_substr($e->getMessage(), 0, 1000),
            ]);
        }
    }

    public function failed(\Throwable $e): void
    {
        FormSubmissionArtifact::query()
            ->where('submission_id', $this->submissionId)
            ->where('action_key', $this->actionKey)
            ->where('status', '!=', FormSubmissionArtifact::STATUS_SUCCESS)
            ->update([
                'status' => FormSubmissionArtifact::STATUS_FAILED,
                'error' => mb_substr($e->getMessage(), 0, 1000),
            ]);
    }
}
