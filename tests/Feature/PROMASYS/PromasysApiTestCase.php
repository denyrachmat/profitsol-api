<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbCard;
use App\Models\PROMASYS\KbCardSeq;
use App\Models\PROMASYS\KbLabel;
use App\Models\PROMASYS\KbMember;
use App\Models\PROMASYS\KbProject;
use App\Models\PROMASYS\KbStage;
use App\Models\User;
use App\Services\PROMASYS\KbCardCodeService;
use App\Services\PROMASYS\KbPermissionService;
use App\Services\PROMASYS\KbUserDirectory;
use App\Services\PROMASYS\PromasysNotificationMailer;
use App\Services\PROMASYS\PromasysNotificationStore;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

abstract class PromasysApiTestCase extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['sqlsrv_kanban'];

    protected FakeKbPermissionService $permissions;
    protected FakeKbUserDirectory $users;
    protected FakePromasysNotificationStore $notifications;
    protected FakePromasysNotificationMailer $notificationMailer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->permissions = new FakeKbPermissionService();
        $this->users = new FakeKbUserDirectory();
        $this->notifications = new FakePromasysNotificationStore();
        $this->notificationMailer = new FakePromasysNotificationMailer();

        $this->app->instance(KbPermissionService::class, $this->permissions);
        $this->app->instance(KbUserDirectory::class, $this->users);
        $this->app->instance(PromasysNotificationStore::class, $this->notifications);
        $this->app->instance(PromasysNotificationMailer::class, $this->notificationMailer);
    }

    protected function actingUser(string $username): User
    {
        $user = new User([
            'username' => $username,
            'email' => $username . '@example.test',
        ]);
        $user->id = abs(crc32($username));

        $this->actingAs($user, 'sanctum');

        return $user;
    }

    protected function makeProject(string $owner, string $code, array $overrides = []): KbProject
    {
        $project = KbProject::create(array_merge([
            'kbp_code' => strtoupper($code),
            'kbp_name' => 'Project ' . strtoupper($code),
            'kbp_desc' => null,
            'kbp_mode' => 'kanban',
            'kbp_owner' => $owner,
            'kbp_visibility' => 'private',
            'kbp_is_active' => true,
            'kbp_settings' => null,
            'created_by' => $owner,
            'updated_by' => $owner,
        ], $overrides));

        KbMember::create([
            'kbp_id' => $project->id,
            'kbm_username' => $owner,
            'kbm_role' => KbPermissionService::ROLE_OWNER,
            'created_by' => $owner,
            'updated_by' => $owner,
        ]);

        KbCardSeq::create([
            'kbp_id' => $project->id,
            'kbsq_last' => 0,
        ]);

        return $project;
    }

    protected function makeStage(KbProject $project, string $code, array $overrides = []): KbStage
    {
        $order = ((int) KbStage::where('kbp_id', $project->id)
            ->where('kbs_is_active', true)
            ->max('kbs_order')) + 1;

        return KbStage::create(array_merge([
            'kbp_id' => $project->id,
            'kbs_code' => strtoupper($code),
            'kbs_name' => 'Stage ' . strtoupper($code),
            'kbs_color' => null,
            'kbs_order' => $order,
            'kbs_type' => 'todo',
            'kbs_wip_limit' => null,
            'kbs_is_active' => true,
            'created_by' => $project->kbp_owner,
            'updated_by' => $project->kbp_owner,
        ], $overrides));
    }

    protected function makeCard(KbProject $project, KbStage $stage, array $overrides = []): KbCard
    {
        $code = app(KbCardCodeService::class)->nextCode($project->kbp_code, $project->id);

        return KbCard::create(array_merge([
            'kbp_id' => $project->id,
            'kbs_id' => $stage->id,
            'kbc_code' => $code,
            'kbc_title' => 'Test card',
            'kbc_desc' => null,
            'kbc_type' => 'task',
            'kbc_priority' => 'medium',
            'kbc_assignee' => null,
            'kbc_reporter' => $project->kbp_owner,
            'kbc_start_date' => null,
            'kbc_due_date' => null,
            'kbc_completed_at' => null,
            'kbc_points' => null,
            'kbc_rank' => '000000001000',
            'kbc_status' => 'active',
            'kbc_version' => 1,
            'created_by' => $project->kbp_owner,
            'updated_by' => $project->kbp_owner,
        ], $overrides));
    }

    protected function makeLabel(KbProject $project, string $name, array $overrides = []): KbLabel
    {
        return KbLabel::create(array_merge([
            'kbp_id' => $project->id,
            'kbl_name' => trim($name),
            'kbl_color' => null,
            'created_by' => $project->kbp_owner,
        ], $overrides));
    }

    protected function addMember(KbProject $project, string $username, string $role): KbMember
    {
        return KbMember::create([
            'kbp_id' => $project->id,
            'kbm_username' => $username,
            'kbm_role' => $role,
            'created_by' => $project->kbp_owner,
            'updated_by' => $project->kbp_owner,
        ]);
    }

    protected function uniqueCode(string $prefix = 'P'): string
    {
        return strtoupper($prefix . Str::random(5));
    }
}

class FakeKbPermissionService extends KbPermissionService
{
    public bool $hasAppAccess = true;

    public function portalHasAppAccess(string $username): bool
    {
        return $this->hasAppAccess;
    }
}

class FakeKbUserDirectory extends KbUserDirectory
{
    public array $active = [];
    public array $names = [];
    public int $displayNameCalls = 0;

    public function existsActive(string $username): bool
    {
        return in_array($username, $this->active, true);
    }

    public function displayNames(array $usernames): array
    {
        $this->displayNameCalls++;
        $result = [];

        foreach ($usernames as $username) {
            $result[$username] = $this->names[$username] ?? $username;
        }

        return $result;
    }
}

class FakePromasysNotificationStore implements PromasysNotificationStore
{
    public array $created = [];
    public bool $fail = false;

    public function create(array $payload): array
    {
        if ($this->fail) {
            throw new \RuntimeException('forced notification failure');
        }

        $this->created[] = $payload;

        return $payload;
    }
}

class FakePromasysNotificationMailer implements PromasysNotificationMailer
{
    public array $sent = [];

    public function send(
        string $recipient,
        string $subject,
        string $content,
        string $link,
        string $idempotencyBase = ''
    ): void {
        $this->sent[] = [
            'recipient' => $recipient,
            'subject' => $subject,
            'content' => $content,
            'link' => $link,
            'idempotency_base' => $idempotencyBase,
        ];
    }
}
