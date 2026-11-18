<?php

namespace Tests\Feature\PROMASYS;

use App\Exceptions\PROMASYS\PromasysConfigurationException;
use App\Http\Middleware\EnsureKbAppAccess;
use App\Models\User;
use App\Services\PROMASYS\KbPermissionService;
use App\Services\PROMASYS\PromasysPortalAppCode;
use App\Services\PROMASYS\PromasysPortalStore;
use Database\Seeders\PromasysAppSeeder;
use Database\Seeders\PromasysRoleMappingSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PortalAppCodeConfigurationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'promasys.portal_app_code' => 'E001',
        ]);

        DB::purge('sqlite');

        Schema::connection('sqlite')->create('portal_role_users_map', function (Blueprint $table) {
            $table->string('u_username');
            $table->unsignedBigInteger('rm_role_id');
        });

        Schema::connection('sqlite')->create('portal_role_app_map', function (Blueprint $table) {
            $table->string('u_username')->nullable();
            $table->unsignedBigInteger('rm_role_id');
            $table->string('am_app_id');
            $table->string('am_app_parent')->nullable();
        });

        DB::connection('sqlite')->table('portal_role_users_map')->insert([
            ['u_username' => 'root_e001', 'rm_role_id' => 7],
            ['u_username' => 'root_e999', 'rm_role_id' => 8],
        ]);

        DB::connection('sqlite')->table('portal_role_app_map')->insert([
            ['u_username' => 'SYSTEM', 'rm_role_id' => 7, 'am_app_id' => 'E001', 'am_app_parent' => null],
            ['u_username' => 'SYSTEM', 'rm_role_id' => 8, 'am_app_id' => 'E999', 'am_app_parent' => null],
        ]);
    }

    public function test_resolver_uses_configured_code_and_trims_whitespace(): void
    {
        config(['promasys.portal_app_code' => '  E001  ']);

        $this->assertSame('E001', PromasysPortalAppCode::resolve());
    }

    public function test_resolver_respects_a_different_configured_code(): void
    {
        config(['promasys.portal_app_code' => 'E999']);

        $this->assertSame('E999', PromasysPortalAppCode::resolve());
    }

    public function test_missing_configured_code_throws_explicitly(): void
    {
        config(['promasys.portal_app_code' => null]);

        $this->expectException(PromasysConfigurationException::class);
        $this->expectExceptionMessage(
            'Promasys configuration error: PROMASYS_PORTAL_APP_CODE is not configured.'
        );

        PromasysPortalAppCode::resolve();
    }

    public function test_blank_configured_code_throws_explicitly(): void
    {
        config(['promasys.portal_app_code' => '   ']);

        $this->expectException(PromasysConfigurationException::class);
        $this->expectExceptionMessage(
            'Promasys configuration error: PROMASYS_PORTAL_APP_CODE is not configured.'
        );

        PromasysPortalAppCode::resolve();
    }

    public function test_permission_service_uses_configured_app_code(): void
    {
        $service = new KbPermissionService();

        $this->assertTrue($service->portalHasAppAccess('root_e001'));
        $this->assertFalse($service->portalHasAppAccess('root_e999'));

        config(['promasys.portal_app_code' => 'E999']);

        $this->assertFalse($service->portalHasAppAccess('root_e001'));
        $this->assertTrue($service->portalHasAppAccess('root_e999'));
    }

    public function test_middleware_uses_configured_app_code(): void
    {
        $middleware = new EnsureKbAppAccess(new KbPermissionService());

        $allowed = $middleware->handle(
            $this->requestFor('root_e001'),
            fn () => response()->json(['allowed' => true])
        );

        $this->assertSame(200, $allowed->getStatusCode());

        config(['promasys.portal_app_code' => 'E999']);

        $forbidden = $middleware->handle(
            $this->requestFor('root_e001'),
            fn () => response()->json(['allowed' => true])
        );

        $this->assertSame(403, $forbidden->getStatusCode());
        $this->assertSame('Forbidden.', $forbidden->getData(true)['message']);
    }

    public function test_app_seeder_uses_configured_app_code(): void
    {
        $store = new FakePortalStoreForConfigurationTest();
        $this->app->instance(PromasysPortalStore::class, $store);

        (new PromasysAppSeeder())->run();

        $this->assertArrayHasKey('E001', $store->apps);
        $this->assertSame('Promasys', $store->apps['E001']['am_app_name']);
        $this->assertArrayNotHasKey('PROMASYS', $store->apps);
    }

    public function test_role_mapping_seeder_uses_configured_app_code(): void
    {
        $store = new FakePortalStoreForConfigurationTest();
        $this->app->instance(PromasysPortalStore::class, $store);

        config(['promasys.portal_role_ids' => [2, 3]]);

        (new PromasysRoleMappingSeeder())->run();

        $this->assertArrayHasKey('E001|2', $store->roleMaps);
        $this->assertArrayHasKey('E001|3', $store->roleMaps);
        $this->assertArrayNotHasKey('PROMASYS|2', $store->roleMaps);
    }

    public function test_role_mapping_seeder_respects_a_different_configured_code(): void
    {
        $store = new FakePortalStoreForConfigurationTest();
        $this->app->instance(PromasysPortalStore::class, $store);

        config([
            'promasys.portal_app_code' => 'E999',
            'promasys.portal_role_ids' => [4],
        ]);

        (new PromasysRoleMappingSeeder())->run();

        $this->assertArrayHasKey('E999|4', $store->roleMaps);
        $this->assertArrayNotHasKey('E001|4', $store->roleMaps);
    }

    public function test_role_mapping_seeder_without_role_ids_creates_no_mappings(): void
    {
        $store = new FakePortalStoreForConfigurationTest();
        $this->app->instance(PromasysPortalStore::class, $store);

        config(['promasys.portal_role_ids' => []]);

        (new PromasysRoleMappingSeeder())->run();

        $this->assertSame([], $store->roleMaps);
    }

    public function test_role_mapping_seeder_fails_without_configured_app_code(): void
    {
        $store = new FakePortalStoreForConfigurationTest();
        $this->app->instance(PromasysPortalStore::class, $store);

        config([
            'promasys.portal_app_code' => null,
            'promasys.portal_role_ids' => [2],
        ]);

        $this->expectException(PromasysConfigurationException::class);

        (new PromasysRoleMappingSeeder())->run();
    }

    private function requestFor(string $username): Request
    {
        $request = Request::create('/api/kb/projects', 'GET');
        $user = new User();
        $user->username = $username;
        $request->setUserResolver(fn () => $user);

        return $request;
    }
}

class FakePortalStoreForConfigurationTest implements PromasysPortalStore
{
    public array $apps = [];
    public array $roleMaps = [];

    public function upsertApp(array $values): array
    {
        $code = $values['am_app_code'];
        $this->apps[$code] = $values;

        return $values;
    }

    public function firstOrCreateRoleMap(int $roleId, string $appCode, array $values): array
    {
        $key = $appCode . '|' . $roleId;

        if (!isset($this->roleMaps[$key])) {
            $this->roleMaps[$key] = array_merge($values, [
                'rm_role_id' => $roleId,
                'am_app_id' => $appCode,
            ]);
        }

        return $this->roleMaps[$key];
    }
}
