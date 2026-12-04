<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_ams')->table('ams_apprv_mstr', function (Blueprint $table) {
            // Integration that owns this approval workflow: generic|cms|ticketing|hs_upload|external
            $table->string('ams_source', 50)->nullable();
            // Optional per-source config (e.g. allowed CMS form ids, selected fields).
            $table->longText('ams_source_config')->nullable();
            // Variable schema for the email "Notification Content" template.
            $table->longText('ams_content_variables')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_ams')->table('ams_apprv_mstr', function (Blueprint $table) {
            $table->dropColumn(['ams_source', 'ams_source_config', 'ams_content_variables']);
        });
    }
};
