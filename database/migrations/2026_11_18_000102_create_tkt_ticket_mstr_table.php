<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('tkt_ticket_mstr', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('tktt_number', 30)->unique();
            $table->unsignedBigInteger('tktq_id')->nullable();
            $table->string('tktt_requester_type', 20)->default('internal_user');
            $table->string('tktt_requester', 100);
            $table->string('tktt_requester_email', 150)->nullable();
            $table->string('tktt_assignee', 100)->nullable();
            $table->string('tktt_status', 20)->default('new');
            $table->string('tktt_priority', 20)->default('medium');
            $table->string('tktt_category', 100)->nullable();
            $table->string('tktt_subject', 255);
            $table->text('tktt_description')->nullable();
            $table->string('tktt_channel', 20)->default('web');
            $table->dateTime('tktt_first_response_due_at')->nullable();
            $table->dateTime('tktt_resolution_due_at')->nullable();
            $table->dateTime('tktt_first_response_at')->nullable();
            $table->dateTime('tktt_resolved_at')->nullable();
            $table->dateTime('tktt_closed_at')->nullable();
            $table->unsignedInteger('tktt_reopened_count')->default(0);
            $table->unsignedBigInteger('tktt_version')->default(1);
            $table->string('created_by', 100)->nullable();
            $table->string('updated_by', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tktt_status', 'updated_at']);
            $table->index(['tktq_id', 'tktt_status']);
            $table->index('tktt_assignee');
            $table->index('tktt_requester');
            $table->foreign('tktq_id')->references('id')->on('tkt_queue_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('tkt_ticket_mstr');
    }
};
