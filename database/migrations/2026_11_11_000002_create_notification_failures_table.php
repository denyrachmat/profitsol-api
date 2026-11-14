<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv')->create('notification_failures', function (Blueprint $table) {
            $table->id();
            $table->string('idempotency_base', 191);
            $table->string('recipient', 191);
            $table->string('job_uuid', 64)->nullable();
            $table->longText('payload')->nullable();
            $table->longText('error')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('resubmitted_at')->nullable();
            $table->timestamps();

            $table->unique(['idempotency_base', 'recipient'], 'notification_failures_event_recipient_unique');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('notification_failures');
    }
};
