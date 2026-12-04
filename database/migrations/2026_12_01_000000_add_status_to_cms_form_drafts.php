<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_cms')->table('cms_form_drafts', function (Blueprint $table) {
            // null/draft = editable; pending_approval = locked; rejected = editable again with reason
            $table->string('cfd_status', 30)->nullable();
            $table->string('cfd_submission_key', 50)->nullable();
            $table->integer('cfd_cfaud_batch')->nullable();
            $table->longText('cfd_reject_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_cms')->table('cms_form_drafts', function (Blueprint $table) {
            $table->dropColumn([
                'cfd_status',
                'cfd_submission_key',
                'cfd_cfaud_batch',
                'cfd_reject_reason',
            ]);
        });
    }
};
