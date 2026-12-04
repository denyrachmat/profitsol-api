<?php

namespace App\Http\Controllers\API\AMS;

// use App\Http\Controllers\Controller;
use App\Http\Controllers\API\PORTAL\BaseController;
use DB;
use Illuminate\Http\Request;

use App\Http\Requests\AMS\ApprovalCreateRequest;

use App\Models\AMS\ApprovalMaster;
use App\Models\AMS\ApprovalHistDetail;
use App\Models\AMS\ApprovalMapDetail;
use App\Services\AMS\ApprovalUsageService;

class ApprovalController extends BaseController
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return ApprovalMaster::with([
            'det.userDet' => function ($f) {
                $f->select('portal_users_det.*', DB::raw("CONCAT(pud_first_name, ' ', pud_last_name) AS fullname"));
            }
        ])->with('apprvSet.attch')->get();
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(ApprovalCreateRequest $request)
    {
        $cekLastApprv = ApprovalMaster::where('created_at', date('Y-m-d'))->orderBy('created_at', 'desc')->first();

        $id = '';
        if (empty($cekLastApprv)) {
            $id = "APV" . date('ymd') . "0001";
        } else {
            $getLastNumAdd = substr($cekLastApprv->ams_idapv, -4);
            $id = "APV" . date('ymd') . sprintf('%04d', (int)$getLastNumAdd + 1);
        }

        $createMaster = ApprovalMaster::create([
            'p_u_username' => $request->header('username'),
            'ams_idapv' => $id,
            'ams_title' => $request->title,
            'ams_source' => $this->normalizeSource($request->input('ams_source')),
            'ams_source_config' => $request->input('ams_source_config'),
        ]);

        foreach ($request->det as $key => $value) {
            ApprovalMapDetail::create([
                'p_u_username' => $request->header('username'),
                'amsm_id' => $createMaster->id,
                'amsmd_username' => $value['amsmd_username'],
                'amsmd_order' => $value['amsmd_order'],
                'amsmd_reqaprv' => $value['amsmd_reqaprv'],
            ]);
        }

        return $this->handleResponse($createMaster, 'Approval submited !');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $master = ApprovalMaster::find($id);

        if (!$master) {
            return $this->handleError('Approval workflow not found.', [], 404);
        }

        $updateHead = is_array($request->updateHead) ? $request->updateHead : [];

        if (array_key_exists('ams_source', $updateHead)) {
            $updateHead['ams_source'] = $this->normalizeSource($updateHead['ams_source']);
        }

        // Use the model so array casts (ams_source_config,
        // ams_content_variables) are JSON-encoded instead of being passed raw
        // to the query builder ("Array to string conversion").
        $master->fill(array_merge([
            'p_u_username' => $request->header('username'),
        ], $updateHead));
        $master->save();

        if ($request->has('det') && count($request->det) > 0) {
            ApprovalMapDetail::where('amsm_id', $id)->delete();
            foreach ($request->det as $key => $value) {
                ApprovalMapDetail::create([
                    'p_u_username' => $request->header('username'),
                    'amsm_id' => $id,
                    'amsmd_username' => $value['amsmd_username'],
                    'amsmd_order' => $value['amsmd_order'],
                    'amsmd_reqaprv' => $value['amsmd_reqaprv'],
                ]);
            }
        }

        return $this->handleResponse($master->refresh(), 'Approval has been updated');
    }

    /**
     * Discover which consumers reference this approval and compute the
     * effective integration source (auto-detected from usage when not overridden).
     */
    public function usage(string $id)
    {
        $master = ApprovalMaster::find($id);

        if (!$master) {
            return $this->handleError('Approval workflow not found.', [], 404);
        }

        $usage = app(ApprovalUsageService::class)->discover($master);

        return $this->handleResponse($usage, 'Approval usage found.');
    }

    /**
     * Return the most recent approval snapshot data (for editor sample/preview).
     */
    public function lastData(string $id)
    {
        $hist = ApprovalHistDetail::query()
            ->where('amsm_id', (int) $id)
            ->orderByDesc('id')
            ->first();

        if (!$hist) {
            return $this->handleResponse(['data' => []], 'No approval data yet.');
        }

        $store = is_string($hist->amshd_paramstore)
            ? json_decode($hist->amshd_paramstore, true)
            : $hist->amshd_paramstore;

        $data = is_array($store) && isset($store['data']) && is_array($store['data'])
            ? $store['data']
            : [];

        return $this->handleResponse([
            'data' => $data,
            'status' => $hist->amshd_stat,
            'at' => $hist->created_at,
        ], 'Last approval data.');
    }

    private function normalizeSource($source): string
    {
        $source = strtolower(trim((string) $source));
        $allowed = (array) config('ams.sources', ['generic', 'auto']);

        if ($source === '') {
            return 'auto';
        }

        return in_array($source, $allowed, true) ? $source : 'auto';
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $delete = ApprovalMaster::where('id', $id)->delete();
        return $this->handleResponse($delete, 'Approval deleted !');
    }
}
