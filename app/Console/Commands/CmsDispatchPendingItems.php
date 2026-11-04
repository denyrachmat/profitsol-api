<?php

namespace App\Console\Commands;

use App\Jobs\CMS\ProcessFormSubmissionItem;
use App\Models\CMS\FormSubmissionItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CmsDispatchPendingItems extends Command
{
    protected $signature = 'cms:dispatch-pending-items {--limit=100} {--dry-run}';

    protected $description = 'Dispatch persisted CMS submission items that were never successfully queued (manual recovery).';

    public function handle(): int
    {
        $limit = (int) $this->option('limit');
        if ($limit < 1) {
            $limit = 100;
        }

        $dryRun = (bool) $this->option('dry-run');

        $eligibleQuery = FormSubmissionItem::query()
            ->whereNull('dispatched_at')
            ->whereIn('status', ['pending', 'retrying']);

        $eligible = (clone $eligibleQuery)->count();
        $skipped = FormSubmissionItem::query()
            ->whereNull('dispatched_at')
            ->whereNotIn('status', ['pending', 'retrying'])
            ->count();

        $items = (clone $eligibleQuery)->orderBy('id')->limit($limit)->get();
        $dispatched = 0;
        $failed = 0;

        if ($dryRun) {
            $this->line('mode=dry-run');
        } else {
            foreach ($items as $item) {
                try {
                    ProcessFormSubmissionItem::dispatch($item->id)->onQueue('cms_submissions');
                    $item->forceFill(['dispatched_at' => now()])->save();
                    $dispatched++;
                } catch (\Throwable $e) {
                    $failed++;
                    $this->error('Dispatch failed for item ' . $item->id . ' (' . get_class($e) . ').');
                    Log::warning('CMS pending dispatch failed.', [
                        'submission_item_id' => $item->id,
                        'exception' => get_class($e),
                    ]);
                }
            }
        }

        $this->line('eligible=' . $eligible
            . ' dispatched=' . $dispatched
            . ' failed=' . $failed
            . ' skipped=' . $skipped);

        return $failed > 0 ? 1 : 0;
    }
}
