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
            if (!Schema::connection('sqlsrv_dms')->hasColumn('dms_folder_mstr', 'dfm_root_mstr')) {
                Schema::connection('sqlsrv_dms')->table('dms_folder_mstr', function (Blueprint $table) {
                    $table->string('dfm_root_mstr')->nullable();
                });
            }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('sqlsrv_dms')->table('dms_folder_mstr', function (Blueprint $table) {
            $table->string('dfm_root_mstr');
        });
    }
};
