<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->string('subscribe_banner_image')->nullable();
            $table->string('subscribe_banner_link', 2048)->nullable();
        });

        DB::table('organisations')->where('slug', 'insight-newsletters')
            ->where('primary_collection_handle', 'insight_newsletters')
            ->update([
                'subscribe_banner_image' => 'assets/newsletter/data-dive-subscribe.jpg',
                'subscribe_banner_link' => 'https://nl.dataphyte.com/forms/insight-subscribe',
            ]);
    }

    public function down(): void
    {
        Schema::table('organisations', fn (Blueprint $table) => $table->dropColumn(['subscribe_banner_image', 'subscribe_banner_link']));
    }
};
