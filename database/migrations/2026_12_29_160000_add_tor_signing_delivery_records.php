<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tor_invitations', function (Blueprint $table) {
            $table->char('accepted_terms_version', 64)->nullable();
            $table->uuid('reminder_claim')->nullable();
            $table->timestamp('reminder_claimed_at')->nullable()->index();
        });
        Schema::create('tor_copy_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tor_invitation_id')->constrained()->cascadeOnDelete();
            $table->string('recipient');
            $table->string('copy_type', 20);
            $table->string('status', 16)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamps();
            $table->unique(['tor_invitation_id', 'recipient', 'copy_type']);
            $table->index(['status', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tor_copy_deliveries');
        Schema::table('tor_invitations', function (Blueprint $table) {
            $table->dropColumn(['accepted_terms_version', 'reminder_claim', 'reminder_claimed_at']);
        });
    }
};
