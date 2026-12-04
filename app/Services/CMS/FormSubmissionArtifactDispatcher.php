<?php

namespace App\Services\CMS;

use App\Http\Controllers\API\CMS\FormController;
use App\Jobs\CMS\CombineFormSubmissionArtifacts;
use App\Models\CMS\FormSubmission;
use App\Models\CMS\FormSubmissionArtifact;
use App\Models\CMS\FormSubmissionItem;
use App\Support\CMS\SubmitConfigParser;
use Illuminate\Support\Facades\Schema;

final class FormSubmissionArtifactDispatcher
{
    public function maybeDispatch(int $submissionId, string $actionKey): void
    {
        if (!Schema::connection('sqlsrv_cms')->hasTable('cms_form_submission_artifacts')) {
            return;
        }

        $parent = FormSubmission::find($submissionId);
        if ($parent === null) {
            return;
        }

        $setup = app(FormController::class)->getSetupFormsForForm((string) $parent->cfm_id);
        $parsed = (new SubmitConfigParser())->parse($setup);
        $action = null;

        foreach ($parsed['actions'] as $candidate) {
            if ($candidate['action_key'] === $actionKey) {
                $action = $candidate;
                break;
            }
        }

        if ($action === null || !filter_var($action['config']['combine'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $items = FormSubmissionItem::query()
            ->where('submission_id', $submissionId)
            ->where('action_key', $actionKey)
            ->get();

        if ($items->isEmpty()) {
            return;
        }

        foreach ($items as $item) {
            if ($item->status !== FormSubmissionItem::STATUS_SUCCESS) {
                return;
            }
        }

        $artifact = FormSubmissionArtifact::firstOrCreate(
            [
                'submission_id' => $submissionId,
                'action_key' => $actionKey,
            ],
            [
                'format' => 'xlsx',
                'status' => FormSubmissionArtifact::STATUS_PENDING,
                'item_count' => $items->count(),
            ]
        );

        if (in_array($artifact->status, [
            FormSubmissionArtifact::STATUS_QUEUED,
            FormSubmissionArtifact::STATUS_PROCESSING,
            FormSubmissionArtifact::STATUS_SUCCESS,
            FormSubmissionArtifact::STATUS_FAILED,
        ], true)) {
            return;
        }

        $artifact->update([
            'status' => FormSubmissionArtifact::STATUS_QUEUED,
            'item_count' => $items->count(),
            'error' => null,
        ]);

        try {
            CombineFormSubmissionArtifacts::dispatch($submissionId, $actionKey)
                ->onQueue('cms_submissions');
        } catch (\Throwable $e) {
            $artifact->update([
                'status' => FormSubmissionArtifact::STATUS_FAILED,
                'error' => mb_substr($e->getMessage(), 0, 1000),
            ]);
        }
    }
}
