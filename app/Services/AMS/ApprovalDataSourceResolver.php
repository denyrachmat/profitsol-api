<?php

namespace App\Services\AMS;

use App\Models\AMS\ApprovalMaster;
use App\Models\CMS\FormAnswerUserDet;
use App\Models\CMS\FormMaster;
use App\Models\TICKETING\Ticket;
use Illuminate\Support\Arr;

/**
 * Resolves source-tagged approval variables (Ticketing / CMS) into the approval
 * data at the initial send. The resolved values are snapshotted into the
 * approval history paramstore and rendered into the approval page / email.
 */
class ApprovalDataSourceResolver
{
    public function resolve(ApprovalMaster $master, array $data, array $variables, $request): array
    {
        $sourceVars = array_values(array_filter($variables, function ($v) {
            return is_array($v) && !empty($v['source']) && !empty($v['name']);
        }));

        if ($sourceVars === []) {
            return $data;
        }

        $sourceRef = $request->input('source_ref');

        if (is_string($sourceRef)) {
            $sourceRef = json_decode($sourceRef, true) ?: [];
        }

        if (!is_array($sourceRef)) {
            $sourceRef = [];
        }

        $bySource = [];

        foreach ($sourceVars as $variable) {
            $bySource[$variable['source']][] = $variable;
        }

        if (!empty($bySource['ticketing'])) {
            $data = $this->resolveTicketing($bySource['ticketing'], $data, $sourceRef);
        }

        if (!empty($bySource['cms'])) {
            $data = $this->resolveCms($bySource['cms'], $data, $sourceRef, $request);
        }

        return $data;
    }

    protected function resolveTicketing(array $variables, array $data, array $sourceRef): array
    {
        $ticketId = (int) (Arr::get($sourceRef, 'ticket_id') ?? ($data['ticket_id'] ?? 0));

        if ($ticketId <= 0) {
            return $data;
        }

        $ticket = Ticket::with('queue')->find($ticketId);

        if (!$ticket) {
            return $data;
        }

        foreach ($variables as $variable) {
            $key = (string) ($variable['source_key'] ?? '');

            if ($key === '') {
                continue;
            }

            $value = match ($key) {
                'ticket_number' => $ticket->tktt_number,
                'subject' => $ticket->tktt_subject,
                'description' => $ticket->tktt_description,
                'status' => $ticket->tktt_status,
                'priority' => $ticket->tktt_priority,
                'category' => $ticket->tktt_category,
                'queue' => $ticket->queue?->tktq_name,
                'assignee' => $ticket->tktt_assignee,
                'requester' => $ticket->tktt_requester,
                'requester_email' => $ticket->tktt_requester_email,
                'channel' => $ticket->tktt_channel,
                'approval_status' => $ticket->tktt_approval_status,
                'resolution_due_at' => optional($ticket->tktt_resolution_due_at)->toDateTimeString(),
                'created_at' => optional($ticket->created_at)->toDateTimeString(),
                default => null,
            };

            $data[$variable['name']] = $this->stringify($value, $variable);
        }

        return $data;
    }

    protected function resolveCms(array $variables, array $data, array $sourceRef, $request): array
    {
        $defaultFormId = (int) (Arr::get($sourceRef, 'form_id') ?? ($data['form_id'] ?? 0));
        $batchId = (int) (Arr::get($sourceRef, 'batch_id') ?? ($data['batch_id'] ?? 0));
        $username = (string) ($request->input('username') ?? ($data['created_by'] ?? ''));

        $groups = [];

        foreach ($variables as $variable) {
            $formId = (int) ($variable['source_form_id'] ?? $defaultFormId);

            if ($formId <= 0) {
                continue;
            }

            $groups[$formId][] = $variable;
        }

        foreach ($groups as $formId => $groupVariables) {
            $batch = $batchId;

            if ($batch <= 0) {
                $batch = (int) FormAnswerUserDet::where('cfm_id', $formId)
                    ->when($username !== '', fn ($q) => $q->where('p_u_username', $username))
                    ->max('cfaud_batch');
            }

            if ($batch <= 0) {
                continue;
            }

            $rows = FormAnswerUserDet::where('cfm_id', $formId)
                ->where('cfaud_batch', $batch)
                ->get(['cfmd_id', 'cfm_val']);

            $answers = [];

            foreach ($rows as $row) {
                $value = $row->cfm_val;
                $decoded = json_decode((string) $value, true);
                $answers[(string) $row->cfmd_id] = (
                    json_last_error() === JSON_ERROR_NONE && (is_array($decoded) || is_object($decoded))
                ) ? $decoded : $value;
            }

            // Load the field definitions once so raw option values can be
            // mapped to their labels (e.g. "2" → "High").
            $fieldIds = collect($groupVariables)
                ->pluck('source_key')
                ->filter()
                ->unique()
                ->values()
                ->all();

            $fieldModels = FormMaster::whereIn('id', $fieldIds)
                ->get(['id', 'cfm_content'])
                ->keyBy('id');

            foreach ($groupVariables as $variable) {
                $key = (string) ($variable['source_key'] ?? '');

                if ($key === '') {
                    continue;
                }

                $raw = $answers[$key] ?? null;
                $content = json_decode((string) ($fieldModels[$key]->cfm_content ?? ''), true);
                $labelMap = $this->cmsDetailLabels(is_array($content) ? $content : []);

                $data[$variable['name']] = $this->stringify(
                    $this->mapCmsValue($raw, $labelMap),
                    $variable
                );
            }
        }

        return $data;
    }

    protected function cmsDetailLabels(array $content): array
    {
        $detail = $content['detail_data'] ?? [];

        if (is_string($detail)) {
            $decoded = json_decode($detail, true);
            $detail = is_array($decoded) ? $decoded : [];
        }

        if (!is_array($detail)) {
            return [];
        }

        $map = [];

        foreach ($detail as $option) {
            if (!is_array($option) || !array_key_exists('value', $option)) {
                continue;
            }

            $map[(string) $option['value']] = (string) ($option['label'] ?? $option['value']);
        }

        return $map;
    }

    protected function mapCmsValue($value, array $labelMap)
    {
        if ($labelMap === []) {
            return $value;
        }

        if (is_array($value)) {
            return array_map(
                fn ($item) => is_scalar($item) && isset($labelMap[(string) $item])
                    ? $labelMap[(string) $item]
                    : $item,
                $value
            );
        }

        if (is_scalar($value) && isset($labelMap[(string) $value])) {
            return $labelMap[(string) $value];
        }

        return $value;
    }

    protected function stringify($value, array $variable)
    {
        if (is_array($value)) {
            // Loop variables keep their array so Blade @foreach can iterate.
            if (!empty($variable['fields'])) {
                return $value;
            }

            return implode(', ', array_map(
                fn ($item) => is_scalar($item) ? (string) $item : json_encode($item),
                $value
            ));
        }

        if ($value === null) {
            return '';
        }

        return is_scalar($value) ? (string) $value : json_encode($value);
    }
}
