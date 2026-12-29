<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_product_grants', fn (Blueprint $table) => $table->unsignedBigInteger('authorizing_invitation_id')->nullable());
        Schema::table('campaigns', function (Blueprint $table) {
            // Retain the marker if the grant disappears, so workers can deny delivery.
            $table->json('team_delivery')->nullable();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('campaigns')->whereNotNull('team_delivery')->exists()) {
            throw new RuntimeException('Campaign delivery records still depend on the editor grant column.');
        }
        Schema::table('team_product_grants', fn (Blueprint $table) => $table->dropColumn('authorizing_invitation_id'));
        Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn('team_delivery'));
    }
};
