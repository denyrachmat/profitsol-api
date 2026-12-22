<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The legacy production portal_app_mstr carried three columns that are
 * missing from a fresh install (the create migration and its follow-ups
 * never declared them): am_is_shared, am_local_form and am_app_url_sec.
 * PortalApp already lists am_is_shared / am_local_form in $fillable, so
 * they must exist for a seeded install to behave like the old server.
 */
return new class extends Migration
{
    public function up()
    {
        $columns = collect(Schema::getColumns('portal_app_mstr'))->keyBy('name');

        Schema::table('portal_app_mstr', function (Blueprint $table) use ($columns) {
            if (!$columns->has('am_is_shared')) {
                $table->tinyInteger('am_is_shared')->nullable();
            }
            if (!$columns->has('am_local_form')) {
                $table->tinyInteger('am_local_form')->nullable();
            }
            if (!$columns->has('am_app_url_sec')) {
                $table->string('am_app_url_sec')->nullable();
            }
        });
    }

    public function down()
    {
        $columns = collect(Schema::getColumns('portal_app_mstr'))->keyBy('name');

        Schema::table('portal_app_mstr', function (Blueprint $table) use ($columns) {
            foreach (['am_is_shared', 'am_local_form', 'am_app_url_sec'] as $name) {
                if ($columns->has($name)) {
                    $table->dropColumn($name);
                }
            }
        });
    }
};
