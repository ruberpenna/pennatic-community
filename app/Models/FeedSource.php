<?php

namespace App\Models;

use Database\Factories\FeedSourceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class FeedSource extends Model
{
    /** @use HasFactory<FeedSourceFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'board_id',
        'name',
        'subject',
        'categories',
        'blocked_words',
        'url',
        'format',
        'is_active',
        'max_items',
        'fetch_interval_minutes',
        'keep_days',
        'shop_link_parser',
    ];

    /** Choices for fetch_interval_minutes; null means once a day at DAILY_AT. */
    public const INTERVALS = [10, 30, 60, 120, 180, 360, 720];

    /** When daily sources are fetched; later hourly runs catch up on any that were missed or failed. */
    public const DAILY_AT = '08:00';

    /**
     * @param  Builder<FeedSource>  $query
     */
    public function scopeDaily(Builder $query): void
    {
        $query->where('is_active', true)->whereNull('fetch_interval_minutes');
    }

    /**
     * @param  Builder<FeedSource>  $query
     */
    public function scopeFrequent(Builder $query): void
    {
        $query->where('is_active', true)->whereNotNull('fetch_interval_minutes');
    }

    /**
     * Sources not fetched since today's DAILY_AT, e.g. because the DB server was down at that time,
     * and those whose last fetch failed.
     *
     * @param  Builder<FeedSource>  $query
     */
    public function scopeNotFetchedToday(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('last_fetched_at')
            ->orWhere('last_fetched_at', '<', today()->setTimeFromTimeString(self::DAILY_AT))
            ->orWhereNotNull('last_error'));
    }

    /**
     * Whether a frequent source's interval has passed. The frequent run ticks every 5 minutes; two
     * minutes of slack keeps a source from slipping a tick when the previous run finished a bit late.
     */
    public function isDue(): bool
    {
        return $this->last_fetched_at === null
            || $this->last_fetched_at->lte(now()->subMinutes(($this->fetch_interval_minutes ?? 1440) - 2));
    }

    /**
     * Feed categories to keep; empty keeps every item.
     *
     * @return list<string>
     */
    public function categoryList(): array
    {
        return self::splitList($this->categories);
    }

    /**
     * Whether a title contains one of the blocked words (part of a word counts, case is ignored).
     */
    public function blocksTitle(string $title): bool
    {
        return Str::contains($title, self::splitList($this->blocked_words), ignoreCase: true);
    }

    /**
     * @return list<string>
     */
    private static function splitList(?string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $list)), fn (string $word) => $word !== ''));
    }

    public static function intervalLabel(?int $minutes): string
    {
        return match (true) {
            $minutes === null => __('Daily at 08:00'),
            $minutes < 60 => __('Every :minutes minutes', ['minutes' => $minutes]),
            default => __('Every :hours hour(s)', ['hours' => intdiv($minutes, 60)]),
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'max_items' => 'integer',
            'fetch_interval_minutes' => 'integer',
            'keep_days' => 'integer',
            'last_fetched_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Board, $this>
     */
    public function board(): BelongsTo
    {
        return $this->belongsTo(Board::class);
    }

    /**
     * @return HasMany<FeedItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(FeedItem::class);
    }
}
