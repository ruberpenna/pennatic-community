<?php

namespace Tests\Feature\Boards;

use App\Console\Commands\FetchNews;
use App\Models\Comment;
use App\Models\FeedSource;
use App\Models\Post;
use App\Models\User;
use App\Support\FeedReader;
use App\Support\VideoEmbed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class NewsFeedTest extends TestCase
{
    use RefreshDatabase;

    private const RSS = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel><title>Headlines</title>
          <item>
            <title><![CDATA["첫 번째" 기사 <b>제목</b>]]></title>
            <link>https://news.example.test/a?id=1&amp;from=rss</link>
            <guid>https://news.example.test/a?id=1</guid>
            <description><![CDATA[<p>요약 <script>alert(1)</script>입니다.</p>]]></description>
            <pubDate>Wed, 14 Oct 2026 20:03:00 +0900</pubDate>
          </item>
          <item>
            <title>두 번째 기사</title>
            <link>javascript:alert(1)</link>
            <guid>bad-link</guid>
          </item>
          <item>
            <title>세 번째 기사</title>
            <link>https://news.example.test/c</link>
            <description>짧은 요약</description>
          </item>
        </channel></rss>
        XML;

    public function test_rss_and_atom_are_parsed(): void
    {
        $items = FeedReader::parse(self::RSS);

        $this->assertCount(2, $items); // the javascript: link is dropped
        $this->assertSame('"첫 번째" 기사 제목', $items[0]['title']);
        $this->assertSame('https://news.example.test/a?id=1&from=rss', $items[0]['link']);
        $this->assertSame('https://news.example.test/c', $items[1]['guid']);

        $atom = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><entry><id>tag:x,1</id>'
            .'<title>Atom 글</title><link rel="alternate" href="https://blog.example.test/1"/><summary>요약</summary>'
            .'<updated>2026-10-14T10:00:00Z</updated></entry></feed>';

        $this->assertSame('https://blog.example.test/1', FeedReader::parse($atom)[0]['link']);
    }

    public function test_new_items_are_posted_once_by_the_news_bot(): void
    {
        Http::fake(['news.example.test/*' => Http::response(self::RSS)]);
        $source = FeedSource::factory()->create(['url' => 'https://news.example.test/rss.xml', 'name' => '테스트 뉴스']);

        $this->artisan('news:fetch')->assertSuccessful();
        $this->artisan('news:fetch')->assertSuccessful();

        $posts = Post::where('board_id', $source->board_id)->orderBy('id')->get();
        $this->assertCount(2, $posts);
        $this->assertSame(FetchNews::BOT_USERNAME, $posts[0]->user->username);
        $this->assertTrue($posts[0]->user->hasVerifiedEmail());

        // Newer feed position gets the higher id; first feed item is the last posted.
        $first = $posts[1];
        $this->assertSame('"첫 번째" 기사 제목', $first->title);
        $this->assertStringContainsString('요약 입니다.', $first->content);
        $this->assertStringNotContainsString('script', $first->content);
        $this->assertStringContainsString('href="https://news.example.test/a?id=1&amp;from=rss"', $first->content);
        $this->assertStringContainsString('원문 보기 · 테스트 뉴스', $first->content);

        $this->assertNotNull($source->refresh()->last_fetched_at);
        $this->assertNull($source->last_error);
    }

    public function test_source_subject_is_added_to_posts_and_the_board_filter(): void
    {
        Http::fake(['*' => Http::response(self::RSS)]);
        $source = FeedSource::factory()->create(['subject' => '경제']);
        $source->board->update(['subjects' => ['헤드라인']]);

        $this->artisan('news:fetch')->assertSuccessful();
        $this->artisan('news:fetch')->assertSuccessful();

        $this->assertSame(['헤드라인', '경제'], $source->board->refresh()->subjects);
        $this->assertSame(['경제'], Post::where('board_id', $source->board_id)->pluck('subject')->unique()->values()->all());
    }

    public function test_source_without_subject_posts_without_one(): void
    {
        Http::fake(['*' => Http::response(self::RSS)]);
        $source = FeedSource::factory()->create(['subject' => null]);

        $this->artisan('news:fetch')->assertSuccessful();

        $this->assertNull($source->board->refresh()->subjects);
        $this->assertSame([null], Post::pluck('subject')->unique()->values()->all());
    }

    public function test_daily_and_frequent_sources_run_on_their_own_schedule(): void
    {
        Http::fake(['*' => Http::response(self::RSS)]);
        $this->travelTo(now()->setTime(10, 5));

        $daily = FeedSource::factory()->create();
        $hourly = FeedSource::factory()->create(['fetch_interval_minutes' => 60, 'last_fetched_at' => now()->subMinutes(58)]);
        $sixHours = FeedSource::factory()->create(['fetch_interval_minutes' => 360, 'last_fetched_at' => now()->subHours(2)]);
        $never = FeedSource::factory()->create(['fetch_interval_minutes' => 180]);

        // Frequent tick: only due frequent sources (58 min ago counts thanks to the slack; never-fetched is due).
        $this->artisan('news:fetch --frequent')->assertSuccessful();

        $this->assertNull($daily->refresh()->last_fetched_at);
        $this->assertTrue($hourly->refresh()->last_fetched_at->isSameMinute(now()));
        $this->assertFalse($sixHours->refresh()->last_fetched_at->isSameMinute(now()));
        $this->assertNotNull($never->refresh()->last_fetched_at);

        // Daily run: only sources without an interval.
        $this->travel(1)->minutes();
        $this->artisan('news:fetch')->assertSuccessful();

        $this->assertNotNull($daily->refresh()->last_fetched_at);
        $this->assertFalse($hourly->refresh()->last_fetched_at->isSameMinute(now()));
    }

    public function test_ten_minute_source_runs_every_other_five_minute_tick(): void
    {
        Http::fake(['*' => Http::response(self::RSS)]);
        $this->travelTo(now()->setTime(15, 0, 20));
        $source = FeedSource::factory()->create(['fetch_interval_minutes' => 10]);

        $this->artisan('news:fetch --frequent')->assertSuccessful();
        $first = $source->refresh()->last_fetched_at;

        $this->travelTo(now()->setTime(15, 5, 0));
        $this->artisan('news:fetch --frequent')->assertSuccessful();
        $this->assertTrue($source->refresh()->last_fetched_at->eq($first));

        $this->travelTo(now()->setTime(15, 10, 0));
        $this->artisan('news:fetch --frequent')->assertSuccessful();
        $this->assertTrue($source->refresh()->last_fetched_at->isSameMinute(now()));
    }

    public function test_only_items_in_the_chosen_categories_are_posted(): void
    {
        $item = fn (int $n, string $category) => "<item><title>글 {$n}</title><link>https://bbs.example.test/read/{$n}</link>"
            ."<category>{$category}</category><description><![CDATA[<img src=\"https://img.example.test/{$n}.webp\">]]></description></item>";
        $rss = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>유게</title>'
            .$item(5, '유머').$item(4, '잡담').$item(3, '자작유머').$item(2, '유머').$item(1, '게임')
            .'</channel></rss>';
        Http::fake(['*' => Http::response($rss)]);

        $this->assertSame(['유머'], FeedReader::parse($rss)[0]['categories']);

        $source = FeedSource::factory()->create(['categories' => '유머, 자작유머', 'max_items' => 2]);

        $this->artisan('news:fetch')->assertSuccessful();

        // The newest two humor items, oldest first; chat and game posts are skipped.
        $this->assertSame(['글 3', '글 5'], Post::orderBy('id')->pluck('title')->all());

        $this->artisan("news:fetch --source={$source->id}")->assertSuccessful();
        $this->assertSame(2, Post::count()); // still the newest two: nothing new to post
    }

    public function test_daily_run_catches_up_on_sources_missed_at_eight(): void
    {
        Http::fake(['*' => Http::response(self::RSS)]);
        $this->travelTo(now()->setTime(11, 0));

        $done = FeedSource::factory()->create(['last_fetched_at' => now()->setTime(8, 0, 30)]);
        $missed = FeedSource::factory()->create(['last_fetched_at' => now()->subDay()->setTime(8, 0)]);

        $this->artisan('news:fetch')->assertSuccessful();

        $this->assertTrue($done->refresh()->last_fetched_at->eq(now()->setTime(8, 0, 30)));
        $this->assertTrue($missed->refresh()->last_fetched_at->isSameMinute(now()));
        $this->assertSame(2, Post::where('board_id', $missed->board_id)->count());
        $this->assertSame(0, Post::where('board_id', $done->board_id)->count());
    }

    public function test_a_failed_daily_source_is_retried_on_the_next_hourly_run(): void
    {
        Http::fake([
            'flaky.example.test/*' => Http::sequence()->push('', 500)->push(self::RSS),
            '*' => Http::response(self::RSS),
        ]);
        $this->travelTo(now()->setTime(8, 0));

        $flaky = FeedSource::factory()->create(['url' => 'https://flaky.example.test/rss']);
        $fine = FeedSource::factory()->create();

        $this->artisan('news:fetch')->assertFailed();
        $this->assertSame(0, Post::where('board_id', $flaky->board_id)->count());

        $this->travelTo(now()->setTime(9, 0));
        $this->artisan('news:fetch')->assertSuccessful();
        $this->assertSame(2, Post::where('board_id', $flaky->board_id)->count());
        $this->assertNull($flaky->refresh()->last_error);
        $this->assertSame(8, $fine->refresh()->last_fetched_at->hour); // not fetched again

        // Once it has worked, it waits for the next day like the others.
        $this->travelTo(now()->setTime(10, 0));
        $this->artisan('news:fetch')->assertSuccessful();
        $this->assertSame(9, $flaky->refresh()->last_fetched_at->hour);
    }

    public function test_old_posts_are_pruned_unless_someone_reacted(): void
    {
        $source = FeedSource::factory()->create(['keep_days' => 30]);
        $forever = FeedSource::factory()->create();
        $user = User::factory()->create();

        $make = function (FeedSource $source, int $daysOld): Post {
            $post = Post::factory()->create(['board_id' => $source->board_id]);
            $post->forceFill(['created_at' => now()->subDays($daysOld)])->save();
            $source->items()->create(['guid_hash' => hash('sha256', (string) $post->id), 'post_id' => $post->id]);

            return $post;
        };

        $old = $make($source, 31);
        $recent = $make($source, 29);
        $pinned = $make($source, 31);
        $pinned->forceFill(['is_pinned' => true])->save();
        $commented = $make($source, 31);
        Comment::factory()->create(['post_id' => $commented->id]);
        $voted = $make($source, 31);
        $vote = $voted->votes()->make();
        $vote->forceFill(['user_id' => $user->id, 'value' => 1])->save();
        $other = $make($forever, 400);
        $byMember = Post::factory()->create(['board_id' => $source->board_id]);
        $byMember->forceFill(['created_at' => now()->subDays(400)])->save();

        $this->artisan('posts:prune-feeds --dry-run')->assertSuccessful();
        $this->assertNotSoftDeleted($old);

        $this->artisan('posts:prune-feeds')->assertSuccessful();

        $this->assertSoftDeleted($old);
        foreach ([$recent, $pinned, $commented, $voted, $other, $byMember] as $post) {
            $this->assertNotSoftDeleted($post);
        }
        $this->assertNotNull($source->items()->where('post_id', $old->id)->first()); // never posted again
    }

    public function test_trashed_feed_posts_are_removed_for_good_after_thirty_days(): void
    {
        $source = FeedSource::factory()->create(['keep_days' => 30]);
        $forever = FeedSource::factory()->create();

        $make = function (FeedSource $source, int $daysInTrash, bool $fromFeed = true): Post {
            $post = Post::factory()->create(['board_id' => $source->board_id]);
            if ($fromFeed) {
                $source->items()->create(['guid_hash' => hash('sha256', (string) $post->id), 'post_id' => $post->id]);
            }
            $post->forceFill(['deleted_at' => now()->subDays($daysInTrash)])->save();

            return $post;
        };

        $old = $make($source, 31);
        $recent = $make($source, 29);
        $commented = $make($source, 31);
        Comment::factory()->create(['post_id' => $commented->id])->delete();
        $other = $make($forever, 400);
        $byMember = $make($source, 400, fromFeed: false);

        $this->artisan('posts:prune-feeds --dry-run')->assertSuccessful();
        $this->assertSoftDeleted($old);

        $this->artisan('posts:prune-feeds')->assertSuccessful();

        $this->assertModelMissing($old);
        foreach ([$recent, $commented, $other, $byMember] as $post) {
            $this->assertSoftDeleted($post);
        }
        // The record of the item stays, so it is never posted again.
        $this->assertTrue($source->items()->where('guid_hash', hash('sha256', (string) $old->id))->whereNull('post_id')->exists());
    }

    public function test_items_with_a_blocked_word_in_the_title_are_not_posted(): void
    {
        $item = fn (int $n, string $title) => "<item><title>{$title}</title><link>https://bbs.example.test/read/{$n}</link></item>";
        Http::fake(['*' => Http::response('<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>유게</title>'
            .$item(5, '약혐) 벌레').$item(4, '고양이').$item(3, 'nsfw 그림').$item(2, '강아지').$item(1, '토끼')
            .'</channel></rss>')]);

        // Blocked items do not use up max_items; stray commas and spaces block nothing.
        FeedSource::factory()->create(['blocked_words' => ' 혐), , NSFW,', 'max_items' => 2]);
        $this->artisan('news:fetch')->assertSuccessful();

        $this->assertSame(['강아지', '고양이'], Post::orderBy('id')->pluck('title')->all());
    }

    public function test_shop_link_is_taken_from_the_post_page(): void
    {
        Sleep::fake();
        $rss = '<?xml version="1.0"?><rss version="2.0"><channel>'
            .'<item><title>[토스] 콜라 24캔</title><link>https://bbs.example.test/read/1</link><description><![CDATA[<img src="https://i.example.test/a.webp">]]></description></item>'
            .'<item><title>[쿠팡] 라면</title><link>https://bbs.example.test/read/2</link></item>'
            .'<item><title>[11번가] 깨진 글</title><link>https://bbs.example.test/read/3</link></item>'
            .'</channel></rss>';
        $page = fn (string $href) => '<html><body><div class="view_bottom"><div class="source_url box_line_with_shadow">출처 : <a href="'.$href.'">'.$href.'</a></div></div></body></html>';

        Http::fake([
            'feeds.example.test/*' => Http::response($rss),
            'bbs.example.test/read/1' => Http::response($page('https://toss.shopping/t/123')),
            // A link back to the community itself is not a shop link.
            'bbs.example.test/read/2' => Http::response($page('https://bbs.example.test/other')),
            'bbs.example.test/read/3' => Http::response('', 500),
        ]);

        $source = FeedSource::factory()->create(['url' => 'https://feeds.example.test/deals.xml', 'name' => '루리웹 핫딜', 'shop_link_parser' => 'ruliweb']);

        $this->artisan('news:fetch')->assertSuccessful();

        $posts = Post::where('board_id', $source->board_id)->get()->keyBy('title');
        $this->assertCount(3, $posts);
        $this->assertStringContainsString('href="https://toss.shopping/t/123"', $posts['[토스] 콜라 24캔']->content);
        $this->assertStringContainsString('쇼핑몰 바로가기', $posts['[토스] 콜라 24캔']->content);
        $this->assertStringNotContainsString('쇼핑몰 바로가기', $posts['[쿠팡] 라면']->content);
        // A page that fails to load still produces the post, just without the shop link.
        $this->assertStringContainsString('원문 보기 · 루리웹 핫딜', $posts['[11번가] 깨진 글']->content);

        Sleep::assertSleptTimes(2);
    }

    public function test_epic_free_games_are_posted_once_per_promotion(): void
    {
        $game = fn (string $id, string $title, int $percent) => [
            'id' => $id,
            'title' => $title,
            'productSlug' => null,
            'offerMappings' => [['pageSlug' => "{$id}-slug"]],
            'price' => ['totalPrice' => ['originalPrice' => 20400]],
            'promotions' => ['promotionalOffers' => [['promotionalOffers' => [[
                'startDate' => '2026-11-12T16:00:00.000Z',
                'endDate' => '2026-11-19T16:00:00.000Z',
                'discountSetting' => ['discountPercentage' => $percent],
            ]]]]],
        ];

        Http::fake(['*' => Http::response(['data' => ['Catalog' => ['searchStore' => ['elements' => [
            $game('free1', 'Knightica', 0),
            $game('sale1', '반값 게임', 50),
            ['id' => 'none', 'title' => '예정 게임', 'promotions' => null],
        ]]]]])]);

        $source = FeedSource::factory()->create(['format' => 'epic_free_games', 'name' => '에픽 무료']);

        $this->artisan('news:fetch')->assertSuccessful();
        $this->travel(1)->days();
        $this->artisan('news:fetch')->assertSuccessful();

        $post = Post::where('board_id', $source->board_id)->sole();
        $this->assertSame('[무료] Knightica (~11/20)', $post->title);
        $this->assertStringContainsString('2026-11-20 01:00까지 무료', $post->content);
        $this->assertStringContainsString('정가 20,400원', $post->content);
        $this->assertStringContainsString('href="https://store.epicgames.com/ko/p/free1-slug"', $post->content);
    }

    public function test_steam_specials_are_posted_when_the_list_changes(): void
    {
        $special = fn (int $id, string $name) => [
            'id' => $id, 'name' => $name, 'discount_percent' => 75,
            'original_price' => 2700000, 'final_price' => 675000, 'discount_expiration' => 1795366800,
        ];

        Http::fakeSequence()
            ->push(['specials' => ['items' => [$special(227300, 'Euro Truck Simulator 2')]]])
            ->push(['specials' => ['items' => [$special(227300, 'Euro Truck Simulator 2')]]])
            ->push(['specials' => ['items' => [$special(227300, 'Euro Truck Simulator 2'), $special(10, 'Counter-Strike')]]]);

        $source = FeedSource::factory()->create(['format' => 'steam_specials']);

        foreach (range(1, 3) as $day) {
            $this->artisan('news:fetch')->assertSuccessful();
            $this->travel(1)->days();
        }

        $posts = Post::where('board_id', $source->board_id)->orderBy('id')->get();
        $this->assertCount(2, $posts);
        $this->assertStringContainsString('75% 할인 · 6,750원 (정가 27,000원)', $posts[0]->content);
        $this->assertStringContainsString('href="https://store.steampowered.com/app/227300/"', $posts[0]->content);
        $this->assertStringEndsWith('(2개)', $posts[1]->title);
    }

    public function test_exchange_rates_are_posted_once_per_business_day_with_the_change(): void
    {
        Http::fake(['api.frankfurter.dev/*' => Http::response(['base' => 'KRW', 'rates' => [
            '2026-11-13' => ['USD' => 0.00074787, 'JPY' => 0.11966, 'EUR' => 0.00067668, 'CNY' => 0.0049897, 'GBP' => 0.00056543],
            '2026-11-12' => ['USD' => 0.00075, 'JPY' => 0.11966, 'EUR' => 0.00067, 'CNY' => 0.005, 'GBP' => 0.00056],
        ]])]);

        $source = FeedSource::factory()->create(['format' => 'exchange_rates', 'url' => 'https://api.frankfurter.dev/v1/']);

        $this->artisan('news:fetch')->assertSuccessful();
        $this->travel(1)->days();
        $this->artisan('news:fetch')->assertSuccessful();

        $post = Post::where('board_id', $source->board_id)->sole();
        $this->assertSame('11/13 환율', $post->title);
        $this->assertStringContainsString('1 USD = 1,337.13원 ▲3.80', $post->content);
        $this->assertStringContainsString('100 JPY = 835.70원 -', $post->content);
        $this->assertStringContainsString('1 EUR = 1,477.80원 ▼14.73', $post->content);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'base=KRW') && str_contains($request->url(), '..?'));
    }

    public function test_youtube_channel_uploads_are_posted_with_a_player(): void
    {
        config(['services.youtube.key' => 'test-key']);
        $video = fn (string $id, string $title) => ['snippet' => [
            'title' => $title,
            'description' => "첫 줄\n\n둘째 줄",
            'resourceId' => ['kind' => 'youtube#video', 'videoId' => $id],
        ]];

        Http::fake(['www.googleapis.com/*' => Http::response(['items' => [
            $video('JSNWATwglBY', '룸메이트 월드컵'),
            $video('kFcDFTYSz-w', 'Private video'),
            $video('BUqaX1A5FFY', '말하지 말라고!'),
        ]])]);

        $source = FeedSource::factory()->create([
            'format' => 'youtube_channel',
            'name' => '침착맨',
            'url' => 'https://www.youtube.com/channel/UCUj6rrhMTR9pipbAWBAMvUQ',
        ]);

        $this->artisan('news:fetch')->assertSuccessful();

        $posts = Post::where('board_id', $source->board_id)->orderBy('id')->get();
        $this->assertSame(['말하지 말라고!', '룸메이트 월드컵'], $posts->pluck('title')->all());
        $this->assertStringContainsString('첫 줄 둘째 줄', $posts[1]->content);
        $this->assertStringContainsString('youtube-nocookie.com/embed/JSNWATwglBY', VideoEmbed::render($posts[1]->content));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'playlistId=UUUj6rrhMTR9pipbAWBAMvUQ')
            && $request->hasHeader('X-Goog-Api-Key', 'test-key')
            && ! str_contains($request->url(), 'test-key'));
    }

    public function test_youtube_channel_without_an_api_key_records_the_error(): void
    {
        config(['services.youtube.key' => null]);
        Http::fake();
        $source = FeedSource::factory()->create(['format' => 'youtube_channel', 'url' => 'https://www.youtube.com/channel/UCUj6rrhMTR9pipbAWBAMvUQ']);

        $this->artisan('news:fetch')->assertFailed();

        $this->assertStringContainsString('YOUTUBE_API_KEY', $source->refresh()->last_error);
        Http::assertNothingSent();
    }

    public function test_sources_without_a_parser_never_read_item_pages(): void
    {
        Http::fake(['*' => Http::response(self::RSS)]);
        FeedSource::factory()->create(['url' => 'https://news.example.test/rss.xml']);

        $this->artisan('news:fetch')->assertSuccessful();

        Http::assertSentCount(1);
    }

    public function test_inactive_sources_are_skipped_and_errors_are_recorded(): void
    {
        Http::fake([
            'down.example.test/*' => Http::response('', 500),
            '*' => Http::response(self::RSS),
        ]);

        FeedSource::factory()->create(['is_active' => false]);
        $broken = FeedSource::factory()->create(['url' => 'https://down.example.test/rss']);

        $this->artisan('news:fetch')->assertFailed();

        $this->assertSame(0, Post::count());
        $this->assertNotNull($broken->refresh()->last_error);
    }

    public function test_the_bot_cannot_log_in_with_a_guessable_password(): void
    {
        $bot = FetchNews::bot();

        $this->assertFalse(auth()->attempt(['username' => FetchNews::BOT_USERNAME, 'password' => 'password']));
        $this->assertSame($bot->id, FetchNews::bot()->id);
        $this->assertSame(1, User::where('username', FetchNews::BOT_USERNAME)->count());
    }

    public function test_admin_can_manage_sources(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $source = FeedSource::factory()->create();

        $this->get('/admin/feed-sources')->assertOk()->assertSee($source->name);
        $this->get("/admin/feed-sources/{$source->id}/edit")->assertOk();
        $this->get('/admin/feed-sources/create')->assertOk();
    }
}
