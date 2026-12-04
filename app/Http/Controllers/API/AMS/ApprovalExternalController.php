<?php

namespace App\Http\Controllers\API\AMS;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Traits\AMS\ApprovalActionTraits;
use App\Models\AMS\ApprovalApiKey;
use App\Models\AMS\ApprovalMaster;
use App\Models\AMS\ApprovalDocSignBox;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class ApprovalExternalController extends BaseController
{
    use ApprovalActionTraits;

    public function initialize(Request $request)
    {
        $key = ApprovalApiKey::active()
            ->where('ak_key_hash', hash('sha256', $this->extractApiKey($request)))
            ->first();

        if (!$key) {
            return $this->handleError('Invalid or inactive API key', [], 401);
        }

        $request->validate([
            'amsm_id' => 'required|integer',
            'username' => 'required|string',
            'data' => 'required',
            'remarks' => 'nullable|string',
            'file' => 'nullable|file',
            'onApproval' => 'nullable|array',
            'onDone' => 'nullable|array',
        ]);

        $approval = ApprovalMaster::with('apprvSet')->find($request->amsm_id);

        if (!$approval) {
            return $this->handleError('Approval workflow not found');
        }

        if (!$this->keyCanUseApproval($key, $request->amsm_id)) {
            return $this->handleError('This API key is not allowed to use this approval workflow', [], 403);
        }

        // Enforce document upload when "Sign uploaded doc ?" is on
        if (
            $approval->apprvSet &&
            $approval->apprvSet->amssd_is_docsign &&
            $approval->apprvSet->amssd_sign_uploaded_doc
        ) {
            if (!$request->hasFile('file')) {
                return $this->handleError('This approval requires an uploaded document. Please attach the "file" to submit.');
            }
        }

        // Resolve the integration source. A specific declared source wins
        // (external is a trusted path after API-key validation); otherwise use
        // the caller-provided source or default to external.
        $declared = strtolower(trim((string) ($approval->ams_source ?? '')));
        $source = strtolower(trim((string) $request->input('source', '')));

        if ($declared !== '' && $declared !== 'generic') {
            $source = $declared;
        }

        if ($source === '') {
            $source = 'external';
        }

        $getApproval = $this->approveAction(new \App\Http\Requests\AMS\ApprovalRunningApproveActionRequest([
            'username' => $request->username,
            'amsm_id' => $request->amsm_id,
            'stat' => 1,
            'remarks' => $request->remarks ?? 'Approval sent from external app',
            'data' => $request->data,
            'source' => $source,
            'source_ref' => $request->input('source_ref'),
            'onApproval' => $request->onApproval ?? [],
            'onDone' => $request->onDone ?? [],
        ]));

        $response = json_decode($getApproval->getContent(), true);

        if (($response['status'] ?? false) === true) {
            $signBoxes = ApprovalDocSignBox::where('amsm_id', $request->amsm_id)->get();
            if ($signBoxes->isNotEmpty()) {
                $response['sign_boxes'] = $signBoxes;
            }
        }

        return $response;
    }

    public function listApprovals(Request $request)
    {
        $key = ApprovalApiKey::active()
            ->where('ak_key_hash', hash('sha256', $this->extractApiKey($request)))
            ->first();

        if (!$key) {
            return $this->handleError('Invalid or inactive API key', [], 401);
        }

        $approvals = ApprovalMaster::with('det')
            ->where('ams_active', 1)
            ->get();

        if (!empty($key->ak_allowed_amsm_ids)) {
            $approvals = $approvals->whereIn('id', $key->ak_allowed_amsm_ids);
        }

        return $this->handleResponse(
            $approvals->map(function ($a) {
                return [
                    'id' => $a->id,
                    'ams_idapv' => $a->ams_idapv,
                    'ams_title' => $a->ams_title,
                    'steps' => $a->det->pluck('amsmd_order')->unique()->values(),
                ];
            }),
            'Available approvals'
        );
    }

    public function registerKey(Request $request)
    {
        $request->validate([
            'username' => 'nullable|string|max:100',
            'name' => 'required|string|max:255',
            'amsm_id' => 'nullable|integer',
            'allowed_amsm_ids' => 'nullable|array',
            'allowed_amsm_ids.*' => 'integer',
        ]);

        $username = trim((string) ($request->input('username') ?: $request->header('username')));

        if ($username === '') {
            return $this->handleError('Username is required.');
        }

        $amsmId = $request->filled('amsm_id') ? (int) $request->input('amsm_id') : null;

        if ($amsmId !== null) {
            if (!ApprovalMaster::where('id', $amsmId)->exists()) {
                return $this->handleError('Approval workflow not found.');
            }

            // A key generated from an approval's row is scoped to that workflow.
            $allowed = [$amsmId];
        } else {
            $allowed = $request->allowed_amsm_ids ?: null;
        }

        $rawKey = Str::random(48);
        $hash = hash('sha256', $rawKey);

        ApprovalApiKey::create([
            'p_u_username' => $username,
            'ak_name' => $request->name,
            'ak_key_hash' => $hash,
            'ak_key_encrypted' => Crypt::encryptString($rawKey),
            'ak_allowed_amsm_ids' => $allowed,
            'ak_active' => true,
        ]);

        return $this->handleResponse([
            'api_key' => 'ams_' . $rawKey,
            'warning' => 'Save this key now. It will only be shown once.',
        ], 'API key created successfully');
    }

    /**
     * List registered API keys (metadata only — the raw key is never stored).
     * Pass ?amsm_id= to only list keys scoped to that approval workflow.
     */
    public function listKeys(Request $request)
    {
        $amsmId = $request->filled('amsm_id') ? (int) $request->input('amsm_id') : null;

        $keys = ApprovalApiKey::query()
            ->orderByDesc('id')
            ->get();

        if ($amsmId !== null) {
            $keys = $keys->filter(fn (ApprovalApiKey $key) => in_array(
                $amsmId,
                array_map('intval', (array) ($key->ak_allowed_amsm_ids ?? [])),
                true
            ));
        }

        return $this->handleResponse(
            $keys->map(fn (ApprovalApiKey $key) => [
                'id' => (int) $key->id,
                'username' => $key->p_u_username,
                'name' => $key->ak_name,
                'allowed_amsm_ids' => array_map('intval', (array) ($key->ak_allowed_amsm_ids ?? [])),
                'is_active' => (bool) $key->ak_active,
                'created_at' => $key->created_at,
            ])->values(),
            'Data Found !'
        );
    }

    /**
     * Revoke (deactivate) an API key. The raw key cannot be recovered.
     */
    public function revokeKey(Request $request, $id)
    {
        $key = ApprovalApiKey::find((int) $id);

        if (!$key) {
            return $this->handleError('API key not found.');
        }

        $key->update(['ak_active' => false]);

        return $this->handleResponse(['id' => (int) $key->id], 'API key revoked.');
    }

    private function extractApiKey(Request $request)
    {
        $key = (string) ($request->header('X-Api-Key') ?: $request->input('api_key'));

        // Accept both the displayed "ams_..." form and the bare secret.
        return str_starts_with($key, 'ams_') ? substr($key, 4) : $key;
    }

    private function keyCanUseApproval(ApprovalApiKey $key, $amsm_id)
    {
        if (empty($key->ak_allowed_amsm_ids)) {
            return true;
        }
        return in_array((int) $amsm_id, $key->ak_allowed_amsm_ids);
    }
}
