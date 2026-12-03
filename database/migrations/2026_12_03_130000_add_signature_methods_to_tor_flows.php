<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tor_flows', function (Blueprint $table) {
            $table->json('signature_methods')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tor_flows', function (Blueprint $table) {
            $table->dropColumn('signature_methods');
        });
    }
};
