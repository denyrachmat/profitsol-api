<?php

namespace App\Services\CMS;

use App\Models\AMS\ApprovalHistDetail;
use App\Models\AMS\ApprovalTokenDetail;
use App\Models\CMS\CmsFormDraft;
use App\Models\CMS\FormAMSMapDet;
use App\Models\CMS\FormAnswerUserDet;
use App\Models\CMS\FormSubmission;
use App\Models\CMS\FormSubmissionItem;
use App\Models\TICKETING\Ticket;
use App\Jobs\CMS\ProcessFormSubmissionItem;
use App\Services\TICKETING\TicketService;
use Illuminate\Support\Facades\Log;

/**
 * Reconciles CMS submissions that are held for AMS approval.
 *
 * The submission is normally released/cancelled by the AMS onDone HTTP
 * callback (FormController::updateAMSMapping). That callback is best-effort:
 * when it is lost (multi-node deployment, network/timeout, restart) the
 * submission stays stuck as `awaiting_approval` and the row can never be
 * edited again. This reconciler treats the AMS tables as the source of truth
 * so the terminal state is eventually picked up.
 *
 * AMS terminal-state signals:
 *  - Approved: the approval token row is soft-deleted (ApprovalActionTraits
 *    deletes it once the final step is approved).
 *  - Rejected: the approval token is still active but all of its history rows
 *    were soft-deleted (ApprovalActionTraits deletes them on reject).
 */
class FormApprovalReconciler
{
    public const OUTCOME_APPROVED = 'approved';
    public const OUTCOME_REJECTED = 'rejected';

    /**
     * Reconcile all held submissions of a form (optionally a single batch).
     *
     * @return int number of submissions moved out of awaiting_approval
     */
    public function reconcileForm(int $cfmId, $batchId = null): int
    {
        $query = FormSubmission::query()
            ->where('cfm_id', $cfmId)
            ->where('status', FormSubmission::STATUS_AWAITING_APPROVAL);

        if ($batchId !== null && $batchId !== '') {
            $query->where('cfaud_batch', (int) $batchId);
        }

        $reconciled = 0;

        foreach ($query->get() as $submission) {
            $map = FormAMSMapDet::query()
                ->where('cfamd_cfm_id', (int) $submission->cfm_id)
                ->where('cfamd_cfaud_batch', (int) $submission->cfaud_batch)
                ->where(function ($q) {
                    $q->where('cfamd_desc', '!=', 'delete')->orWhereNull('cfamd_desc');
                })
                ->first();

            $token = trim((string) ($map->cfamd_amstd_token ?? ''));
            if ($token === '') {
                continue;
            }

            $outcome = $this->resolveOutcome($token);
            if ($outcome === null) {
                // Approval is still in progress; leave it held.
                continue;
            }

            if ($outcome === self::OUTCOME_APPROVED) {
                $this->release($submission);
            } else {
                $this->cancel($submission, 'Approval was rejected.');
            }

            $this->forgetMapping((int) $submission->cfm_id, (int) $submission->cfaud_batch);
            $reconciled++;
        }

        $reconciled += $this->reconcileDeleteMappings($cfmId, $batchId);

        return $reconciled;
    }

    /**
     * Reconcile pending delete approvals (cfamd_desc = 'delete').
     *
     * @return int number of delete requests finalized
     */
    public function reconcileDeleteMappings(int $cfmId, $batchId = null): int
    {
        $query = FormAMSMapDet::query()
            ->where('cfamd_cfm_id', $cfmId)
            ->where('cfamd_desc', 'delete');

        if ($batchId !== null && $batchId !== '') {
            $query->where('cfamd_cfaud_batch', (int) $batchId);
        }

        $finalized = 0;

        foreach ($query->get() as $map) {
            $token = trim((string) ($map->cfamd_amstd_token ?? ''));
            if ($token === '') {
                continue;
            }

            $outcome = $this->resolveOutcome($token);
            if ($outcome === null) {
                continue;
            }

            if ($outcome === self::OUTCOME_APPROVED) {
                $this->deleteAnswers((int) $map->cfamd_cfm_id, (int) $map->cfamd_cfaud_batch);
            }

            $map->delete();
            $finalized++;
        }

        return $finalized;
    }

    protected function deleteAnswers(int $cfmId, int $batchId): void
    {
        $deleted = FormAnswerUserDet::where('cfm_id', $cfmId)
            ->where('cfaud_batch', $batchId)
            ->delete();

        if ($deleted > 0) {
            $this->cancelLinkedTickets($cfmId, $batchId);
        }
    }

