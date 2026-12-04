<?php

namespace App\Http\Controllers\API\TICKETING;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Models\TICKETING\Ticket;
use App\Services\TICKETING\TicketApprovalService;
use App\Services\TICKETING\TicketService;
use Illuminate\Http\Request;

class TicketApprovalController extends BaseController
{
    public function __construct(protected TicketService $tickets)
    {
    }

    public function callback(Request $request)
    {
        $expected = TicketApprovalService::callbackKey();

        if ($expected === '' || !hash_equals($expected, (string) $request->header('X-Ticketing-Key'))) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $data = $request->validate([
            'ticket_id' => ['required', 'integer'],
            'approval.status' => ['nullable', 'string'],
        ]);

        $status = strtolower((string) ($request->input('approval.status') ?? ''));

        if (!in_array($status, ['approve', 'approved', 'reject', 'rejected'], true)) {
            return $this->handleResponse(null, 'Approval event ignored.');
        }

        $ticket = Ticket::find((int) $data['ticket_id']);

        if (!$ticket) {
            return $this->handleResponse(null, 'Approval event ignored.');
        }

        $this->tickets->handleApproval(
            $ticket,
            in_array($status, ['approve', 'approved'], true) ? 'approved' : 'rejected',
            $request->input('approval.username')
        );

        return $this->handleResponse(null, 'Approval recorded.');
    }
}
