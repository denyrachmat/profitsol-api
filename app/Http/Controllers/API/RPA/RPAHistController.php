<?php

namespace App\Http\Controllers\API\RPA;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Jobs\RPA\SendRPAJobsQueue;
use App\Models\PORTAL\PortalRPAHist;
use App\Models\PORTAL\PortalRPAMaster;
use App\Services\RPA\RpaHistoryService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use InvalidArgumentException;

class RPAHistController extends BaseController
{
    private RpaHistoryService $historyService;

    public function __construct(?RpaHistoryService $historyService = null)
    {
        $this->historyService = $historyService ?? app(RpaHistoryService::class);
    }

    /**
     * Paginated RPA history list with optional filters.
     */
    public function index(Request $request)
    {
        $query = PortalRPAHist::with('master')->orderByDesc('id');

        if ($request->filled('prh_flag')) {
            $query->where('prh_flag', (int) $request->prh_flag);
        }
        if ($request->filled('prh_prmid')) {
            $query->where('prh_prmid', (int) $request->prh_prmid);
        }
        if ($request->filled('prh_cfaud_id')) {
            $query->where('prh_cfaud_id', (int) $request->prh_cfaud_id);
        }
        if ($request->filled('prh_cfaud_batch_id')) {
            $query->where('prh_cfaud_batch_id', (int) $request->prh_cfaud_batch_id);
        }
        if ($request->filled('search')) {
            $term = '%' . $request->search . '%';
            $query->where(function ($q) use ($term, $request) {
                $q->where('prh_robotnm', 'like', $term)
                    ->orWhere('prh_result', 'like', $term)
                    ->orWhere('prh_run_id', 'like', $term);
                if (ctype_digit((string) $request->search)) {
                    $q->orWhere('id', (int) $request->search);
                }
            });
        }

        $perPage = min(max((int) $request->input('per_page', 25), 1), 200);
        $paginator = $query->paginate($perPage);

        return response()->json([
            'status' => true,
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'message' => 'RPA Histories retrieved successfully.',
        ]);
    }

    /**
     * Store a newly created RPA job history row and queue it.
     */
    public function store(Request $request)
    {
        if ($request->filled('prh_id')) {
            return $this->update($request, $request->prh_id);
        }

        $data = $request->validate([
            'prh_prmid' => ['required', 'integer'],
            'prh_robotnm' => ['nullable', 'string', 'max:255'],
            'prh_command' => ['nullable'],
            'prh_flag' => ['nullable', 'integer'],
            'prh_result' => ['nullable'],
            'prh_cfaud_id' => ['nullable', 'integer'],
            'prh_cfaud_batch_id' => ['nullable', 'integer'],
        ]);

        if (is_array($data['prh_command'] ?? null)) {
            $data['prh_command'] = json_encode($data['prh_command']);
        }

        if (empty($data['prh_robotnm'])) {
            $master = PortalRPAMaster::find($data['prh_prmid']);
            $data['prh_robotnm'] = $master->prm_name ?? ('RPA-' . $data['prh_prmid']);
        }

        $requestedFlag = (int) ($data['prh_flag'] ?? PortalRPAHist::FLAG_PENDING);
        if (!in_array($requestedFlag, [
            PortalRPAHist::FLAG_PENDING,
            PortalRPAHist::FLAG_FAILED,
        ], true)) {
            $requestedFlag = PortalRPAHist::FLAG_PENDING;
        }
        $data['prh_flag'] = $requestedFlag;

        $hist = PortalRPAHist::create($data);

        SendRPAJobsQueue::dispatch($hist->id)
            ->onQueue((string) config('rpa.queue', 'rpa_jobs'))
            ->afterCommit();

        return $this->handleResponse($hist, 'RPA History created successfully.');
    }

    /**
     * Show a single history row with its master.
     */
    public function show($id)
    {
        $data = PortalRPAHist::with('master')->find($id);

        if (!$data) {
            return $this->handleError('RPA History not found.', [], 404);
        }

        return $this->handleResponse($data, 'RPA History retrieved successfully.');
    }

