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
            $table->foreignId('primary_signup_form_id')->nullable()->constrained('product_forms')->nullOnDelete();
        });

        $soleForms = DB::table('product_forms')->where('form_scope', 'organisation')
            ->whereNull('product_id')->where('mode', 'subscription')->where('status', 'published')
            ->groupBy('organisation_id')->havingRaw('COUNT(*) = 1')
            ->selectRaw('organisation_id, MIN(id) as form_id')->get();

        foreach ($soleForms as $row) {
            DB::table('organisations')->where('id', $row->organisation_id)->update(['primary_signup_form_id' => $row->form_id]);
        }
    }

    public function down(): void
    {
        Schema::table('organisations', fn (Blueprint $table) => $table->dropConstrainedForeignId('primary_signup_form_id'));
    }
};
