<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The legacy production portal_gencode_mstr stored pgm_value/pgm_value2/
 * pgm_value3 as text and pgm_desc3 as tinytext. The fresh-install create
 * migration declared them varchar(255); the PortalEssentialSeeder copies
 * FORMS_SETUP rows whose pgm_value2 holds JSON well past 255 chars.
 */
return new class extends Migration
{
    private array $textColumns = ['pgm_value', 'pgm_value2', 'pgm_value3'];

    public function up()
    {
        $columns = collect(Schema::getColumns('portal_gencode_mstr'))->keyBy('name');

        Schema::table('portal_gencode_mstr', function (Blueprint $table) use ($columns) {
            foreach ($this->textColumns as $name) {
                if ($columns->has($name) && !$this->isText($columns[$name])) {
                    $table->text($name)->nullable()->change();
                }
            }
            if ($columns->has('pgm_desc3') && !$this->isText($columns['pgm_desc3'])) {
                $table->text('pgm_desc3')->nullable()->change();
            }
        });
    }

    public function down()
    {
        $columns = collect(Schema::getColumns('portal_gencode_mstr'))->keyBy('name');

        Schema::table('portal_gencode_mstr', function (Blueprint $table) use ($columns) {
            foreach ($this->textColumns as $name) {
                if ($columns->has($name)) {
                    $table->string($name)->nullable()->change();
                }
            }
            if ($columns->has('pgm_desc3')) {
                $table->string('pgm_desc3')->nullable()->change();
            }
        });
    }

    private function isText(array $column): bool
    {
        return in_array(strtolower($column['type_name'] ?? ''), ['text', 'tinytext', 'mediumtext', 'longtext', 'blob'], true)
            || in_array(strtolower($column['type'] ?? ''), ['text', 'tinytext', 'mediumtext', 'longtext'], true);
    }
};
