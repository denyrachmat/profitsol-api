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
            if (!Schema::connection('sqlsrv_cms')->hasColumn('cms_form_logics_det', 'cfld_actions')) {
                Schema::connection('sqlsrv_cms')->table('cms_form_logics_det', function (Blueprint $table) {
                    $table->string('cfld_actions');
                });
            }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('sqlsrv_cms')->table('cms_form_logics_det', function (Blueprint $table) {
            $table->string('cfld_actions');
        });
    }
};
