<?php

namespace App\Http\Controllers\API\PROMASYS;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Services\PROMASYS\KbActorResolver;
use App\Services\PROMASYS\KbTimelineService;
use Illuminate\Http\Request;

class TimelineController extends BaseController
{
    public function __construct(
        protected KbTimelineService $timeline,
        protected KbActorResolver $actors
    ) {
    }

    public function index(Request $request)
    {
        $actor = $this->actors->fromRequest($request)['username'];
        $data = $this->timeline->build($actor);

        return $this->handleResponse($data, 'Data Found !');
    }
}
