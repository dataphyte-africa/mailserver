<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', fn (Blueprint $table) => $table->string('default_from_email')->nullable());

        // Preserve the two existing publisher/domain assignments verified before rollout.
        foreach (['insight_newsletters' => 'dataphyte.com', 'foundation_newsletters' => 'dataphyte.org'] as $collection => $domain) {
            DB::table('organisations')->where('slug', config("newsletter.collections.$collection.organisation_slug"))
                ->where('primary_collection_handle', $collection)->where('source_domain', $domain)
                ->where('newsletter_domain', 'nl.'.$domain)->where('newsletter_domain_status', 'verified')
                ->whereNotNull('newsletter_domain_verified_at')->whereNull('default_mail_domain')
                ->update(['default_mail_domain' => $domain]);
        }
    }

    public function down(): void
    {
        Schema::table('organisations', fn (Blueprint $table) => $table->dropColumn('default_from_email'));
    }
};
