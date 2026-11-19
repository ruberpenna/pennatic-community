<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Feed sources that are JSON APIs instead of RSS/Atom. Each format turns one API response into
 * items shaped like FeedReader's, plus 'html' for the post body (lists of games or rates).
 *
 * Only public endpoints that need no key and are not blocked by robots.txt are listed.
 * External images are never used: posts may only show images stored on this site.
 */
class ApiFeeds
{
    /**
     * @var array<string, array{label: string, url: string}>
     */
    public const FORMATS = [
        'epic_free_games' => [
            'label' => 'Epic Games free games',
            'url' => 'https://store-site-backend-static.ak.epicgames.com/freeGamesPromotions?locale=ko&country=KR&allowCountries=KR',
        ],
        'steam_specials' => [
            'label' => 'Steam specials',
            'url' => 'https://store.steampowered.com/api/featuredcategories?cc=kr&l=koreana',
        ],
        // European Central Bank reference rates via Frankfurter, published on business days.
        'exchange_rates' => [
            'label' => 'Exchange rates (ECB)',
            'url' => 'https://api.frankfurter.dev/v1/',
        ],
        // YouTube Data API v3 (needs YOUTUBE_API_KEY); the address is the channel page with its UC... id.
        // The channel RSS (/feeds/videos.xml) is not used: YouTube's robots.txt disallows it.
        'youtube_channel' => [
            'label' => 'YouTube channel',
            'url' => 'https://www.youtube.com/channel/',
        ],
    ];

