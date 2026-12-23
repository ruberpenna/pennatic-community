<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('feed_sources', function (Blueprint $table) {
            // Posts from this source older than this are deleted by posts:prune-feeds; null keeps them forever.
            $table->unsignedSmallInteger('keep_days')->nullable()->after('fetch_interval_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('feed_sources', function (Blueprint $table) {
            $table->dropColumn('keep_days');
        });
    }
};
