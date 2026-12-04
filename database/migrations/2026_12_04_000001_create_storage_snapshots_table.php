<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row a day: how big the database is, for the growth chart under Administration → Health.
        Schema::create('storage_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->unsignedBigInteger('database_bytes')->nullable(); // null when the database can't report its size
            $table->unsignedInteger('entries');
            $table->unsignedInteger('entry_states');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_snapshots');
    }
};
