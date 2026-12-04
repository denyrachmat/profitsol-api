<?php

namespace App\Http\Controllers\API\TICKETING;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Http\Requests\TICKETING\StoreTicketPriorityRequest;
use App\Http\Requests\TICKETING\UpdateTicketPriorityRequest;
use App\Models\TICKETING\TicketPriority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TicketPriorityController extends BaseController
{
    public function index()
    {
        return $this->handleResponse(
            TicketPriority::orderBy('tktp_order')->orderBy('tktp_name')
                ->get()
                ->map(fn (TicketPriority $priority) => $this->payload($priority))
                ->values(),
            'Data Found !'
        );
    }

    public function store(StoreTicketPriorityRequest $request)
    {
        $data = $request->validated();
        $code = strtolower(trim($data['tktp_code']));

        if (TicketPriority::withTrashed()->where('tktp_code', $code)->exists()) {
            abort(422, 'Priority code already exists.');
        }

        $priority = DB::connection('sqlsrv_kanban')->transaction(function () use ($request, $data, $code) {
            $isDefault = (bool) ($data['tktp_is_default'] ?? false);

            if ($isDefault) {
                TicketPriority::query()->update(['tktp_is_default' => false]);
            }

            return TicketPriority::create([
                'tktp_code' => $code,
                'tktp_name' => trim($data['tktp_name']),
                'tktp_order' => $data['tktp_order'] ?? 0,
                'tktp_is_active' => $data['tktp_is_active'] ?? true,
                'tktp_is_default' => $isDefault,
                'tktp_response_hours' => $data['tktp_response_hours'] ?? null,
                'tktp_resolution_hours' => $data['tktp_resolution_hours'] ?? null,
                'tktp_color' => $data['tktp_color'] ?? null,
                'created_by' => $request->user()->username,
                'updated_by' => $request->user()->username,
            ]);
        });

        return $this->handleResponse($this->payload($priority), 'Priority created.');
    }

    public function update(UpdateTicketPriorityRequest $request, TicketPriority $priority)
    {
        $data = $request->validated();

        DB::connection('sqlsrv_kanban')->transaction(function () use ($request, $data, $priority) {
            if (array_key_exists('tktp_is_default', $data) && (bool) $data['tktp_is_default']) {
                TicketPriority::query()->update(['tktp_is_default' => false]);
            }

            $priority->update(array_merge($data, [
                'updated_by' => $request->user()->username,
            ]));
        });

        return $this->handleResponse($this->payload($priority->refresh()), 'Priority updated.');
    }

    public function destroy(Request $request, TicketPriority $priority)
    {
        $priority->update([
            'tktp_is_active' => false,
            'tktp_is_default' => false,
            'updated_by' => $request->user()->username,
        ]);

        return $this->handleResponse($this->payload($priority->refresh()), 'Priority deactivated.');
    }

    protected function payload(TicketPriority $priority): array
    {
        return [
            'id' => (int) $priority->id,
            'code' => $priority->tktp_code,
            'name' => $priority->tktp_name,
            'order' => (int) $priority->tktp_order,
            'is_active' => (bool) $priority->tktp_is_active,
            'is_default' => (bool) $priority->tktp_is_default,
            'response_hours' => $priority->tktp_response_hours,
            'resolution_hours' => $priority->tktp_resolution_hours,
            'color' => $priority->tktp_color,
            'updated_at' => $priority->updated_at,
        ];
    }
}
