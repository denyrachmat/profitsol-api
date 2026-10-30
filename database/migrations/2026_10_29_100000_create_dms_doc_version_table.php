<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-document version history. The current file stays in dms_doc_mstr; the
     * older revisions live under {folder}/__versions/{ddm_id}/ on the same disk.
     */
    public function up(): void
    {
        if (Schema::connection('sqlsrv_dms')->hasTable('dms_doc_version')) {
            return;
        }

        Schema::connection('sqlsrv_dms')->create('dms_doc_version', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('ddm_id')->index();
            $table->unsignedInteger('ddmv_no');
            $table->string('ddmv_doc_name', 255)->nullable();
            $table->string('ddmv_doc_real_name', 255)->nullable();
            $table->bigInteger('ddmv_doc_size')->nullable();
            $table->string('ddmv_note', 500)->nullable();
            $table->string('p_u_username', 150)->nullable();
            $table->timestamps();

            $table->unique(['ddm_id', 'ddmv_no']);
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_dms')->dropIfExists('dms_doc_version');
    }
};
