<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_cms')->table('cms_form_drafts', function (Blueprint $table) {
            $table->integer('cfd_source_form_id')->nullable();
            $table->integer('cfd_source_batch_id')->nullable();

            $table->index(
                ['cfm_id', 'p_u_username', 'cfd_source_batch_id'],
                'cms_form_drafts_source_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_cms')->table('cms_form_drafts', function (Blueprint $table) {
            $table->dropIndex('cms_form_drafts_source_idx');
            $table->dropColumn(['cfd_source_form_id', 'cfd_source_batch_id']);
        });
    }
};
