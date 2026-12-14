<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A public link can show only the stories one person hasn't read: the owner, or on a team dashboard
 * the owner or admin who turned it on. Null shows every story.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dashboards', function (Blueprint $table) {
            $table->foreignId('public_unread_user_id')->nullable()->after('share_token')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('dashboards', function (Blueprint $table) {
            $table->dropConstrainedForeignId('public_unread_user_id');
        });
    }
};
