<?php

namespace Database\Seeders;

use App\Services\PROMASYS\PromasysPortalRegistrar;
use App\Services\PROMASYS\PromasysPortalStore;
use Illuminate\Database\Seeder;

class PromasysAppSeeder extends Seeder
{
    public function run(): void
    {
        $registrar = new PromasysPortalRegistrar(app(PromasysPortalStore::class));
        $registrar->registerApp();
    }
}
