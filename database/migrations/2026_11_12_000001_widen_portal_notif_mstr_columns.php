<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The signed post links (with ?src=email&for=<email>&sig=<hmac>) regularly
     * exceeded nvarchar(255), causing "String or binary data would be truncated"
     * when a notification row was inserted. Widen the free-text columns.
     */
    public function up(): void
    {
        $this->widen('pnm_action_url', 'nvarchar(max)', 'text');
        $this->widen('pnm_title', 'nvarchar(max)', 'text');
    }

    public function down(): void
    {
        // Widening is intentionally not reversed; narrowing could truncate data.
    }

    private function widen(string $column, string $sqlServerType, string $genericType): void
    {
        $table = 'portal_notif_mstr';

        if (!Schema::connection('sqlsrv')->hasTable($table)
            || !Schema::connection('sqlsrv')->hasColumn($table, $column)) {
            return;
        }

        $driver = DB::connection('sqlsrv')->getDriverName();

        if ($driver !== 'sqlsrv') {
            // ponytail: mysql/pgsql/sqlite — Laravel's change() handles the cast.
            Schema::connection('sqlsrv')->table($table, function ($t) use ($column) {
                $t->text($column)->nullable()->change();
            });

            return;
        }

        $meta = DB::connection('sqlsrv')->selectOne(
            'SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        );

        $nullability = ($meta && strtoupper((string) $meta->IS_NULLABLE) === 'NO') ? 'NOT NULL' : 'NULL';

        DB::connection('sqlsrv')->statement(
            "ALTER TABLE [{$table}] ALTER COLUMN [{$column}] {$sqlServerType} {$nullability}"
        );
    }
};
