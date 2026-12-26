<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('playlist_schedules', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('enabled')->default(false);
            $table->string('library');
            $table->unsignedSmallInteger('track_limit');
            $table->string('sonic_distance');
            $table->json('hours');
            $table->unsignedSmallInteger('max_playlists');
            $table->string('last_slot')->nullable();
            $table->boolean('pending')->default(false);
            $table->text('status')->nullable();
            $table->timestamps();
        });

        Schema::create('scheduled_playlists', function (Blueprint $table) {
            $table->id();
            $table->string('plex_id')->unique();
            $table->string('guid');
            $table->string('title');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_playlists');
        Schema::dropIfExists('playlist_schedules');
    }
};
