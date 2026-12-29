<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Statamic\Eloquent\Database\BaseMigration;

return new class extends BaseMigration
{
    public function up(): void
    {
        Schema::table($this->prefix('entries'), function (Blueprint $table) {
            $table->string('blueprint', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        $entries = $this->prefix('entries');
        if (DB::table($entries)->whereRaw('CHAR_LENGTH(blueprint) > 30')->exists()) {
            throw new RuntimeException('Existing issue blueprint handles exceed the former 30-character limit.');
        }

        Schema::table($entries, function (Blueprint $table) {
            $table->string('blueprint', 30)->nullable()->change();
        });
    }
};
