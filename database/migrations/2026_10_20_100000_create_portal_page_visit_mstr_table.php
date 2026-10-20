<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv')->create('portal_page_visit_mstr', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cfmt_id')->nullable()->comment('cms_form_mstr_title id of the viewed page/post');
            $table->string('ppv_slug')->nullable()->comment('Slug (or id) used in the visited URL');
            $table->string('ppv_title')->nullable()->comment('Page/post title snapshot at visit time');
            $table->string('ppv_username')->nullable()->comment('Logged-in visitor username, null for guests');
            $table->string('ppv_source', 30)->default('direct')->comment('email | teams | notification | direct');
            $table->string('ppv_ip', 64)->nullable();
            $table->string('ppv_user_agent', 512)->nullable();
            $table->string('ppv_referer', 512)->nullable();
            $table->dateTime('ppv_visited_at');
            $table->timestamps();

            $table->index('cfmt_id');
            $table->index('ppv_username');
            $table->index('ppv_source');
            $table->index('ppv_visited_at');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('portal_page_visit_mstr');
    }
};
