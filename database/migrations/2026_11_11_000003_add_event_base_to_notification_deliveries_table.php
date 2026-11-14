<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::connection('sqlsrv')->hasColumn('notification_deliveries', 'event_base')) {
            Schema::connection('sqlsrv')->table('notification_deliveries', function (Blueprint $table) {
                $table->string('event_base', 191)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('sqlsrv')->hasColumn('notification_deliveries', 'event_base')) {
            Schema::connection('sqlsrv')->table('notification_deliveries', function (Blueprint $table) {
                $table->dropIndex(['event_base']);
                $table->dropColumn('event_base');
            });
        }
    }
};
