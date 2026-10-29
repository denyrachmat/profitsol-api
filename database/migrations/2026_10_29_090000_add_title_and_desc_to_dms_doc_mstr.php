<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Optional human-readable metadata for DMS documents. Shown by the page
     * builder "files" widget when enabled; empty by default.
     */
    public function up(): void
    {
        Schema::connection('sqlsrv_dms')->table('dms_doc_mstr', function (Blueprint $table) {
            if (!Schema::connection('sqlsrv_dms')->hasColumn('dms_doc_mstr', 'ddm_title')) {
                $table->string('ddm_title', 200)->nullable();
            }

            if (!Schema::connection('sqlsrv_dms')->hasColumn('dms_doc_mstr', 'ddm_desc')) {
                $table->string('ddm_desc', 1000)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_dms')->table('dms_doc_mstr', function (Blueprint $table) {
            if (Schema::connection('sqlsrv_dms')->hasColumn('dms_doc_mstr', 'ddm_title')) {
                $table->dropColumn('ddm_title');
            }

            if (Schema::connection('sqlsrv_dms')->hasColumn('dms_doc_mstr', 'ddm_desc')) {
                $table->dropColumn('ddm_desc');
            }
        });
    }
};
