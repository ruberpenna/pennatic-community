<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fetch intervals move from hours to minutes (for near-real-time sources), and sources can keep
     * only items in certain feed categories.
     */
    public function up(): void
    {
        Schema::table('feed_sources', function (Blueprint $table) {
            $table->unsignedSmallInteger('fetch_interval_minutes')->nullable()->after('max_items');
            // Comma-separated feed <category> names to keep, e.g. "유머, 자작유머"; null keeps everything.
            $table->string('categories', 200)->nullable()->after('subject');
        });

        DB::table('feed_sources')->whereNotNull('fetch_interval_hours')
            ->update(['fetch_interval_minutes' => DB::raw('fetch_interval_hours * 60')]);

        Schema::table('feed_sources', function (Blueprint $table) {
            $table->dropColumn('fetch_interval_hours');
        });
    }

    public function down(): void
    {
        Schema::table('feed_sources', function (Blueprint $table) {
            $table->unsignedTinyInteger('fetch_interval_hours')->nullable()->after('max_items');
        });

        DB::table('feed_sources')->whereNotNull('fetch_interval_minutes')->get(['id', 'fetch_interval_minutes'])
            ->each(fn ($row) => DB::table('feed_sources')->where('id', $row->id)
                ->update(['fetch_interval_hours' => max(1, intdiv($row->fetch_interval_minutes, 60))]));

        Schema::table('feed_sources', function (Blueprint $table) {
            $table->dropColumn(['fetch_interval_minutes', 'categories']);
        });
    }
};
