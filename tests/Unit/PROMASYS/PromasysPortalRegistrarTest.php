<?php

namespace Tests\Unit\PROMASYS;

use App\Exceptions\PROMASYS\PromasysConfigurationException;
use App\Services\PROMASYS\PromasysPortalRegistrar;
use App\Services\PROMASYS\PromasysPortalStore;
use Tests\TestCase;

class PromasysPortalRegistrarTest extends TestCase
{
    private FakePromasysPortalStore $store;
    private PromasysPortalRegistrar $registrar;

    protected function setUp(): void
    {
        parent::setUp();

        config(['promasys.portal_app_code' => 'E001']);

        $this->store = new FakePromasysPortalStore();
        $this->registrar = new PromasysPortalRegistrar($this->store);
    }

    public function test_app_definition_uses_configured_app_code(): void
    {
        $definition = $this->registrar->appDefinition();

        $this->assertSame('E001', $definition['am_app_code']);
    }

    public function test_app_definition_uses_frozen_values(): void
    {
        $definition = $this->registrar->appDefinition();

        $this->assertSame('Promasys', $definition['am_app_name']);
        $this->assertSame('Promasys/indexPromasys', $definition['am_app_url']);
        $this->assertSame('view_kanban', $definition['am_app_icon']);
        $this->assertSame('Project Management System', $definition['am_app_desc']);
        $this->assertNull($definition['am_app_parent']);
        $this->assertFalse($definition['am_is_drawer']);
        $this->assertFalse($definition['am_is_files']);
        $this->assertSame('SYSTEM', $definition['u_username']);
    }

    public function test_app_definition_uses_only_verified_portal_fields(): void
    {
        $definition = $this->registrar->appDefinition();

        $this->assertArrayNotHasKey('am_is_router', $definition);
        $this->assertArrayNotHasKey('am_is_shared', $definition);
        $this->assertArrayNotHasKey('am_local_form', $definition);
    }

    public function test_register_app_is_idempotent(): void
    {
        $first = $this->registrar->registerApp();
        $second = $this->registrar->registerApp();

        $this->assertSame($first, $second);
        $this->assertCount(1, $this->store->apps);
        $this->assertSame('E001', $this->store->apps['E001']['am_app_code']);
        $this->assertSame('Promasys/indexPromasys', $this->store->apps['E001']['am_app_url']);
    }

    public function test_register_app_does_not_map_roles(): void
    {
        $this->registrar->registerApp();

        $this->assertSame([], $this->store->roleMaps);
    }

    public function test_register_roles_requires_explicit_ids(): void
    {
        $this->assertSame([], $this->registrar->registerRoles([]));
        $this->assertSame([], $this->store->roleMaps);
    }

    public function test_register_roles_is_idempotent(): void
    {
        $this->registrar->registerApp();
        $this->registrar->registerRoles([2, 3]);
        $this->registrar->registerRoles([2, 3]);

        $this->assertCount(2, $this->store->roleMaps);
        $this->assertSame('E001', $this->store->roleMaps['E001|2']['am_app_id']);
        $this->assertSame(2, (int) $this->store->roleMaps['E001|2']['rm_role_id']);
        $this->assertNull($this->store->roleMaps['E001|2']['am_app_parent']);
        $this->assertSame('SYSTEM', $this->store->roleMaps['E001|2']['u_username']);
        $this->assertSame(3, (int) $this->store->roleMaps['E001|3']['rm_role_id']);
    }

    public function test_invalid_role_ids_are_ignored(): void
    {
        $this->registrar->registerRoles([0, -1, 2]);

        $this->assertCount(1, $this->store->roleMaps);
        $this->assertArrayHasKey('E001|2', $this->store->roleMaps);
    }

    public function test_role_map_definition_uses_configured_app_code(): void
    {
        $definition = $this->registrar->roleMapDefinition(7);

        $this->assertSame('E001', $definition['am_app_id']);
        $this->assertSame(7, $definition['rm_role_id']);
        $this->assertNull($definition['am_app_parent']);
        $this->assertSame('SYSTEM', $definition['u_username']);
    }

    public function test_different_configured_app_code_is_respected(): void
    {
        config(['promasys.portal_app_code' => 'E999']);

        $appDefinition = $this->registrar->appDefinition();
        $roleDefinition = $this->registrar->roleMapDefinition(7);
        $this->registrar->registerRoles([7]);

        $this->assertSame('E999', $appDefinition['am_app_code']);
        $this->assertSame('E999', $roleDefinition['am_app_id']);
        $this->assertArrayHasKey('E999|7', $this->store->roleMaps);
    }

    public function test_missing_app_code_fails_explicitly(): void
    {
        config(['promasys.portal_app_code' => null]);

        $this->expectException(PromasysConfigurationException::class);
        $this->expectExceptionMessage(
            'Promasys configuration error: PROMASYS_PORTAL_APP_CODE is not configured.'
        );

        $this->registrar->appDefinition();
    }

    public function test_blank_app_code_fails_explicitly(): void
    {
        config(['promasys.portal_app_code' => '   ']);

        $this->expectException(PromasysConfigurationException::class);
        $this->expectExceptionMessage(
            'Promasys configuration error: PROMASYS_PORTAL_APP_CODE is not configured.'
        );

        $this->registrar->roleMapDefinition(7);
    }
}

class FakePromasysPortalStore implements PromasysPortalStore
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
