<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::connection('sqlsrv_ams')->table('ams_api_keys', function (Blueprint $table) {
            // Encrypted copy of the raw key so internal callers (e.g. Ticketing)
            // can reuse a per-approval key without a manual .env entry. The
            // hash stays the source of truth for authenticating incoming calls.
            $table->text('ak_key_encrypted')->nullable()->after('ak_key_hash');
        });
    }

    public function down()
    {
        Schema::connection('sqlsrv_ams')->table('ams_api_keys', function (Blueprint $table) {
            $table->dropColumn('ak_key_encrypted');
        });
    }
};
