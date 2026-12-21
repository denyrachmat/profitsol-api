<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::connection('sqlsrv_dms')->hasColumn('dms_doc_folder_user_share_map', 'ddfus_token')) {
            Schema::connection('sqlsrv_dms')->table('dms_doc_folder_user_share_map', function (Blueprint $table) {
                $table->string('ddfus_token')->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::connection('sqlsrv_dms')->hasColumn('dms_doc_folder_user_share_map', 'ddfus_token')) {
            Schema::connection('sqlsrv_dms')->table('dms_doc_folder_user_share_map', function (Blueprint $table) {
                $table->dropColumn('ddfus_token');
            });
        }
    }
};
