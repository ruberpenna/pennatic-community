<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('feed_sources', function (Blueprint $table) {
            // Comma-separated; items whose title contains any of these are not posted.
            $table->string('blocked_words', 1000)->nullable()->after('categories');
        });
    }

    public function down(): void
    {
        Schema::table('feed_sources', function (Blueprint $table) {
            $table->dropColumn('blocked_words');
        });
    }
};
