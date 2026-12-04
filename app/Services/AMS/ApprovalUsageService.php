<?php

namespace App\Services\AMS;

use App\Models\AMS\ApprovalMaster;
use App\Models\CMS\FormMasterTitle;
use App\Models\PORTAL\PortalGencode;
use App\Models\TICKETING\TicketCategory;

/**
 * Discovers which integrations reference an approval workflow and computes the
 * effective integration source (used for the editor catalogs and strict checks).
 */
class ApprovalUsageService
{
    private const SPECIFIC_SOURCES = ['cms', 'ticketing', 'hs_upload', 'external'];

    public function discover(ApprovalMaster $master): array
    {
        $usage = [
            'declared_source' => $master->ams_source ?: 'auto',
            'cms' => [],
            'ticketing' => [],
            'hs_upload' => ((int) config('ams.hscode_amsm_id', 1) === (int) $master->id),
        ];

        // CMS forms reference the approval by its ams_idapv code (default or conditional).
        try {
            $rows = PortalGencode::where('pgm_code', 'FORMS_SETUP')
                ->whereIn('pgm_desc', ['approvalCode', 'approvalConditions'])
                ->get(['pgm_value', 'pgm_desc', 'pgm_value2']);

            $forms = [];

            foreach ($rows as $row) {
                $value = (string) $row->pgm_value2;

                if ($row->pgm_desc === 'approvalCode') {
                    if (trim($value) === (string) $master->ams_idapv) {
                        $forms[(int) $row->pgm_value] = 'default';
                    }
                    continue;
                }

                if ($master->ams_idapv !== '' && str_contains($value, (string) $master->ams_idapv)) {
                    $decoded = json_decode($value, true);
                    $matched = !is_array($decoded);

                    if (is_array($decoded)) {
                        foreach ($decoded as $cond) {
                            if (isset($cond['approvalCode']) && (string) $cond['approvalCode'] === (string) $master->ams_idapv) {
                                $matched = true;
                                break;
                            }
                        }
                    }

                    if ($matched) {
                        $forms[(int) $row->pgm_value] = 'conditional';
                    }
                }
            }

            if ($forms !== []) {
                $titles = FormMasterTitle::whereIn('id', array_keys($forms))
                    ->get(['id', 'cfmt_title'])
                    ->keyBy('id');

                foreach ($forms as $formId => $via) {
                    $usage['cms'][] = [
                        'form_id' => (int) $formId,
                        'title' => $titles[$formId]->cfmt_title ?? ('Form ' . $formId),
                        'via' => $via,
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Non-fatal.
        }

        // Ticketing categories reference the approval by amsm_id (web / phone).
        try {
            $categories = TicketCategory::query()
                ->where(function ($q) use ($master) {
                    $q->where('tktc_web_amsm_id', (int) $master->id)
                        ->orWhere('tktc_phone_amsm_id', (int) $master->id);
                })
                ->get(['tktc_code', 'tktc_name', 'tktc_web_amsm_id', 'tktc_phone_amsm_id']);

            foreach ($categories as $category) {
                $channels = [];

                if ((int) $category->tktc_web_amsm_id === (int) $master->id) {
                    $channels[] = 'web';
                }
                if ((int) $category->tktc_phone_amsm_id === (int) $master->id) {
                    $channels[] = 'phone';
                }

                $usage['ticketing'][] = [
                    'code' => $category->tktc_code,
                    'name' => $category->tktc_name,
                    'channels' => $channels,
                ];
            }
        } catch (\Throwable $e) {
            // Non-fatal.
        }

        $usage['effective_source'] = $this->computeEffectiveSource($master->ams_source ?? null, $usage);

        return $usage;
    }

    /**
     * Effective source used for catalogs and strict enforcement.
     * Explicit specific source wins; explicit generic stays permissive;
     * auto/null is derived from discovered consumers (single type only).
     */
    public function effectiveSource(ApprovalMaster $master): string
    {
        $usage = $this->discover($master);

        return $usage['effective_source'];
    }

    protected function computeEffectiveSource(?string $declared, array $usage): string
    {
        $declared = strtolower(trim((string) $declared));

        if (in_array($declared, self::SPECIFIC_SOURCES, true)) {
            return $declared;
        }

        if ($declared === 'generic') {
            return 'generic';
        }

        // auto / null: derive from discovered consumers.
        $types = [];

        if (!empty($usage['cms'])) {
            $types[] = 'cms';
        }
        if (!empty($usage['ticketing'])) {
            $types[] = 'ticketing';
        }
        if (!empty($usage['hs_upload'])) {
            $types[] = 'hs_upload';
        }

        return count($types) === 1 ? $types[0] : 'generic';
    }
}