    /**
     * Legacy update endpoint.
     * - prh_flag = 0 (or no flag/result fields) triggers a retry/requeue.
     * - prh_flag (1..4) or status/result fields update the job state (callback path).
     */
    public function update(Request $request, $id)
    {
        try {
            $data = PortalRPAHist::findOrFail($id);
        } catch (ModelNotFoundException $e) {
            return $this->handleError('RPA History not found.', [], 404);
        }

        $hasResultFields = $request->hasAny([
            'status', 'result', 'response', 'error', 'run_id', 'attempt',
            'prh_result', 'prh_response', 'prh_error', 'prh_run_id', 'prh_attempts',
        ]);

        $wantsDispatch = ($request->has('prh_flag') && (int) $request->prh_flag === PortalRPAHist::FLAG_PENDING)
            || (!$request->has('prh_flag') && !$hasResultFields);

        if ($wantsDispatch) {
            if (in_array((int) $data->prh_flag, [
                PortalRPAHist::FLAG_PENDING,
                PortalRPAHist::FLAG_FAILED,
            ], true)) {
                if ($request->filled('prh_cfaud_id')) {
                    $data->prh_cfaud_id = (int) $request->prh_cfaud_id;
                }

                $data->fill([
                    'prh_flag' => PortalRPAHist::FLAG_PENDING,
                    'prh_error' => null,
                ])->save();

                SendRPAJobsQueue::dispatch($data->id)
                    ->onQueue((string) config('rpa.queue', 'rpa_jobs'))
                    ->afterCommit();

                $fresh = $data->fresh();
                $this->historyService->publish(
                    $fresh,
                    'RPA Job ID ' . $data->id . ' : Queued for processing.',
                    'yellow',
                    'warning'
                );
            } else {
                $this->historyService->publish(
                    $data,
                    'RPA Job ID ' . $data->id . ' : Already processed.',
                    'yellow',
                    'warning'
                );
            }

            return $this->handleResponse($data->fresh(), 'RPA History updated successfully.');
        }

        try {
            $updated = $this->historyService->applyResult($data, $this->callbackPayload($request));
        } catch (InvalidArgumentException $e) {
            return $this->handleError($e->getMessage(), [], 422);
        }

        return $this->handleResponse($updated, 'RPA History updated successfully.');
    }

    /**
     * Robot callback endpoint: POST /api/rpa/rpaHist/{id}/callback
     */
    public function callback(Request $request, $id = null)
    {
        $id = $id ?? $request->input('job_id', $request->input('prh_id', $request->input('id')));

        if (!$id) {
            return $this->handleError('job_id is required.', [], 422);
        }

        $data = PortalRPAHist::find($id);

        if (!$data) {
            return $this->handleError('RPA History not found.', [], 404);
        }

        if (!$request->has('status') && !$request->has('prh_flag')) {
            return $this->handleError('status or prh_flag is required.', [], 422);
        }

        try {
            $updated = $this->historyService->applyResult($data, $this->callbackPayload($request));
        } catch (InvalidArgumentException $e) {
            return $this->handleError($e->getMessage(), [], 422);
        }

        return $this->handleResponse($updated, 'RPA callback processed.');
    }

    /**
     * Remove a non-running history row.
     */
    public function destroy($id)
    {
        $data = PortalRPAHist::find($id);

        if (!$data) {
            return $this->handleError('RPA History not found.', [], 404);
        }

        if ((int) $data->prh_flag === PortalRPAHist::FLAG_RUNNING) {
            return $this->handleError('RPA History is currently running and cannot be deleted.', [], 409);
        }

        $data->delete();

        return response()->json(null, 204);
    }

    private function callbackPayload(Request $request): array
    {
        return $request->only([
            'prh_flag',
            'prh_result',
            'prh_response',
            'prh_error',
            'prh_run_id',
            'prh_attempts',
            'status',
            'result',
            'response',
            'error',
            'run_id',
            'attempt',
        ]);
    }
}
