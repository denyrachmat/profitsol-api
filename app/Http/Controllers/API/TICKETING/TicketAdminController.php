<?php

namespace App\Http\Controllers\API\TICKETING;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Services\TICKETING\TicketAdminService;
use Illuminate\Http\Request;

class TicketAdminController extends BaseController
{
    public function __construct(protected TicketAdminService $admins)
    {
    }

    public function index()
    {
        return $this->handleResponse($this->admins->list(), 'Data Found !');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:100'],
        ]);

        $admin = $this->admins->add($data['username'], $request->user()->username);

        return $this->handleResponse([
            'id' => (int) $admin->id,
            'username' => $admin->username,
        ], 'Ticketing admin added.');
    }

    public function destroy(Request $request, string $username)
    {
        $this->admins->remove($username);

        return $this->handleResponse(null, 'Ticketing admin removed.');
    }
}
