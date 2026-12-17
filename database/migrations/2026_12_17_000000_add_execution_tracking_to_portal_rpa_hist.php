<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('portal_rpa_hist')) {
            return;
        }

        $columns = [
            'prh_attempts' => fn (Blueprint $table) => $table->unsignedInteger('prh_attempts')->default(0),
            'prh_started_at' => fn (Blueprint $table) => $table->timestamp('prh_started_at')->nullable(),
            'prh_finished_at' => fn (Blueprint $table) => $table->timestamp('prh_finished_at')->nullable(),
            'prh_response' => fn (Blueprint $table) => $table->longText('prh_response')->nullable(),
            'prh_error' => fn (Blueprint $table) => $table->text('prh_error')->nullable(),
            'prh_run_id' => fn (Blueprint $table) => $table->string('prh_run_id')->nullable(),
        ];

        $missing = array_filter(
            $columns,
            fn ($callback, $column) => !Schema::hasColumn('portal_rpa_hist', $column),
            ARRAY_FILTER_USE_BOTH
        );

        if ($missing !== []) {
            Schema::table('portal_rpa_hist', function (Blueprint $table) use ($missing) {
                foreach ($missing as $callback) {
                    $callback($table);
                }
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('portal_rpa_hist')) {
            return;
        }

        $columns = ['prh_attempts', 'prh_started_at', 'prh_finished_at', 'prh_response', 'prh_error', 'prh_run_id'];
        $existing = array_values(array_filter(
            $columns,
            fn ($column) => Schema::hasColumn('portal_rpa_hist', $column)
        ));

        if ($existing !== []) {
            Schema::table('portal_rpa_hist', function (Blueprint $table) use ($existing) {
                $table->dropColumn($existing);
            });
        }
    }
};
