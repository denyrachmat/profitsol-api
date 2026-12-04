<?php

namespace App\Http\Controllers\API\TICKETING;

use App\Exceptions\TICKETING\TicketConflictException;
use App\Http\Controllers\API\PORTAL\BaseController;
use App\Http\Requests\TICKETING\DeleteTicketRequest;
use App\Http\Requests\TICKETING\LinkTicketCardRequest;
use App\Http\Requests\TICKETING\StoreTicketRequest;
use App\Http\Requests\TICKETING\UpdateTicketRequest;
use App\Models\AMS\ApprovalMaster;
use App\Models\PROMASYS\KbProject;
use App\Models\TICKETING\Ticket;
use App\Services\TICKETING\TicketService;
use Illuminate\Http\Request;

class TicketController extends BaseController
{
    public function __construct(protected TicketService $tickets)
    {
    }

    public function index(Request $request)
    {
        $actor = $request->user()->username;

        return $this->handleResponse(
            $this->tickets->list($actor, $request->only([
                'status',
                'queue_id',
                'assignee',
                'requester',
                'search',
                'page',
                'per_page',
            ])),
            'Data Found !'
        );
    }

    public function store(StoreTicketRequest $request)
    {
        $actor = $request->user()->username;
        $data = $request->validated();
        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));

        if (empty($data['tktt_source_ref']) && $idempotencyKey !== '') {
            $data['tktt_source'] = 'cms';
            $data['tktt_source_ref'] = mb_substr($idempotencyKey, 0, 100);
        }

        $ticket = $this->tickets->create($actor, $data);

        return $this->handleResponse($this->tickets->show($ticket, $actor), 'Ticket created.');
    }

    public function show(Request $request, Ticket $ticket)
    {
        return $this->handleResponse(
            $this->tickets->show($ticket, $request->user()->username),
            'Data Found !'
        );
    }

    public function update(UpdateTicketRequest $request, Ticket $ticket)
    {
        $actor = $request->user()->username;

        try {
            $ticket = $this->tickets->update(
                $ticket,
                $actor,
                $request->validated(),
                (int) $request->input('tktt_version')
            );
        } catch (TicketConflictException $e) {
            return $this->handleError($e->getMessage(), [
                'code' => $e->conflictCode,
                'ticket' => $this->tickets->payload($e->ticket, $actor, false),
            ], 409);
        }

        return $this->handleResponse($this->tickets->show($ticket, $actor), 'Ticket updated.');
    }

    public function destroy(DeleteTicketRequest $request, Ticket $ticket)
    {
        $actor = $request->user()->username;

        try {
            $this->tickets->delete(
                $ticket,
                $actor,
                (int) $request->input('tktt_version')
            );
        } catch (TicketConflictException $e) {
            return $this->handleError($e->getMessage(), [
                'code' => $e->conflictCode,
                'ticket' => $this->tickets->payload($e->ticket, $actor, false),
            ], 409);
        }

        return $this->handleResponse(null, 'Ticket deleted.');
    }

    public function options(Request $request)
    {
        return $this->handleResponse(
            $this->tickets->options($request->user()->username),
            'Data Found !'
        );
    }

    public function settingsOptions(Request $request)
    {
        $options = $this->tickets->options($request->user()->username);
        $options['ams_workflows'] = ApprovalMaster::where('ams_active', 1)
            ->orderBy('ams_title')
            ->get(['id', 'ams_idapv', 'ams_title'])
            ->map(fn (ApprovalMaster $approval) => [
                'id' => (int) $approval->id,
                'code' => $approval->ams_idapv,
                'title' => $approval->ams_title,
            ])->values();

        $options['projects'] = KbProject::with(['stages' => function ($query) {
            $query->where('kbs_is_active', true)
                ->orderBy('kbs_order')
                ->orderBy('id');
        }])
            ->where('kbp_is_active', true)
            ->orderBy('kbp_name')
            ->get()
            ->map(fn (KbProject $project) => [
                'id' => (int) $project->id,
                'code' => $project->kbp_code,
                'name' => $project->kbp_name,
                'stages' => $project->stages->map(fn ($stage) => [
                    'id' => (int) $stage->id,
                    'code' => $stage->kbs_code,
                    'name' => $stage->kbs_name,
                ])->values()->all(),
            ])->values();

        return $this->handleResponse($options, 'Data Found !');
    }

    public function cardOptions(Request $request)
    {
        return $this->handleResponse(
            $this->tickets->cardOptions($request->user()->username),
            'Data Found !'
        );
    }

    public function linkCard(LinkTicketCardRequest $request, Ticket $ticket)
    {
        $actor = $request->user()->username;
        $link = $this->tickets->linkCard(
            $ticket,
            $actor,
            (int) $request->input('project_id'),
            (int) $request->input('stage_id')
        );

        return $this->handleResponse([
            'ticket' => $this->tickets->show($ticket, $actor),
            'link_id' => (int) $link->id,
        ], 'Card linked.');
    }
}