    /** Currencies shown in the exchange-rate post, with the amount quoted (100 yen, as Korean banks do). */
    public const CURRENCIES = ['USD' => 1, 'JPY' => 100, 'EUR' => 1, 'CNY' => 1, 'GBP' => 1];

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::FORMATS)->map(fn (array $format) => __($format['label']))->all();
    }

    public static function defaultUrl(string $format): ?string
    {
        return self::FORMATS[$format]['url'] ?? null;
    }

    /**
     * @return list<array{guid: string, title: string, link: string, summary: string, html: string}>
     */
    public static function items(string $format, string $url): array
    {
        return match ($format) {
            'epic_free_games' => self::epicFreeGames(self::get($url)),
            'steam_specials' => self::steamSpecials(self::get($url)),
            'exchange_rates' => self::exchangeRates($url),
            'youtube_channel' => self::youtubeChannel($url),
            default => throw new \InvalidArgumentException("Unknown feed format: {$format}"),
        };
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<mixed>
     */
    private static function get(string $url, array $headers = []): array
    {
        return Http::timeout(20)
            ->withUserAgent('PennaNewsBot/1.0 (+'.config('app.url').')')
            ->withHeaders($headers)
            ->get($url)
            ->throw()
            ->json() ?? throw new \RuntimeException('Not a JSON response.');
    }

    /**
     * One post per game while it is free (100% off); the promotion's start keeps re-runs apart.
     *
     * @param  array<mixed>  $data
     * @return list<array{guid: string, title: string, link: string, summary: string, html: string}>
     */
    public static function epicFreeGames(array $data): array
    {
        $items = [];

        foreach ($data['data']['Catalog']['searchStore']['elements'] ?? [] as $game) {
            $offer = collect($game['promotions']['promotionalOffers'][0]['promotionalOffers'] ?? [])
                ->first(fn (array $offer) => ($offer['discountSetting']['discountPercentage'] ?? null) === 0);
            $slug = $game['offerMappings'][0]['pageSlug'] ?? $game['catalogNs']['mappings'][0]['pageSlug'] ?? $game['productSlug'] ?? null;

            if (! $offer || ! $slug) {
                continue;
            }

            $until = Carbon::parse($offer['endDate'])->timezone(config('app.timezone'));
            // Prices are in minor units (KRW has none, but follow the response's currency info).
            $original = intdiv((int) ($game['price']['totalPrice']['originalPrice'] ?? 0), 10 ** (int) ($game['price']['totalPrice']['currencyInfo']['decimals'] ?? 0));
            $title = trim($game['title']);
            $link = 'https://store.epicgames.com/ko/p/'.rawurlencode(str_replace('/home', '', $slug));

            $items[] = [
                'guid' => 'epic:'.$game['id'].':'.$offer['startDate'],
                'title' => __(':game free until :date', ['game' => $title, 'date' => $until->format('n/j')]),
                'link' => $link,
                'summary' => '',
                'html' => '<ul>'
                    .'<li>'.e(__('Free until :date', ['date' => $until->format('Y-m-d H:i')])).'</li>'
                    .($original > 0 ? '<li>'.e(__('Regular price :price won', ['price' => number_format($original)])).'</li>' : '')
                    .'</ul><div><br></div>',
            ];
        }

        return $items;
    }

    /**
     * A single daily post listing Steam's featured specials; posted again only when the list changes.
     *
     * @param  array<mixed>  $data
     * @return list<array{guid: string, title: string, link: string, summary: string, html: string}>
     */
    public static function steamSpecials(array $data): array
    {
        $games = collect($data['specials']['items'] ?? [])
            ->filter(fn (array $game) => isset($game['id'], $game['name']) && ($game['discount_percent'] ?? 0) > 0)
            ->values();

        if ($games->isEmpty()) {
            return [];
        }

        // Prices are in hundredths of the currency (KRW × 100).
        $list = $games->map(fn (array $game) => '<li><a href="https://store.steampowered.com/app/'.(int) $game['id'].'/">'.e($game['name']).'</a> '
            .e(__(':percent% off · :final won (was :original won)', [
                'percent' => $game['discount_percent'],
                'final' => number_format(intdiv((int) $game['final_price'], 100)),
                'original' => number_format(intdiv((int) $game['original_price'], 100)),
            ]))
            .(isset($game['discount_expiration']) ? ' · '.e(__('until :date', ['date' => Carbon::createFromTimestamp($game['discount_expiration'], config('app.timezone'))->format('n/j')])) : '')
            .'</li>')->implode('');

        return [[
            'guid' => 'steam-specials:'.$games->pluck('id')->sort()->implode(','),
            'title' => __('Steam specials :date (:count games)', ['date' => now()->format('n/j'), 'count' => $games->count()]),
            'link' => 'https://store.steampowered.com/specials',
            'summary' => '',
            'html' => '<ul>'.$list.'</ul><div><br></div>',
        ]];
    }

    /**
     * Won per unit of each currency on the latest business day, with the change from the day before.
     *
     * @return list<array{guid: string, title: string, link: string, summary: string, html: string}>
     */
    public static function exchangeRates(string $baseUrl): array
    {
        // A week back always covers the previous business day, even over long holidays.
        $series = self::get(rtrim($baseUrl, '/').'/'.now()->subDays(7)->toDateString().'..?'.http_build_query([
            'base' => 'KRW',
            'symbols' => implode(',', array_keys(self::CURRENCIES)),
        ]));

        return self::exchangeRatesFrom($series);
    }

    /**
     * @param  array<mixed>  $series  Frankfurter time series with base KRW
     * @return list<array{guid: string, title: string, link: string, summary: string, html: string}>
     */
    public static function exchangeRatesFrom(array $series): array
    {
        $days = $series['rates'] ?? [];
        ksort($days);

        if ($days === []) {
            return [];
        }

        $date = array_key_last($days);
        $today = $days[$date];
        $yesterday = count($days) > 1 ? array_values($days)[count($days) - 2] : null;
        $won = fn (array $rates, string $currency, int $amount) => isset($rates[$currency]) && $rates[$currency] > 0 ? $amount / $rates[$currency] : null;

        $list = '';

        foreach (self::CURRENCIES as $currency => $amount) {
            $now = $won($today, $currency, $amount);

            if ($now === null) {
                continue;
            }

            $before = $yesterday ? $won($yesterday, $currency, $amount) : null;
            $change = $before !== null ? $now - $before : null;
            $arrow = match (true) {
                $change === null => '',
                round($change, 2) > 0 => ' ▲'.number_format($change, 2),
                round($change, 2) < 0 => ' ▼'.number_format(abs($change), 2),
                default => ' -',
            };

            $list .= '<li>'.e(__(':amount :currency = :won won', ['amount' => $amount, 'currency' => $currency, 'won' => number_format($now, 2)]).$arrow).'</li>';
        }

        $day = Carbon::parse($date);

        return [[
            'guid' => 'fx:'.$date,
            'title' => __('Exchange rates :date', ['date' => $day->format('n/j')]),
            'link' => 'https://www.frankfurter.app/',
            'summary' => __('European Central Bank reference rates on :date, converted to won. Bank rates differ slightly.', ['date' => $day->format('Y-m-d')]),
            'html' => '<ul>'.$list.'</ul>',
        ]];
    }

    /**
     * The channel's latest uploads, one post per video. The video link in the post is shown as a
     * player when the post is displayed (VideoEmbed).
     *
     * @return list<array{guid: string, title: string, link: string, summary: string, html: string}>
     */
    public static function youtubeChannel(string $channelUrl): array
    {
        if (! preg_match('~(UC[A-Za-z0-9_-]{22})~', $channelUrl, $m)) {
            throw new \InvalidArgumentException('The address must be a channel page with its id, e.g. https://www.youtube.com/channel/UC...');
        }

        $key = config('services.youtube.key') ?: throw new \RuntimeException('YOUTUBE_API_KEY is not set.');

        // Every channel's uploads playlist is its id with UC replaced by UU.
        $data = self::get('https://www.googleapis.com/youtube/v3/playlistItems?'.http_build_query([
            'part' => 'snippet',
            'playlistId' => 'UU'.substr($m[1], 2),
            'maxResults' => 20,
        ]), ['X-Goog-Api-Key' => $key]);

        return self::youtubeItemsFrom($data);
    }

    /**
     * @param  array<mixed>  $data  playlistItems response
     * @return list<array{guid: string, title: string, link: string, summary: string, html: string}>
     */
    public static function youtubeItemsFrom(array $data): array
    {
        $items = [];

        foreach ($data['items'] ?? [] as $item) {
            $id = $item['snippet']['resourceId']['videoId'] ?? '';
            $title = trim($item['snippet']['title'] ?? '');

            // Private and deleted videos stay in the playlist without a usable title.
            if (! preg_match('~^[A-Za-z0-9_-]{11}$~', $id) || in_array($title, ['', 'Private video', 'Deleted video'], true)) {
                continue;
            }

            $items[] = [
                'guid' => 'yt:'.$id,
                'title' => $title,
                'link' => 'https://www.youtube.com/watch?v='.$id,
                'summary' => trim(preg_replace('/\s+/u', ' ', $item['snippet']['description'] ?? '')),
                'html' => '',
            ];
        }

        return $items;
    }
}
