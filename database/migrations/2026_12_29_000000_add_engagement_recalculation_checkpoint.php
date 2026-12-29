<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisation_engagement_settings', fn (Blueprint $table) => $table->json('checkpoint')->nullable());
    }

    public function down(): void
    {
        Schema::table('organisation_engagement_settings', fn (Blueprint $table) => $table->dropColumn('checkpoint'));
    }
};
