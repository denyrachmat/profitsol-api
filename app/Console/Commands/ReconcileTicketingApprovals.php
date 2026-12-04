<?php

namespace App\Console\Commands;

use App\Services\TICKETING\TicketCardSyncService;
use App\Services\TICKETING\TicketService;
use Illuminate\Console\Command;

class ReconcileTicketingApprovals extends Command
{
    protected $signature = 'ticketing:reconcile-approvals';

    protected $description = 'Reconcile tickets stuck in waiting_approval with AMS state and sync linked tickets from Promasys (lost callback safety net).';

    public function handle(TicketService $tickets, TicketCardSyncService $cards): int
    {
        $reconciled = $tickets->reconcileWaitingApprovals();
        $synced = $cards->reconcileAll();

        $this->info("Reconciled {$reconciled} approval(s); synced {$synced} linked ticket(s) from Promasys.");

        return self::SUCCESS;
    }
}
