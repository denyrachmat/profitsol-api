<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->table('tkt_ticket_mstr', function (Blueprint $table) {
            $table->string('tktt_due_source', 20)->default('sla');
            $table->unsignedBigInteger('tktt_approval_amsm_id')->nullable();
            $table->string('tktt_approval_token', 100)->nullable();
            $table->string('tktt_approval_status', 20)->nullable();
            $table->string('tktt_source', 20)->default('web');
            $table->string('tktt_source_ref', 100)->nullable();

            $table->index('tktt_approval_amsm_id');
            $table->index('tktt_source_ref');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->table('tkt_ticket_mstr', function (Blueprint $table) {
            $table->dropIndex(['tktt_approval_amsm_id']);
            $table->dropIndex(['tktt_source_ref']);
            $table->dropColumn([
                'tktt_due_source',
                'tktt_approval_amsm_id',
                'tktt_approval_token',
                'tktt_approval_status',
                'tktt_source',
                'tktt_source_ref',
            ]);
        });
    }
};
