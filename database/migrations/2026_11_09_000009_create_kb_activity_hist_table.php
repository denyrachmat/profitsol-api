<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('kb_activity_hist', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('kbp_id');
            $table->unsignedBigInteger('kbc_id')->nullable();
            $table->string('kba_actor_username', 100);
            $table->string('kba_actor_type', 20)->default('user');
            $table->string('kba_action', 40);
            $table->string('kba_field', 60)->nullable();
            $table->text('kba_before')->nullable();
            $table->text('kba_after')->nullable();
            $table->text('kba_meta')->nullable();
            $table->string('kba_correlation_id', 64)->nullable();
            $table->timestamps();
            $table->index(['kbc_id', 'created_at']);
            $table->index(['kbp_id', 'created_at']);
            $table->index('kba_action');
            $table->foreign('kbp_id')->references('id')->on('kb_project_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('kb_activity_hist');
    }
};
