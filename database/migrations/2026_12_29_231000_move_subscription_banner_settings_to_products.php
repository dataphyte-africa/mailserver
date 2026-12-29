<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('subscribe_banner_image')->nullable();
            $table->string('subscribe_banner_link', 2048)->nullable();
        });

        foreach (DB::table('organisations')->whereNotNull('subscribe_banner_image')
            ->orWhereNotNull('subscribe_banner_link')->get() as $organisation) {
            DB::table('products')->where('organisation_id', $organisation->id)->update([
                'subscribe_banner_image' => $organisation->subscribe_banner_image,
                'subscribe_banner_link' => $organisation->subscribe_banner_link,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['subscribe_banner_image', 'subscribe_banner_link']));
    }
};
