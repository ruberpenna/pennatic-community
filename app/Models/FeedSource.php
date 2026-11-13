<?php

namespace App\Models;

use Database\Factories\FeedSourceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
        'url',
        'format',
        'is_active',
        'max_items',
        'fetch_interval_hours',
        'shop_link_parser',
    ];

    /** Choices for fetch_interval_hours; null means once a day at DAILY_AT. */
    public const INTERVALS = [1, 2, 3, 6, 12];

    /** When daily sources are fetched; later hourly runs catch up on any that were missed. */
    public const DAILY_AT = '08:00';

    /**
     * @param  Builder<FeedSource>  $query
     */
    public function scopeDaily(Builder $query): void
    {
        $query->where('is_active', true)->whereNull('fetch_interval_hours');
    }

    /**
     * @param  Builder<FeedSource>  $query
     */
    public function scopeFrequent(Builder $query): void
    {
        $query->where('is_active', true)->whereNotNull('fetch_interval_hours');
    }

    /**
     * Sources not fetched since today's DAILY_AT, e.g. because the DB server was down at that time.
     *
     * @param  Builder<FeedSource>  $query
     */
    public function scopeNotFetchedToday(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('last_fetched_at')
            ->orWhere('last_fetched_at', '<', today()->setTimeFromTimeString(self::DAILY_AT)));
    }

    /**
     * Whether a frequent source's interval has passed. A few minutes of slack keeps an hourly
     * source from being skipped when the previous run finished slightly after the hour.
     */
    public function isDue(): bool
    {
        return $this->last_fetched_at === null
            || $this->last_fetched_at->lte(now()->subHours($this->fetch_interval_hours ?? 24)->addMinutes(5));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'max_items' => 'integer',
            'fetch_interval_hours' => 'integer',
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
