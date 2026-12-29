<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inviter_id')->constrained('users')->cascadeOnDelete();
            $table->string('email');
            $table->string('role');
            $table->char('token_hash', 64)->unique();
            $table->string('status');
            $table->timestamp('expires_at');
            $table->index(['organisation_id', 'email']);
        });

        Schema::create('team_product_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->boolean('active');
            $table->unique(['organisation_id', 'product_id', 'user_id']);
        });

        Schema::create('team_access_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('correlation_id');
            $table->unsignedBigInteger('organisation_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('actor');
            $table->string('target');
            $table->string('action');
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_access_events');
        Schema::dropIfExists('team_product_grants');
        Schema::dropIfExists('team_invitations');
    }
};
