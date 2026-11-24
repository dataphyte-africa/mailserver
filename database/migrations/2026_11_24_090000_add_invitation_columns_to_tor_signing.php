<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tor_flows', function (Blueprint $table): void {
            $table->json('invitation_columns')->nullable()->after('signer_fields');
        });

        Schema::table('tor_invitations', function (Blueprint $table): void {
            $table->json('invitation_values')->nullable()->after('signer_field_values');
        });
    }

    public function down(): void
    {
        Schema::table('tor_invitations', function (Blueprint $table): void {
            $table->dropColumn('invitation_values');
        });

        Schema::table('tor_flows', function (Blueprint $table): void {
            $table->dropColumn('invitation_columns');
        });
    }
};
