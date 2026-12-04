<?php

namespace App\Http\Controllers\API\TICKETING;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Http\Requests\TICKETING\StoreTicketMessageRequest;
use App\Models\TICKETING\Ticket;
use App\Models\TICKETING\TicketMessage;
use App\Services\TICKETING\TicketMessageService;
use Illuminate\Http\Request;

class TicketMessageController extends BaseController
{
    public function __construct(protected TicketMessageService $messages)
    {
    }

    public function index(Request $request, Ticket $ticket)
    {
        $actor = $request->user()->username;

        $messages = $ticket->messages()
            ->when(
                $actor === $ticket->tktt_requester && $actor !== $ticket->tktt_assignee,
                fn ($query) => $query->where('tktm_visibility', 'public')
            )
            ->get();

        return $this->handleResponse($messages, 'Data Found !');
    }

    public function store(StoreTicketMessageRequest $request, Ticket $ticket)
    {
        $message = $this->messages->add(
            $ticket,
            $request->user()->username,
            $request->validated()
        );

        return $this->handleResponse($message, 'Message added.');
    }
}
