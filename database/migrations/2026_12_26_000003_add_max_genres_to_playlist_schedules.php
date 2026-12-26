<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('playlist_schedules', function (Blueprint $table) {
            $table->unsignedTinyInteger('max_genres')->default(3);
        });
    }

    public function down(): void
    {
        Schema::table('playlist_schedules', function (Blueprint $table) {
            $table->dropColumn('max_genres');
        });
    }
};
