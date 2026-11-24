<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tor_flows', function (Blueprint $table): void {
            $table->boolean('collect_signer_location')->default(false)->after('signing_deadline');
            $table->boolean('require_signer_location')->default(false)->after('collect_signer_location');
        });

        Schema::table('tor_invitations', function (Blueprint $table): void {
            $table->decimal('latitude', 10, 7)->nullable()->after('ip_address');
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            $table->decimal('location_accuracy', 10, 2)->nullable()->after('longitude');
            $table->timestamp('location_captured_at')->nullable()->after('location_accuracy');
        });
    }

    public function down(): void
    {
        Schema::table('tor_flows', function (Blueprint $table): void {
            $table->dropColumn(['collect_signer_location', 'require_signer_location']);
        });

        Schema::table('tor_invitations', function (Blueprint $table): void {
            $table->dropColumn(['latitude', 'longitude', 'location_accuracy', 'location_captured_at']);
        });
    }
};
