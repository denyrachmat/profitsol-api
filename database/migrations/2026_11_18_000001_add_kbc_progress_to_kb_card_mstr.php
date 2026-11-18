<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->table('kb_card_mstr', function (Blueprint $table) {
            $table->unsignedTinyInteger('kbc_progress')->nullable()->after('kbc_completed_at');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->table('kb_card_mstr', function (Blueprint $table) {
            $table->dropColumn('kbc_progress');
        });
    }
};
