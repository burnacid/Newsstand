<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cves', function (Blueprint $table) {
            // FIRST's EPSS: the chance (0–1) the CVE is exploited in the next 30 days, and how it ranks among all CVEs.
            $table->decimal('epss_score', 6, 5)->nullable()->index();
            $table->decimal('epss_percentile', 6, 5)->nullable();
            $table->date('epss_date')->nullable();
            $table->timestamp('epss_checked_at')->nullable();
            // When Newsstand first saw a CVSS score from NVD (for the CVE timeline).
            $table->timestamp('scored_at')->nullable();
        });

        Schema::table('watchlist_items', function (Blueprint $table) {
            // Exact NVD products ("vendor:product" in CPE form), matched in place of the name for NVD's product data.
            $table->json('cpes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('watchlist_items', function (Blueprint $table) {
            $table->dropColumn('cpes');
        });

        Schema::table('cves', function (Blueprint $table) {
            $table->dropIndex(['epss_score']);
            $table->dropColumn(['epss_score', 'epss_percentile', 'epss_date', 'epss_checked_at', 'scored_at']);
        });
    }
};
