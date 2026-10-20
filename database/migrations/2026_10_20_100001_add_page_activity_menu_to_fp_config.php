<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const MENU_VALUE = 'activityManage/indexActivityManage';

    public function up(): void
    {
        $conn = DB::connection('sqlsrv');

        $menuId = $conn->table('portal_gencode_mstr')
            ->where('pgm_code', 'FP_CONF_MENU')
            ->where('pgm_value', self::MENU_VALUE)
            ->whereNull('deleted_at')
            ->value('id');

        if (!$menuId) {
            $menuId = $conn->table('portal_gencode_mstr')->insertGetId([
                'pgm_code' => 'FP_CONF_MENU',
                'pgm_value' => self::MENU_VALUE,
                'pgm_value2' => 'insights',
                'pgm_value3' => '8',
                'pgm_desc' => 'User Activity',
                'pgm_desc2' => '1',
                'pgm_desc3' => null,
                'pgm_created_by' => 'system',
                'pgm_parent' => null,
                'pgm_order' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Grant the new menu to every user that already has Front Page
        // configuration access (UPDATE_FP rows).
        $users = $conn->table('portal_gencode_mstr')
            ->where('pgm_code', 'UPDATE_FP')
            ->whereNull('deleted_at')
            ->distinct()
            ->pluck('pgm_value');

        foreach ($users as $username) {
            if ($username === null || $username === '') {
                continue;
            }

            $granted = $conn->table('portal_gencode_mstr')
                ->where('pgm_code', 'UPDATE_FP')
                ->where('pgm_value', $username)
                ->where('pgm_value2', (string) $menuId)
                ->whereNull('deleted_at')
                ->exists();

            if ($granted) {
                continue;
            }

            $conn->table('portal_gencode_mstr')->insert([
                'pgm_code' => 'UPDATE_FP',
                'pgm_value' => $username,
                'pgm_value2' => (string) $menuId,
                'pgm_value3' => 'all',
                'pgm_desc' => 'For Manage FP',
                'pgm_desc2' => null,
                'pgm_desc3' => null,
                'pgm_created_by' => 'system',
                'pgm_parent' => null,
                'pgm_order' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $conn = DB::connection('sqlsrv');

        $menuId = $conn->table('portal_gencode_mstr')
            ->where('pgm_code', 'FP_CONF_MENU')
            ->where('pgm_value', self::MENU_VALUE)
            ->value('id');

        if (!$menuId) {
            return;
        }

        $conn->table('portal_gencode_mstr')
            ->where('pgm_code', 'UPDATE_FP')
            ->where('pgm_value2', (string) $menuId)
            ->delete();

        $conn->table('portal_gencode_mstr')
            ->where('id', $menuId)
            ->where('pgm_code', 'FP_CONF_MENU')
            ->delete();
    }
};
