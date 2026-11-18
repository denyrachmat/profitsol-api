<?php

namespace App\Http\Controllers\API\PROMASYS;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Http\Requests\PROMASYS\BoardRequest;
use App\Models\PROMASYS\KbProject;
use App\Services\PROMASYS\KbActorResolver;
use App\Services\PROMASYS\KbBoardService;

class BoardController extends BaseController
{
    public function __construct(
        protected KbBoardService $board,
        protected KbActorResolver $actors
    ) {
    }

    public function index(BoardRequest $request, KbProject $project)
    {
        $actor = $this->actors->fromRequest($request)['username'];
        $data = $this->board->build($project, $actor, $request->validated());

        return $this->handleResponse($data, 'Data Found !');
    }
}
