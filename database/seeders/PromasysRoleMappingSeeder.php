<?php

namespace Database\Seeders;

use App\Services\PROMASYS\PromasysPortalAppCode;
use App\Services\PROMASYS\PromasysPortalRegistrar;
use App\Services\PROMASYS\PromasysPortalStore;
use Illuminate\Database\Seeder;

class PromasysRoleMappingSeeder extends Seeder
{
    public function run(): void
    {
        PromasysPortalAppCode::resolve();
        $roleIds = config('promasys.portal_role_ids', []);

        if ($roleIds === []) {
            if (isset($this->command)) {
                $this->command->warn('PROMASYS_PORTAL_ROLE_IDS is not configured; no Promasys role mappings were created.');
            }

            return;
        }

        $registrar = new PromasysPortalRegistrar(app(PromasysPortalStore::class));
        $registrar->registerRoles($roleIds);
    }
}
