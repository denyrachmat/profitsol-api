<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbLabel;

class LabelImportApiTest extends PromasysApiTestCase
{
    public function test_owner_can_reuse_labels_from_another_project(): void
    {
        $this->actingUser('owner_user');
        $source = $this->makeProject('owner_user', $this->uniqueCode('L'));
        $target = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $backend = $this->makeLabel($source, 'backend', ['kbl_color' => '#123456']);
        $frontend = $this->makeLabel($source, 'frontend', ['kbl_color' => '#ABCDEF']);

        $this->postJson($this->importUrl($target), [
            'label_ids' => [$backend->id, $frontend->id],
        ])->assertStatus(200)
            ->assertJsonCount(2, 'data.created')
            ->assertJsonCount(0, 'data.skipped')
            ->assertJsonPath('data.created.0.name', 'backend')
            ->assertJsonPath('data.created.0.color', '#123456')
            ->assertJsonPath('data.created.0.project_id', (int) $target->id);

        $this->assertSame(2, KbLabel::where('kbp_id', $target->id)->count());
        $this->assertSame(2, KbLabel::where('kbp_id', $source->id)->count());
        $this->assertNotSame(
            (int) $backend->id,
            (int) KbLabel::where('kbp_id', $target->id)->where('kbl_name', 'backend')->value('id')
        );
    }

    public function test_duplicate_names_are_skipped_without_overwriting_target(): void
    {
        $this->actingUser('owner_user');
        $source = $this->makeProject('owner_user', $this->uniqueCode('L'));
        $target = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $sourceLabel = $this->makeLabel($source, 'backend', ['kbl_color' => '#111111']);
        $targetLabel = $this->makeLabel($target, 'Backend', ['kbl_color' => '#222222']);

        $this->postJson($this->importUrl($target), [
            'label_ids' => [$sourceLabel->id],
        ])->assertStatus(200)
            ->assertJsonCount(0, 'data.created')
            ->assertJsonCount(1, 'data.skipped')
            ->assertJsonPath('data.skipped.0.reason', 'duplicate');

        $this->assertSame(
            '#222222',
            KbLabel::findOrFail($targetLabel->id)->kbl_color
        );
        $this->assertSame(1, KbLabel::where('kbp_id', $target->id)->count());
    }

    public function test_inaccessible_and_unknown_labels_are_skipped(): void
    {
        $this->actingUser('owner_user');
        $target = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $foreign = $this->makeProject('other_owner', $this->uniqueCode('L'));
        $foreignLabel = $this->makeLabel($foreign, 'secret-label');

        $this->postJson($this->importUrl($target), [
            'label_ids' => [$foreignLabel->id, 999999],
        ])->assertStatus(200)
            ->assertJsonCount(0, 'data.created')
            ->assertJsonCount(2, 'data.skipped')
            ->assertJsonPath('data.skipped.0.reason', 'inaccessible')
            ->assertJsonPath('data.skipped.0.name', null)
            ->assertJsonPath('data.skipped.1.reason', 'not_found');

        $this->assertSame(0, KbLabel::where('kbp_id', $target->id)->count());
    }

    public function test_member_cannot_import_labels(): void
    {
        $this->actingUser('member_user');
        $source = $this->makeProject('owner_user', $this->uniqueCode('L'));
        $target = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($target, 'member_user', 'member');
        $this->addMember($source, 'member_user', 'viewer');
        $label = $this->makeLabel($source, 'backend');

        $this->postJson($this->importUrl($target), [
            'label_ids' => [$label->id],
        ])->assertStatus(403);
    }

    public function test_import_requires_at_least_one_label(): void
    {
        $this->actingUser('owner_user');
        $target = $this->makeProject('owner_user', $this->uniqueCode('M'));

        $this->postJson($this->importUrl($target), [
            'label_ids' => [],
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['label_ids']]);
    }

    protected function importUrl($project): string
    {
        return '/api/kb/projects/' . $project->id . '/labels/import';
    }
}
