<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbActivity;
use App\Models\PROMASYS\KbComment;
use App\Services\PROMASYS\KbCommentService;
use Illuminate\Support\Facades\DB;

class CommentApiTest extends PromasysApiTestCase
{
    public function test_unauthenticated_returns_401(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('K'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->getJson('/api/kb/cards/' . $card->id . '/comments')->assertStatus(401);
        $this->postJson('/api/kb/cards/' . $card->id . '/comments', [
            'body' => 'Hello',
        ])->assertStatus(401);
    }

    public function test_no_portal_access_returns_403(): void
    {
        $this->actingUser('owner_user');
        $this->permissions->hasAppAccess = false;
        $project = $this->makeProject('owner_user', $this->uniqueCode('K'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->getJson('/api/kb/cards/' . $card->id . '/comments')->assertStatus(403);
        $this->postJson('/api/kb/cards/' . $card->id . '/comments', [
            'body' => 'Hello',
        ])->assertStatus(403);
    }

    public function test_non_member_cannot_access_comments(): void
    {
        $this->actingUser('stranger_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('K'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->getJson('/api/kb/cards/' . $card->id . '/comments')->assertStatus(403);
        $this->postJson('/api/kb/cards/' . $card->id . '/comments', [
            'body' => 'Hello',
        ])->assertStatus(403);
    }

    public function test_viewer_can_read_but_not_comment(): void
    {
        $this->actingUser('viewer_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('K'));
        $this->addMember($project, 'viewer_user', 'viewer');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->getJson('/api/kb/cards/' . $card->id . '/comments')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        $this->postJson('/api/kb/cards/' . $card->id . '/comments', [
            'body' => 'Nope',
        ])->assertStatus(403);
    }

    public function test_member_can_comment(): void
    {
        $this->actingUser('member_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('K'));
        $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->postJson('/api/kb/cards/' . $card->id . '/comments', [
            'body' => 'Hello',
        ])->assertStatus(200)
            ->assertJsonPath('data.author', 'member_user')
            ->assertJsonPath('data.body', 'Hello');

        $this->assertSame('member_user', KbComment::where('kbc_id', $card->id)->firstOrFail()->kbc_comment_author);
        $this->assertTrue(KbActivity::where('kbc_id', $card->id)->where('kba_action', 'commented')->exists());
    }

    public function test_admin_and_owner_can_comment(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('K'));
        $this->addMember($project, 'admin_user', 'admin');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->actingUser('admin_user');
        $this->postJson('/api/kb/cards/' . $card->id . '/comments', [
            'body' => 'Admin comment',
        ])->assertStatus(200);

        $this->actingUser('owner_user');
        $this->postJson('/api/kb/cards/' . $card->id . '/comments', [
            'body' => 'Owner comment',
        ])->assertStatus(200);

        $this->assertSame(2, KbComment::where('kbc_id', $card->id)->count());
    }

    public function test_blank_comment_rejected(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('K'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->postJson('/api/kb/cards/' . $card->id . '/comments', [
            'body' => '   ',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['body']]);
    }

    public function test_comment_author_is_actor_and_spoof_ignored(): void
    {
        $this->actingUser('member_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('K'));
        $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->postJson('/api/kb/cards/' . $card->id . '/comments', [
            'body' => 'Spoofed',
            'author' => 'spoofed_author',
            'username' => 'spoofed_username',
        ])->assertStatus(200)
            ->assertJsonPath('data.author', 'member_user');

        $comment = KbComment::where('kbc_id', $card->id)->where('kbc_comment_body', 'Spoofed')->firstOrFail();

        $this->assertSame('member_user', $comment->kbc_comment_author);
    }

    public function test_comment_failure_rolls_back(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('K'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $service = $this->app->make(KbCommentService::class);
        $failed = false;

        DB::connection('sqlsrv_kanban')->listen(function ($query) use (&$failed) {
            if (!$failed && stripos($query->sql, 'insert') !== false && stripos($query->sql, 'kb_activity_hist') !== false) {
                $failed = true;
                throw new \RuntimeException('forced comment activity failure');
            }
        });

        $thrown = null;

        try {
            $service->addComment($card, 'owner_user', 'Rollback comment');
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown);
        $this->assertStringContainsString('forced comment activity failure', $thrown->getMessage());
        $this->assertSame(0, KbComment::where('kbc_comment_body', 'Rollback comment')->count());
        $this->assertSame(0, KbActivity::where('kbc_id', $card->id)->where('kba_action', 'commented')->count());
    }

    public function test_comments_are_deterministic_newest_first(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('K'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $first = $this->postJson('/api/kb/cards/' . $card->id . '/comments', [
            'body' => 'First',
        ])->assertStatus(200);

        $second = $this->postJson('/api/kb/cards/' . $card->id . '/comments', [
            'body' => 'Second',
        ])->assertStatus(200);

        $this->getJson('/api/kb/cards/' . $card->id . '/comments')
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $second->json('data.id'))
            ->assertJsonPath('data.1.id', $first->json('data.id'));
    }

    public function test_cross_project_comments_blocked(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('K'));
        $projectB = $this->makeProject('other_owner', $this->uniqueCode('L'));
        $stageB = $this->makeStage($projectB, 'TODO');
        $cardB = $this->makeCard($projectB, $stageB);

        $this->getJson('/api/kb/cards/' . $cardB->id . '/comments')->assertStatus(403);
        $this->postJson('/api/kb/cards/' . $cardB->id . '/comments', [
            'body' => 'Nope',
        ])->assertStatus(403);

        $this->getJson('/api/kb/projects/' . $projectA->id . '/labels')->assertStatus(200);
    }
}
