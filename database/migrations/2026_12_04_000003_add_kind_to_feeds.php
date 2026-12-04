<?php

use App\Services\Feeds\AdvisoryCatalog;
use App\Support\UrlNormalizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "advisory" for security advisory feeds (vendors, CERTs): kept out of story groups and Top stories,
        // listed apart on CVE pages. Everything else is "news".
        Schema::table('feeds', function (Blueprint $table) {
            $table->string('kind', 20)->default('news')->index();
        });

        // Feeds people already follow that are in the advisory list.
        $hashes = AdvisoryCatalog::all()->map(fn (array $feed) => UrlNormalizer::hash($feed['url']))->all();
        DB::table('feeds')->whereIn('url_hash', $hashes)->update(['kind' => 'advisory']);
    }

    public function down(): void
    {
        Schema::table('feeds', function (Blueprint $table) {
            $table->dropIndex(['kind']);
            $table->dropColumn('kind');
        });
    }
};
