<?php

namespace App\Http\Controllers\API\RPA;

use App\Http\Controllers\Controller;
use App\Models\PORTAL\PortalRPAMaster;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RPAMasterController extends Controller
{
    public function index()
    {
        $data = PortalRPAMaster::with(['prmParameter', 'prmCommand'])->get();

        return response()->json($data);
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->rules(false));

        $masterData = $this->masterPayload($validated);
        if (empty($masterData['prm_type'])) {
            $masterData['prm_type'] = 'api';
        }

        $data = DB::transaction(function () use ($validated, $masterData) {
            $master = PortalRPAMaster::create($masterData);

            if (!empty($validated['prm_parameter']) && is_array($validated['prm_parameter'])) {
                foreach ($validated['prm_parameter'] as $param) {
                    $master->prmParameter()->create($this->normalizeParameter($param));
                }
            }

            if (!empty($validated['prm_command']) && is_array($validated['prm_command'])) {
                $this->createCommands($master, $validated['prm_command']);
            }

            return $master;
        });

        return response()->json($data->load(['prmParameter', 'prmCommand']), 200);
    }

    public function show($id)
    {
        $data = PortalRPAMaster::with(['prmParameter', 'prmCommand'])->find($id);

        if (!$data) {
            return response()->json(['message' => 'RPA Master not found.'], 404);
        }

        return response()->json($data, 200);
    }

    public function update(Request $request, $id)
    {
        $data = PortalRPAMaster::findOrFail($id);
        $validated = $request->validate($this->rules(true));

        DB::transaction(function () use ($data, $request, $validated) {
            $data->update($this->masterPayload($validated));

            if ($request->has('prm_parameter') && is_array($request->input('prm_parameter'))) {
                $data->prmParameter()->delete();

                foreach ($validated['prm_parameter'] ?? [] as $param) {
                    $data->prmParameter()->create($this->normalizeParameter($param));
                }
            }

            if ($request->has('prm_command') && is_array($request->input('prm_command'))) {
                $data->prmCommand()->delete();
                $this->createCommands($data, $validated['prm_command'] ?? []);
            }
        });

        return response()->json($data->fresh()->load(['prmParameter', 'prmCommand']), 200);
    }

    public function destroy($id)
    {
        $data = PortalRPAMaster::findOrFail($id);
        DB::transaction(function () use ($data) {
            $data->prmCommand()->delete();
            $data->delete();
        });

        return response()->json(null, 204);
    }

    private function rules(bool $updating): array
    {
        return [
            'prm_name' => $updating
                ? ['sometimes', 'required', 'string', 'max:255']
                : ['required', 'string', 'max:255'],
            'prm_type' => ['sometimes', 'nullable', 'string', 'max:50'],
            'prm_host' => ['sometimes', 'nullable', 'string', 'max:255'],
            'prm_port' => ['sometimes', 'nullable', 'max:20'],
            'prm_isactive' => ['sometimes', 'boolean'],
            'prm_desc' => ['sometimes', 'nullable', 'string', 'max:255'],

            'prm_parameter' => ['sometimes', 'array'],
            'prm_parameter.*.prpd_param_name' => ['required', 'string', 'max:255'],
            'prm_parameter.*.prpd_param_required' => ['nullable', 'boolean'],
            'prm_parameter.*.prpd_param_type' => ['nullable', 'string', 'max:50'],
            'prm_parameter.*.prpd_param_desc' => ['nullable', 'string'],
            'prm_parameter.*.prpd_param_default' => ['nullable', 'string', 'max:255'],
            'prm_parameter.*.prpd_isactive' => ['nullable', 'boolean'],

            'prm_command' => ['sometimes', 'array'],
            'prm_command.*.prcd_name' => ['required', 'string', 'max:255'],
            'prm_command.*.prcd_params' => ['nullable'],
            'prm_command.*.prcd_isactive' => ['nullable', 'boolean'],
            'prm_command.*.prcd_order' => ['nullable', 'integer'],
            'prm_command.*.prcd_action' => ['nullable'],
            'prm_command.*.prcd_children' => ['nullable', 'array'],
        ];
    }

    private function masterPayload(array $validated): array
    {
        return array_intersect_key($validated, array_flip([
            'prm_name',
            'prm_type',
            'prm_host',
            'prm_port',
            'prm_isactive',
            'prm_desc',
        ]));
    }

    private function normalizeParameter(array $param): array
    {
        return [
            'prpd_param_name' => $param['prpd_param_name'],
            'prpd_param_required' => (bool) ($param['prpd_param_required'] ?? false),
            'prpd_param_type' => $param['prpd_param_type'] ?? 'string',
            'prpd_param_desc' => $param['prpd_param_desc'] ?? null,
            'prpd_param_default' => $param['prpd_param_default'] ?? null,
            'prpd_isactive' => array_key_exists('prpd_isactive', $param)
                ? (bool) $param['prpd_isactive']
                : true,
        ];
    }

    /**
     * Recursively insert command rows. Children are linked via prcd_parentsid.
     */
    private function createCommands(PortalRPAMaster $master, array $commands, ?int $parentId = null): void
    {
        foreach ($commands as $command) {
            if (!is_array($command) || !isset($command['prcd_name'])) {
                continue;
            }

            $params = $command['prcd_params'] ?? [];
            if (is_array($params)) {
                $params = json_encode($params);
            }

            $action = $command['prcd_action'] ?? null;
            if (is_array($action)) {
                $action = json_encode($action);
            }

            $created = $master->prmCommand()->create([
                'prcd_name' => $command['prcd_name'],
                'prcd_params' => $params ?? json_encode([]),
                'prcd_isactive' => array_key_exists('prcd_isactive', $command)
                    ? (bool) $command['prcd_isactive']
                    : true,
                'prcd_order' => (int) ($command['prcd_order'] ?? 1),
                'prcd_action' => $action,
                'prcd_parentsid' => $parentId,
            ]);

            $children = $command['prcd_children'] ?? null;
            if (is_array($children) && $children !== []) {
                $this->createCommands($master, $children, (int) $created->id);
            }
        }
    }
}
