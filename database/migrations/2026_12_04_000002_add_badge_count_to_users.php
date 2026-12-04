<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the browser tab and the installed app's icon count: "all" unread, "important" (highlighted or
        // watchlist) or "off".
        Schema::table('users', function (Blueprint $table) {
            $table->string('badge_count', 20)->default('all');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('badge_count');
        });
    }
};
