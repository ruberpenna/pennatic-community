<?php

use App\Models\FeedSource;
use Illuminate\Support\Facades\Schedule;

// Run by Windows Task Scheduler every minute: php artisan schedule:run (see deploy\register-scheduler-task.ps1).

// Feed sources without a fetch interval: once a day at 08:00. The command skips sources already
// fetched today, so the later hourly runs only catch up on what 08:00 missed (e.g. DB server off) or
// failed to fetch (e.g. the feed's site timed out).
Schedule::command('news:fetch')->hourly()->between(FeedSource::DAILY_AT, '23:59')->withoutOverlapping();

// Feed sources with an interval (e.g. humor every 10 minutes, hot deals every hour): checked every
// 5 minutes, each runs when its interval has passed.
Schedule::command('news:fetch --frequent')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('posts:prune-images')->dailyAt('04:15');

// After the 04:30 backup, so the last dump still has the posts.
Schedule::command('posts:prune-feeds')->dailyAt('05:00')->withoutOverlapping();

// Known vulnerabilities and PHP updates, mailed to the operator only when there is something to do.
Schedule::command('security:check')->weeklyOn(1, '09:10');
