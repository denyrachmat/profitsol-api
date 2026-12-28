<?php

namespace App\Http\Controllers\API\PORTAL;

use App\Models\PORTAL\PortalDomain;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class FrontendConfigController extends BaseController
{
    protected function allowedKeys(): array
    {
        return (array) config('portal_fe.keys', []);
    }

    protected function urlKeys(): array
    {
        return ['APP_LOGO', 'MS_AUTHORITY', 'GRAPH_API', 'SHAREPOINT_URL', 'SOCKET_URL', 'INTRANET_URL'];
    }

    protected function switchKeys(): array
    {
        return ['MS_LOGIN_ENABLED', 'GOOGLE_LOGIN_ENABLED', 'FP_ENABLED'];
    }

    /**
     * Frontpage status for a domain. The flag lives in portal_domain.pd_fp_enabled,
     * not in the pd_fe_config blob: unknown domain = OFF, missing column (legacy) = ON.
     */
    protected function fpEnabled(?PortalDomain $domain): string
    {
        if ($domain === null) {
            return '0';
        }
        if (!Schema::hasColumn('portal_domain', 'pd_fp_enabled')) {
            return '1';
        }

        return (int) $domain->pd_fp_enabled === 1 ? '1' : '0';
    }

    protected function defaults(): array
    {
        return (array) config('portal_fe.defaults', []);
    }

    protected function filterConfig(array $input): array
    {
        $allowed = $this->allowedKeys();
        $clean = [];
        foreach ($input as $key => $value) {
            if (in_array($key, $allowed, true)) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    protected function rules(): array
    {
        $rules = [];
        foreach ($this->allowedKeys() as $key) {
            if (in_array($key, $this->switchKeys(), true)) {
                $rules[$key] = 'nullable|in:0,1';
                continue;
            }
            $rule = 'nullable|string|max:2048';
            if (in_array($key, $this->urlKeys(), true)) {
                $rule .= '|url:http,https';
            }
            $rules[$key] = $rule;
        }

        return $rules;
    }

    public function globalConfig(Request $request)
    {
        $effective = $this->defaults();
        $domain = null;

        $domainId = $request->query('domain_id');
        if (is_numeric($domainId)) {
            $domain = PortalDomain::find((int) $domainId);
            if ($domain) {
                $effective = array_merge($effective, $this->filterConfig((array) ($domain->pd_fe_config ?? [])));
            }
        }

        $effective['FP_ENABLED'] = $this->fpEnabled($domain);

        return $this->handleResponse($this->filterConfig($effective), 'Data Found');
    }

    public function show(string $id)
    {
        $domain = PortalDomain::find($id);
        if (!$domain) {
            return $this->handleError('Domain not found', [], 404);
        }

        $effective = array_merge($this->defaults(), $this->filterConfig((array) ($domain->pd_fe_config ?? [])));
        $effective['FP_ENABLED'] = $this->fpEnabled($domain);

        return $this->handleResponse($effective, 'Data Found');
    }

    public function update(Request $request, string $id)
    {
        $domain = PortalDomain::find($id);
        if (!$domain) {
            return $this->handleError('Domain not found', [], 404);
        }

        $payload = $request->input('config', $request->all());
        if (!is_array($payload)) {
            return $this->handleError('Invalid config payload', [], 422);
        }
        $payload = $this->filterConfig($payload);

        $validator = Validator::make($payload, $this->rules());
        if ($validator->fails()) {
            return $this->handleError('Validation failed', $validator->errors()->toArray(), 422);
        }

        $validated = $validator->validated();

        // FP_ENABLED is persisted to its own column, never into the pd_fe_config blob.
        $fp = $validated['FP_ENABLED'] ?? null;
        unset($validated['FP_ENABLED']);

        $config = array_merge((array) ($domain->pd_fe_config ?? []), $validated);
        $domain->pd_fe_config = $config;
        if ($fp !== null && $fp !== '' && Schema::hasColumn('portal_domain', 'pd_fp_enabled')) {
            $domain->pd_fp_enabled = (int) $fp === 1 ? 1 : 0;
        }
        $domain->save();

        $effective = array_merge($this->defaults(), $this->filterConfig($config));
        $effective['FP_ENABLED'] = $this->fpEnabled($domain);

        return $this->handleResponse($effective, 'Data Stored');
    }
}
