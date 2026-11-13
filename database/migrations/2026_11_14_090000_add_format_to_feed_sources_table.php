<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('feed_sources', function (Blueprint $table) {
            // 'rss' for RSS/Atom, otherwise a key of App\Support\ApiFeeds::FORMATS (JSON APIs).
            $table->string('format', 30)->default('rss')->after('url');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('feed_sources', function (Blueprint $table) {
            $table->dropColumn('format');
        });
    }
};
