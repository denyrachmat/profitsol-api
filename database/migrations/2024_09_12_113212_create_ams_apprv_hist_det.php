<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::connection('sqlsrv_ams')->hasTable('ams_apprv_hist_det')) {
            return;
        }

        Schema::connection('sqlsrv_ams')->create('ams_apprv_hist_det', function (Blueprint $table) {
            $table->id();
            $table->string('p_u_username');
            $table->integer('amsm_id');
            $table->integer('amsmd_id');
            $table->string('amstd_token'); //Token flow
            $table->string('amshd_token'); //Token Hist
            $table->string('amshd_username_apprv');
            $table->string('amshd_stat');
            $table->text('amshd_remarks')->nullable();
            $table->text('amshd_paramstore')->nullable();
            $table->datetime('readed_at')->nullable();
            $table->datetime('deleted_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('sqlsrv_ams')->dropIfExists('ams_apprv_hist_det');
    }
};
