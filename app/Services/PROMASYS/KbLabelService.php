<?php

namespace App\Services\PROMASYS;

use App\Exceptions\PROMASYS\KbValidationException;
use App\Models\PROMASYS\KbCardLabel;
use App\Models\PROMASYS\KbLabel;
use App\Models\PROMASYS\KbProject;
use Illuminate\Support\Facades\DB;

class KbLabelService
{
    public function __construct(protected KbPermissionService $permissions)
    {
    }

    public function createLabel(KbProject $project, string $actor, array $data): KbLabel
    {
        $name = $this->normalizeName($data['name']);

        if ($this->nameExists($project->id, $name)) {
            throw new KbValidationException([
                'name' => ['Label name already exists in this project.'],
            ]);
        }

        return KbLabel::create([
            'kbp_id' => $project->id,
            'kbl_name' => $name,
            'kbl_color' => $data['color'] ?? null,
            'created_by' => $actor,
        ])->refresh();
    }

    public function importLabels(KbProject $target, string $actor, array $labelIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $labelIds)));

        return DB::connection('sqlsrv_kanban')->transaction(function () use ($target, $actor, $ids) {
            $existing = [];

            foreach (KbLabel::where('kbp_id', $target->id)->lockForUpdate()->get() as $label) {
                $existing[$this->nameKey($label->kbl_name)] = $label;
            }

            $sources = KbLabel::whereIn('id', $ids)->get()->keyBy('id');
            $created = [];
            $skipped = [];

            foreach ($ids as $id) {
                $source = $sources->get($id);

                if (!$source) {
                    $skipped[] = ['id' => $id, 'name' => null, 'reason' => 'not_found'];
                    continue;
                }

                if (!$this->permissions->can($source->kbp_id, $actor, KbPermissionService::ABILITY_VIEW)) {
                    $skipped[] = ['id' => $id, 'name' => null, 'reason' => 'inaccessible'];
                    continue;
                }

                $nameKey = $this->nameKey($source->kbl_name);

                if (isset($existing[$nameKey])) {
                    $skipped[] = [
                        'id' => $id,
                        'name' => $source->kbl_name,
                        'reason' => 'duplicate',
                    ];
                    continue;
                }

                $label = KbLabel::create([
                    'kbp_id' => $target->id,
                    'kbl_name' => $source->kbl_name,
                    'kbl_color' => $source->kbl_color,
                    'created_by' => $actor,
                ])->refresh();

                $existing[$nameKey] = $label;
                $created[] = $label;
            }

            return [
                'created' => $created,
                'skipped' => $skipped,
            ];
        });
    }

    public function updateLabel(KbLabel $label, string $actor, array $data): KbLabel
    {
        $name = array_key_exists('name', $data) ? $this->normalizeName($data['name']) : $label->kbl_name;

        if ($this->nameExists($label->kbp_id, $name, (int) $label->id)) {
            throw new KbValidationException([
                'name' => ['Label name already exists in this project.'],
            ]);
        }

        $label->fill([
            'kbl_name' => $name,
            'kbl_color' => array_key_exists('color', $data) ? $data['color'] : $label->kbl_color,
        ]);

        $label->save();

        return $label->refresh();
    }

    public function isAttached(KbLabel $label): bool
    {
        return KbCardLabel::where('kbl_id', $label->id)->exists();
    }

    public function deleteLabel(KbLabel $label): void
    {
        $label->delete();
    }

    protected function normalizeName(string $name): string
    {
        $name = trim($name);

        if ($name === '') {
            throw new KbValidationException([
                'name' => ['Label name is required.'],
            ]);
        }

        return $name;
    }

    protected function nameExists(int $projectId, string $name, ?int $ignoreId = null): bool
    {
        return KbLabel::where('kbp_id', $projectId)
            ->where('kbl_name', $name)
            ->when($ignoreId !== null, fn ($query) => $query->where('id', '<>', $ignoreId))
            ->exists();
    }

    protected function nameKey(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
