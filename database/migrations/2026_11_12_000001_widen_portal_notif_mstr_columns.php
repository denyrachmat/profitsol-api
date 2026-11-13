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
        $this->widen('pnm_action_url', 'nvarchar(max)');
        $this->widen('pnm_title', 'nvarchar(max)');
    }

    public function down(): void
    {
        // Widening is intentionally not reversed; narrowing could truncate data.
    }

    private function widen(string $column, string $type): void
    {
        $table = 'portal_notif_mstr';

        if (!Schema::connection('sqlsrv')->hasTable($table)
            || !Schema::connection('sqlsrv')->hasColumn($table, $column)) {
            return;
        }

        $meta = DB::connection('sqlsrv')->selectOne(
            'SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        );

        $nullability = ($meta && strtoupper((string) $meta->IS_NULLABLE) === 'NO') ? 'NOT NULL' : 'NULL';

        DB::connection('sqlsrv')->statement(
            "ALTER TABLE [{$table}] ALTER COLUMN [{$column}] {$type} {$nullability}"
        );
    }
};
