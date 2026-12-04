<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_cms')->create('cms_form_drafts', function (Blueprint $table) {
            $table->id();
            $table->integer('cfm_id');
            $table->string('p_u_username', 100);
            $table->longText('cfd_answers');
            $table->timestamps();

            $table->index(['cfm_id', 'p_u_username']);
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_cms')->dropIfExists('cms_form_drafts');
    }
};
