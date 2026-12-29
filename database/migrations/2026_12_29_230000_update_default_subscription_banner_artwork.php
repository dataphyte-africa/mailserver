<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('organisations')->where('subscribe_banner_image', 'assets/newsletter/data-dive-subscribe.jpg')
            ->update(['subscribe_banner_image' => 'assets/newsletter/insight-subscription.jpg']);
    }

    public function down(): void
    {
        DB::table('organisations')->where('subscribe_banner_image', 'assets/newsletter/insight-subscription.jpg')
            ->update(['subscribe_banner_image' => 'assets/newsletter/data-dive-subscribe.jpg']);
    }
};
