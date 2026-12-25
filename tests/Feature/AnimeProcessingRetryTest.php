<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ConfigurationDomain;
use App\Models\Category;
use App\Services\AnimeProcessor;
use App\Services\PostProcessService;
use App\Services\Runners\PostProcessRunner;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionProperty;
use Tests\Support\ConfigurationTestBuilder;
use Tests\TestCase;

class AnimeProcessingRetryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['nntmux.echocli' => false, 'nntmux.stream_fork_output' => false]);
        ConfigurationTestBuilder::update(ConfigurationDomain::Metadata, ['anime_lookup' => 1]);

        Schema::create('releases', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('searchname');
            $table->integer('categories_id')->default(Category::TV_ANIME);
            $table->integer('anidbid')->nullable();
            $table->string('leftguid')->default('a');
            $table->dateTime('postdate')->nullable();
        });
        Schema::create('anidb_titles', static function (Blueprint $table): void {
            $table->integer('anidbid');
            $table->string('title');
            $table->string('type')->default('main');
            $table->string('lang')->default('en');
        });
        Schema::create('anidb_info', static function (Blueprint $table): void {
            $table->integer('anidbid')->primary();
            $table->integer('anilist_id');
            $table->dateTime('updated');
            foreach (['mal_id', 'country', 'media_type', 'type', 'episodes', 'duration', 'status', 'source', 'hashtag',
                'startdate', 'enddate', 'description', 'rating', 'picture', 'categories', 'characters', 'creators', 'related', 'similar'] as $column) {
                $table->string($column)->nullable();
            }
        });
    }

    public function test_rate_limited_refresh_does_not_fail_the_guid_command_or_lose_a_local_match(): void
    {
        DB::table('anidb_titles')->insert(['anidbid' => 42, 'title' => 'Known Series']);
        DB::table('anidb_info')->insert(['anidbid' => 42, 'anilist_id' => 123, 'updated' => now()->subMonth()]);
        DB::table('releases')->insert(['searchname' => 'Known.Series.S01E01']);
        $processor = $this->processor(new Response(429, ['Retry-After' => '30']));
        $this->app->instance(PostProcessService::class, new PostProcessService(animeProcessor: $processor));

        $this->artisan('postprocess:guid', ['type' => 'anime', 'guid' => 'a'])->assertSuccessful();

        $this->assertSame(42, DB::table('releases')->value('anidbid'));
    }

    public function test_overload_defers_unknown_title_and_skips_fan_out_until_retry_after(): void
    {
        $this->freezeSecond();
        DB::table('releases')->insert(['searchname' => 'Unknown.Series.S01E01']);
        $this->processor(new Response(529, ['Retry-After' => '32']))->process('', 'a');
        $this->assertNull(DB::table('releases')->value('anidbid'));

        $runner = new class extends PostProcessRunner
        {
            public int $calls = 0;

            protected function executeCommand(string|array $command): string
            {
                $this->calls++;

                return '';
            }
        };
        $this->travel(31)->seconds();
        $runner->processAnime();
        $this->assertSame(0, $runner->calls);

        $this->travel(1)->second();
        $runner->processAnime();
        $this->assertSame(1, $runner->calls);
        $this->processor(new Response(200, [], '{"data":{"Page":{"media":[]}}}'))->process('', 'a');
        $this->assertSame(-2, DB::table('releases')->value('anidbid'));
    }

    public function test_throttled_search_keeps_unknown_titles_pending_and_links_remaining_local_episodes(): void
    {
        DB::table('anidb_titles')->insert(['anidbid' => 77, 'title' => 'Known Series']);
        DB::table('releases')->insert([
            ['searchname' => 'Unknown.Series.S01E01', 'postdate' => now()],
            ['searchname' => 'Another.Series.S01E02', 'postdate' => now()->subDay()],
            ['searchname' => 'Known.Series.S01E03', 'postdate' => now()->subDays(2)],
        ]);

        $this->processor(new Response(429))->process();

        $this->assertSame([null, null, 77], DB::table('releases')->orderBy('id')->pluck('anidbid')->all());
    }

    public function test_unreadable_search_response_does_not_record_a_miss(): void
    {
        DB::table('releases')->insert(['searchname' => 'Unknown.Series.S01E01']);
        $this->processor(new Response(200, [], 'not JSON'))->process();

        $this->assertNull(DB::table('releases')->value('anidbid'));
    }

    public function test_search_result_links_multiple_episodes_without_a_second_api_call(): void
    {
        DB::table('releases')->insert([['searchname' => 'Sample.Series.S01E01'], ['searchname' => 'Sample.Series.S01E02']]);
        $this->processor(new Response(200, [], '{"data":{"Page":{"media":[{"id":123,"title":{"english":"Sample Series"}}]}}}'))->process();
        $this->assertSame([123, 123], DB::table('releases')->pluck('anidbid')->all());
    }

    private function processor(Response ...$responses): AnimeProcessor
    {
        $processor = new AnimeProcessor(false);
        $client = new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
        (new ReflectionProperty($processor->palist, 'client'))->setValue($processor->palist, $client);

        return $processor;
    }
}
