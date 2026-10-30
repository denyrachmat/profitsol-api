<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * MRS dynamic connections can target different SQL Server instances that
     * listen on different ports. Without a per-connection port, every report
     * used the sqlsrv_conn_dyn port and hit the wrong instance.
     */
    public function up(): void
    {
        $schema = Schema::connection('sqlsrv_mrs');

        if (!$schema->hasTable('mrs_db_mstr') || $schema->hasColumn('mrs_db_mstr', 'mdm_port')) {
            return;
        }

        $schema->table('mrs_db_mstr', function (Blueprint $table) {
            $table->integer('mdm_port')->nullable();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('sqlsrv_mrs');

        if ($schema->hasTable('mrs_db_mstr') && $schema->hasColumn('mrs_db_mstr', 'mdm_port')) {
            $schema->table('mrs_db_mstr', function (Blueprint $table) {
                $table->dropColumn('mdm_port');
            });
        }
    }
};
