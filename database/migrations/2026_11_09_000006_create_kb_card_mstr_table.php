<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('kb_card_mstr', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('kbp_id');
            $table->unsignedBigInteger('kbs_id');
            $table->unsignedBigInteger('kbspr_id')->nullable();
            $table->unsignedBigInteger('kbc_parent_id')->nullable();
            $table->string('kbc_code', 30);
            $table->string('kbc_title', 255);
            $table->text('kbc_desc')->nullable();
            $table->string('kbc_type', 30)->default('task');
            $table->string('kbc_priority', 20)->default('medium');
            $table->string('kbc_assignee', 100)->nullable();
            $table->string('kbc_reporter', 100);
            $table->dateTime('kbc_start_date')->nullable();
            $table->dateTime('kbc_due_date')->nullable();
            $table->dateTime('kbc_completed_at')->nullable();
            $table->decimal('kbc_points', 6, 2)->nullable();
            $table->string('kbc_rank', 64);
            $table->string('kbc_status', 20)->default('active');
            $table->bigInteger('kbc_version')->default(1);
            $table->string('created_by', 100)->nullable();
            $table->string('updated_by', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['kbp_id', 'kbc_code']);
            $table->index(['kbp_id', 'kbs_id', 'kbc_rank']);
            $table->index(['kbp_id', 'kbc_assignee']);
            $table->index(['kbp_id', 'kbc_due_date']);
            $table->index(['kbp_id', 'kbc_status']);
            $table->index(['kbp_id', 'kbspr_id']);
            $table->index('kbc_parent_id');
            $table->foreign('kbp_id')->references('id')->on('kb_project_mstr');
            $table->foreign('kbs_id')->references('id')->on('kb_stage_mstr');
            $table->foreign('kbspr_id')->references('id')->on('kb_sprint_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('kb_card_mstr');
    }
};
