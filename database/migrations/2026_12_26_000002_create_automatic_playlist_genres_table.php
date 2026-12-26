<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automatic_playlist_genres', function (Blueprint $table) {
            $table->id();
            $table->text('genre');
            $table->string('playlist_title', 150);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automatic_playlist_genres');
    }
};
