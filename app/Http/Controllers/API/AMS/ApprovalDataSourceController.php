<?php

namespace App\Http\Controllers\API\AMS;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Models\CMS\FormMaster;
use App\Models\CMS\FormMasterTitle;
use Illuminate\Http\Request;

class ApprovalDataSourceController extends BaseController
{
    /**
     * Fields available from the Ticketing system.
     */
    public function ticketingFields()
    {
        $fields = [
            ['code' => 'ticket_number', 'label' => 'Ticket Number', 'type' => 'string'],
            ['code' => 'subject', 'label' => 'Subject', 'type' => 'string'],
            ['code' => 'description', 'label' => 'Description', 'type' => 'string'],
            ['code' => 'status', 'label' => 'Status', 'type' => 'string'],
            ['code' => 'priority', 'label' => 'Priority', 'type' => 'string'],
            ['code' => 'category', 'label' => 'Category', 'type' => 'string'],
            ['code' => 'queue', 'label' => 'Queue', 'type' => 'string'],
            ['code' => 'assignee', 'label' => 'Assignee', 'type' => 'string'],
            ['code' => 'requester', 'label' => 'Requester', 'type' => 'string'],
            ['code' => 'requester_email', 'label' => 'Requester Email', 'type' => 'string'],
            ['code' => 'channel', 'label' => 'Channel', 'type' => 'string'],
            ['code' => 'approval_status', 'label' => 'Approval Status', 'type' => 'string'],
            ['code' => 'resolution_due_at', 'label' => 'Resolution Due', 'type' => 'date'],
            ['code' => 'created_at', 'label' => 'Created At', 'type' => 'date'],
        ];

        return $this->handleResponse($fields, 'Ticketing fields');
    }

    /**
     * CMS forms that can be used as a data source.
     */
    public function cmsForms()
    {
        $forms = FormMasterTitle::query()
            ->where('cfmt_quiz_flag', 0)
            ->orderBy('cfmt_title')
            ->get(['id', 'cfmt_title']);

        $data = $forms->map(fn ($form) => [
            'id' => (int) $form->id,
            'title' => $form->cfmt_title,
        ])->values();

        return $this->handleResponse($data, 'CMS forms');
    }

    /**
     * Fields of a CMS form (by label), for inserting into approval content.
     */
    public function cmsFields(Request $request)
    {
        $request->validate([
            'form_id' => 'required|integer',
        ]);

        $fields = FormMaster::where('cfmt_id', (int) $request->form_id)
            ->where('cfm_type', 'form')
            ->orderBy('cfm_seq_name')
            ->orderBy('id')
            ->get(['id', 'cfm_content']);

        $result = [];

        foreach ($fields as $field) {
            $content = json_decode((string) $field->cfm_content, true);
            $content = is_array($content) ? $content : [];

            $component = is_array($content['component'] ?? null) ? $content['component'] : [];
            $value = is_array($component['value'] ?? null) ? $component['value'] : $component;

            $type = strtolower((string) ($value['type'] ?? ($component['type'] ?? 'text')));
            $comp = strtolower((string) ($value['comp'] ?? ''));
            $maxFiles = (int) ($value['maxFiles'] ?? $value['max_files'] ?? 0);

            $multi = in_array($type, ['multiple-checkbox', 'multiple-table-multi', 'multiple-dms'], true)
                || ($value['multiple'] ?? false) === true
                || ($value['isMultiple'] ?? false) === true
                || ($component['multiple'] ?? false) === true
                || ($type === 'upload' && $maxFiles > 1)
                || ($comp === 'q-file' && $maxFiles > 1);

            $result[] = [
                'field_id' => (int) $field->id,
                'label' => (string) ($content['label'] ?? ('Field ' . $field->id)),
                'component' => $type,
                'multi' => $multi,
                'var_type' => in_array($type, ['date', 'datepicker'], true) ? 'date' : 'string',
            ];
        }

        return $this->handleResponse($result, 'CMS fields');
    }
}
