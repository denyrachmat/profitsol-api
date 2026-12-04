<?php

namespace App\Console\Commands;

use App\Models\PORTAL\PortalNotif;
use App\Models\PROMASYS\KbCard;
use App\Models\PROMASYS\KbProject;
use App\Services\PROMASYS\KbNotificationService;
use Illuminate\Console\Command;

class PromasysDueReminders extends Command
{
    protected $signature = 'promasys:due-reminders {--dry-run : Show what would be sent without sending}';

    protected $description = 'Send Promasys due-soon/overdue card reminders based on project settings.';

    public function handle(KbNotificationService $notifications): int
    {
        $now = now();
        $dryRun = (bool) $this->option('dry-run');
        $sent = 0;
        $skipped = 0;

        $projects = KbProject::query()
            ->where('kbp_is_active', true)
            ->get();

        foreach ($projects as $project) {
            $settings = is_array($project->kbp_settings) ? $project->kbp_settings : [];
            $reminder = $settings['reminder'] ?? null;

            if (!is_array($reminder) || empty($reminder['enabled'])) {
                continue;
            }

            $notifyAssignee = array_key_exists('notify_assignee', $reminder)
                ? (bool) $reminder['notify_assignee']
                : true;
            $notifyReporter = (bool) ($reminder['notify_reporter'] ?? false);
            $daysBefore = max(0, (int) ($reminder['days_before'] ?? 0));
            $repeatDaily = array_key_exists('repeat_overdue_daily', $reminder)
                ? (bool) $reminder['repeat_overdue_daily']
                : true;

            if (!$notifyAssignee && !$notifyReporter) {
                continue;
            }

            $threshold = $now->copy()->addDays($daysBefore)->endOfDay();
            $startOfToday = $now->copy()->startOfDay();

            $cards = KbCard::query()
                ->where('kbp_id', $project->id)
                ->whereNull('kbc_completed_at')
                ->whereNotNull('kbc_due_date')
                ->where('kbc_due_date', '<=', $threshold)
                ->get();

            foreach ($cards as $card) {
                $overdue = $card->kbc_due_date !== null
                    && $card->kbc_due_date->lt($startOfToday);

                $recipients = [];

                if ($notifyAssignee && !empty($card->kbc_assignee)) {
                    $recipients[] = $card->kbc_assignee;
                }

                if ($notifyReporter && !empty($card->kbc_reporter)) {
                    $recipients[] = $card->kbc_reporter;
                }

                $recipients = array_values(array_unique(array_filter(
                    array_map(fn ($recipient) => trim((string) $recipient), $recipients)
                )));

                foreach ($recipients as $recipient) {
                    $state = $overdue ? 'overdue' : 'soon';
                    $bucket = $repeatDaily ? $now->format('Y-m-d') : 'once';
                    $dedupeKey = 'promasys-due-' . (int) $card->id . '-'
                        . strtolower($recipient) . '-' . $state . '-' . $bucket;

                    if (PortalNotif::query()->where('pnm_hash_id_location', $dedupeKey)->exists()) {
                        $skipped++;
                        continue;
                    }

                    if ($dryRun) {
                        $this->line(sprintf(
                            '[dry-run] %s -> %s (%s)',
                            $card->kbc_code,
                            $recipient,
                            $overdue ? 'overdue' : 'due soon'
                        ));
                        $sent++;
                        continue;
                    }

                    $notifications->notifyDue($card, 'Promasys', $recipient, $overdue, $dedupeKey);
                    $sent++;
                }
            }
        }

        $this->info("Promasys due reminders: {$sent} sent, {$skipped} skipped.");

        return self::SUCCESS;
    }
}
