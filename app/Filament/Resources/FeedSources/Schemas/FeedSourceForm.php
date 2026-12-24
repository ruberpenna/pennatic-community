<?php

namespace App\Filament\Resources\FeedSources\Schemas;

use App\Models\Board;
use App\Models\FeedSource;
use App\Support\ApiFeeds;
use App\Support\ShopLink;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class FeedSourceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label(__('Name'))
                    ->helperText(__('Shown in the link under each post, e.g. "SBS headlines".'))
                    ->required()
                    ->maxLength(50),
                TextInput::make('subject')
                    ->label(__('Subject'))
                    ->helperText(__('Added to every post from this source, e.g. "Economy". It is also added to the board\'s subject filter. Leave empty for none.'))
                    ->maxLength(30),
                TextInput::make('categories')
                    ->label(__('Categories to keep'))
                    ->helperText(__('Only feed items in these categories are posted, comma-separated, e.g. "Humor, Original humor". Leave empty to post everything.'))
                    ->maxLength(200),
                TextInput::make('blocked_words')
                    ->label(__('Blocked title words'))
                    ->helperText(__('Items whose title contains any of these words are not posted, comma-separated. Parts of words match too, so avoid short words that appear inside others.'))
                    ->maxLength(1000),
                Select::make('format')
                    ->label(__('Format'))
                    ->options(['rss' => __('RSS/Atom')] + ApiFeeds::options())
                    ->default('rss')
                    ->required()
                    ->selectablePlaceholder(false)
                    ->live()
                    ->afterStateUpdated(function (?string $state, Set $set) {
                        if ($url = ApiFeeds::defaultUrl((string) $state)) {
                            $set('url', $url);
                        }
                    })
                    ->helperText(__('Other than RSS, these read a public API; choosing one fills in its address.')),
                TextInput::make('url')
                    ->label(__('Address'))
                    ->url()
                    ->rule('starts_with:http://,https://')
                    ->required()
                    ->maxLength(500),
                Select::make('board_id')
                    ->label(__('Board to post to'))
                    ->options(fn () => Board::with('folder')->get()->mapWithKeys(fn (Board $board) => [$board->id => "{$board->folder->name} / {$board->name}"]))
                    ->required(),
                TextInput::make('max_items')
                    ->label(__('Items per run'))
                    ->helperText(__('Only the newest items, up to this number, are posted each run.'))
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(50)
                    ->default(15)
                    ->required(),
                Select::make('fetch_interval_minutes')
                    ->label(__('Fetch interval'))
                    ->options(collect(FeedSource::INTERVALS)->mapWithKeys(fn (int $minutes) => [$minutes => FeedSource::intervalLabel($minutes)]))
                    ->placeholder(__('Daily at 08:00'))
                    ->helperText(__('Use a short interval for fast-moving sources such as hot deals or humor boards.')),
                TextInput::make('keep_days')
                    ->label(__('Days to keep posts'))
                    ->helperText(__('Older posts from this source are deleted every night, except pinned ones and those with comments or votes. They can be restored for 30 days, then they are gone for good. Leave empty to keep them all.'))
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(3650),
                Select::make('shop_link_parser')
                    ->label(__('Shop link'))
                    ->options(ShopLink::options())
                    ->placeholder(__('Do not fetch'))
                    ->helperText(__('For hot-deal sources: reads each new post page and adds a link to the seller. Only sites whose pages allow it are listed.')),
                Toggle::make('is_active')
                    ->label(__('Active'))
                    ->default(true),
            ]);
    }
}
