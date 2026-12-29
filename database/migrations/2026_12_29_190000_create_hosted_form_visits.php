<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosted_form_visits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('product_form_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('organisation_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->timestamp('viewed_at')->index();
            $table->boolean('started')->default(false);
            $table->boolean('submitted')->default(false);
            $table->boolean('consent_selected')->nullable();
            $table->index(['product_form_id', 'viewed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosted_form_visits');
    }
};