    protected function cancelLinkedTickets(int $cfmId, int $batchId): void
    {
        $submissionIds = FormSubmission::query()
            ->where('cfm_id', $cfmId)
            ->where('cfaud_batch', $batchId)
            ->pluck('id');

        if ($submissionIds->isEmpty()) {
            return;
        }

        $references = FormSubmissionItem::query()
            ->whereIn('submission_id', $submissionIds)
            ->whereNotNull('item_reference')
            ->pluck('item_reference')
            ->filter()
            ->unique()
            ->values();

        if ($references->isEmpty()) {
            return;
        }

        $service = app(TicketService::class);

        foreach (Ticket::query()->whereIn('tktt_number', $references)->get() as $ticket) {
            try {
                $service->cancelFromCms(
                    $ticket,
                    'AMS',
                    'CMS form submission deleted after approval. Ticket cancelled automatically.'
                );
            } catch (\Throwable $e) {
                Log::error('CMS delete-approval ticket cancellation failed', [
                    'ticket_id' => (int) $ticket->id,
                    'form_id' => $cfmId,
                    'batch_id' => $batchId,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Resolve the AMS outcome for a token.
     *
     * @return string|null OUTCOME_APPROVED, OUTCOME_REJECTED, or null when
     *                     the approval is still pending / unknown.
     */
    public function resolveOutcome(string $token): ?string
    {
        $tokenRow = ApprovalTokenDetail::withTrashed()
            ->where('amstd_token', $token)
            ->first();

        if ($tokenRow === null) {
            // No token row at all: cannot infer a terminal state safely.
            return null;
        }

        if ($tokenRow->deleted_at !== null) {
            return self::OUTCOME_APPROVED;
        }

        $history = ApprovalHistDetail::withTrashed()
            ->where('amstd_token', $token)
            ->get(['id', 'deleted_at']);

        if ($history->isNotEmpty() && $history->every(fn ($row) => $row->deleted_at !== null)) {
            return self::OUTCOME_REJECTED;
        }

        return null;
    }

    public function release(FormSubmission $submission): void
    {
        if ($submission->status === FormSubmission::STATUS_AWAITING_APPROVAL) {
            $submission->update(['status' => FormSubmission::STATUS_PENDING]);
        }

        // Approved: the submitted draft leaves "My drafts".
        $this->linkedDrafts($submission)->delete();

        $items = FormSubmissionItem::query()
            ->where('submission_id', $submission->id)
            ->whereNull('dispatched_at')
            ->whereIn('status', [
                FormSubmissionItem::STATUS_PENDING,
                FormSubmissionItem::STATUS_RETRYING,
            ])
            ->orderBy('id')
            ->get();

        foreach ($items as $item) {
            try {
                ProcessFormSubmissionItem::dispatch((int) $item->id)
                    ->onQueue('cms_submissions');
                $item->update(['dispatched_at' => now()]);
            } catch (\Throwable $e) {
                Log::error('CMS held submission dispatch failed', [
                    'submission_item_id' => (int) $item->id,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }

    public function cancel(FormSubmission $submission, string $reason): void
    {
        FormSubmissionItem::query()
            ->where('submission_id', $submission->id)
            ->whereIn('status', [
                FormSubmissionItem::STATUS_PENDING,
                FormSubmissionItem::STATUS_RETRYING,
                FormSubmissionItem::STATUS_PROCESSING,
            ])
            ->update([
                'status' => FormSubmissionItem::STATUS_FAILED,
                'last_error' => $reason,
                'completed_at' => now(),
            ]);

        $submission->update([
            'status' => FormSubmission::STATUS_FAILED,
            'last_error' => $reason,
            'completed_at' => now(),
        ]);

        // Rejected: keep the draft in "My drafts" with the reason so the user
        // can review and resubmit.
        $this->linkedDrafts($submission)->update([
            'cfd_status' => 'rejected',
            'cfd_reject_reason' => $reason,
        ]);
    }

    protected function linkedDrafts(FormSubmission $submission)
    {
        $query = CmsFormDraft::query()->where('cfd_status', 'pending_approval');

        if (!empty($submission->submission_key)) {
            return $query->where('cfd_submission_key', $submission->submission_key);
        }

        return $query
            ->where('cfm_id', (int) $submission->cfm_id)
            ->where('cfd_cfaud_batch', (int) $submission->cfaud_batch);
    }

    protected function forgetMapping(int $cfmId, int $batchId): void
    {
        FormAMSMapDet::query()
            ->where('cfamd_cfm_id', $cfmId)
            ->where('cfamd_cfaud_batch', $batchId)
            ->where(function ($q) {
                $q->where('cfamd_desc', '!=', 'delete')->orWhereNull('cfamd_desc');
            })
            ->delete();
    }
}
