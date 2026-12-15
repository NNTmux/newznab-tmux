<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\GamesInfo;
use App\Support\Navigation\ListFilters;
use Dom\HTMLDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ListFiltersTest extends TestCase
{
    private function onRequest(string $uri): void
    {
        $this->app->instance('request', Request::create($uri));
    }

    #[Test]
    public function sort_options_get_readable_labels_for_every_controller_ordering(): void
    {
        $options = ListFilters::sortOptions(['name_asc', 'posted_desc', 'stats_desc', 'rating_desc', 'mystery_asc']);

        $this->assertSame('Name (A-Z)', $options['name_asc']['label']);
        $this->assertSame('Posted (Newest)', $options['posted_desc']['label']);
        $this->assertSame('Grabs (Most)', $options['stats_desc']['label']);
        $this->assertSame('Rating (Highest)', $options['rating_desc']['label']);
        $this->assertSame('Mystery (ascending)', $options['mystery_asc']['label']);
    }

    #[Test]
    public function category_items_mark_the_current_category_and_keep_the_sort_order(): void
    {
        $this->onRequest('/Movies/HD?t=2040&ob=title_desc');
        $categories = [['id' => 2040, 'title' => 'HD'], ['id' => 2050, 'title' => 'UHD']];

        $items = ListFilters::categoryItems($categories, 2040, url('/Movies'), 'All movies');

        $this->assertSame(['All movies', 'HD', 'UHD'], array_column($items, 'label'));
        $this->assertSame([false, true, false], array_column($items, 'active'));
        $this->assertSame(url('/Movies').'?ob=title_desc', $items[0]['url']);
        $this->assertSame(url('/Movies/UHD').'?t=2050&ob=title_desc', $items[2]['url']);

        $queryOnly = ListFilters::categoryItems($categories, 1000, url('/Games'), 'All games', false);
        $this->assertTrue($queryOnly[0]['active'], 'Without a matching category, "All" is selected');
        $this->assertSame(url('/Games').'?t=2050&ob=title_desc', $queryOnly[2]['url']);
    }

    #[Test]
    public function browse_offers_main_categories_and_the_selected_ones_subcategories(): void
    {
        $this->onRequest('/browse/Movies/HD?ob=<script>');
        $menu = [
            ['id' => 2000, 'title' => 'Movies', 'categories' => [['id' => 2040, 'title' => 'HD']]],
            ['id' => 5000, 'title' => 'TV', 'categories' => [['id' => 5040, 'title' => 'HD']]],
        ];

        $main = ListFilters::mainCategoryItems($menu, 'Movies');
        $this->assertSame(['All categories', 'Movies', 'TV'], array_column($main, 'label'));
        $this->assertSame([false, true, false], array_column($main, 'active'));
        $this->assertSame(url('/browse/TV'), $main[2]['url'], 'Invalid sort values are not carried over');

        $sub = ListFilters::browseSubcategoryItems($menu[0], 'HD');
        $this->assertSame(['All Movies', 'HD'], array_column($sub, 'label'));
        $this->assertSame(url('/browse/Movies/HD'), $sub[1]['url']);
        $this->assertTrue($sub[1]['active']);

        $this->assertTrue(ListFilters::mainCategoryItems($menu, null)[0]['active']);
    }

    #[Test]
    public function sort_dropdown_with_an_ordering_list_offers_the_default_order(): void
    {
        $this->onRequest('/Audio?t=3010');

        $html = Blade::render('<x-sort-dropdown :ordering="[\'artist_asc\', \'posted_desc\']" />');

        $this->assertStringContainsString('<span>Sort: Default order</span>', $html);
        $this->assertStringContainsString('Artist (A-Z)', $html);
        $this->assertStringContainsString('ob=posted_desc', $html);
        $this->assertStringContainsString('href="'.url('/Audio').'?t=3010"', $html);
    }

    #[Test]
    public function inline_search_inputs_have_distinct_ids_without_submitting_with_a_parent_form(): void
    {
        $html = Blade::render('<form><x-inline-search :category="2000" /><x-inline-search :category="2000" /></form>');
        $document = HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>');
        $fields = $document->querySelectorAll('input[data-role="inline-search-input"]');

        $this->assertSame(2, $fields->length);
        $ids = [];
        foreach ($fields as $field) {
            $this->assertNotEmpty($field->id);
            $this->assertFalse($field->hasAttribute('name'));
            $ids[] = $field->id;
        }
        $this->assertNotSame($ids[0], $ids[1]);
    }

    #[Test]
    public function every_list_view_renders_category_and_sort_selectors(): void
    {
        $browse = (string) file_get_contents(resource_path('views/browse/index.blade.php'));
        $this->assertStringContainsString('label="Main category"', $browse);
        $this->assertStringContainsString('label="Category"', $browse);

        $toolbar = (string) file_get_contents(resource_path('views/components/cover-results-toolbar.blade.php'));
        $this->assertStringContainsString('name="t"', $toolbar);
        $this->assertStringContainsString('name="ob"', $toolbar);
        $this->assertStringContainsString('ListFilters::sortOptions($ordering)', $toolbar);

        $adult = (string) file_get_contents(resource_path('views/xxx/index.blade.php'));
        $this->assertStringContainsString('<x-link-dropdown label="Category"', $adult);
        $this->assertStringContainsString("@extends('browse.index'", $adult);
        $panel = (string) file_get_contents(resource_path('views/components/release-results-panel.blade.php'));
        $this->assertStringContainsString('<x-sort-dropdown :ordering="$ordering" />', $panel);
    }

    #[Test]
    public function the_adult_page_can_switch_to_the_list_view(): void
    {
        $this->onRequest('/XXX/HD?t=6040&ob=size_desc');

        $html = Blade::render('<x-view-toggle current-view="covers" covgroup="xxx" category="HD" parentcat="XXX" :shows="false" />');

        $this->assertStringContainsString('href="'.url('/browse/XXX/HD').'?t=6040&amp;ob=size_desc"', $html);
        $this->assertStringContainsString('>Covers</span>', $html);
        $this->assertStringContainsString('<x-view-toggle current-view="covers" covgroup="xxx"', (string) file_get_contents(resource_path('views/xxx/index.blade.php')));
    }

    #[Test]
    public function cover_filters_keep_the_category_and_order_when_removing_one_filter(): void
    {
        $html = Blade::render(<<<'BLADE'
            <x-cover-results-toolbar catalog-title="Audio" catalog-route="Audio"
                :categories="[3040 => 'FLAC']" :category="3040" :default-category="3000"
                :ordering="['artist_asc']" sort="artist_asc" :advanced="[]"
                :facets="['artist' => ['Artist'], 'genre' => ['Genre', [7 => 'Jazz']]]"
                :values="['artist' => 'Anna', 'genre' => '7']" />
            BLADE);
        $document = HTMLDocument::createFromString('<!doctype html><html><head><title>Filters</title></head><body>'.$html.'</body></html>');

        $this->assertSame(route('Audio'), $document->querySelector('form')->getAttribute('action'));
        $this->assertSame('3040', $document->querySelector('select[name=t] option[selected]')->getAttribute('value'));
        $this->assertSame('artist_asc', $document->querySelector('select[name=ob] option[selected]')->getAttribute('value'));
        $this->assertStringContainsString('Genre · Jazz', $html);
        $this->assertSame(route('Audio', ['artist' => 'Anna', 't' => 3040, 'ob' => 'artist_asc']),
            $document->querySelector('[aria-label="Remove Genre filter"]')->getAttribute('href'));
        $this->assertStringContainsString('href="'.e(route('Audio', ['t' => 3040, 'ob' => 'artist_asc'])).'"', $html);
    }

    #[Test]
    public function pc_game_cover_switch_uses_the_query_only_route(): void
    {
        $html = Blade::render('<x-view-toggle covgroup="games" category="Games" :category-id="4050" parentcat="PC" />');
        $this->assertStringContainsString('href="'.route('Games', ['t' => 4050]).'"', $html);
        $this->assertStringNotContainsString('/Games/Games', $html);
    }

    #[Test]
    public function all_non_movie_cards_keep_their_metadata_and_release_tools(): void
    {
        $release = (object) ['guid' => str_repeat('a', 32), 'searchname' => 'Example.Release', 'size' => 1048576, 'nfoid' => 9];
        foreach (['music' => 'artist', 'book' => 'author', 'console' => 'platform', 'games' => 'publisher'] as $type => $field) {
            $result = (object) [
                'id' => 1234,
                'title' => 'Sample <script>',
                $field => 'Example & Co',
                'genres_id' => 17,
                'releases' => [$release],
                'total_releases' => 3,
                'url' => 'javascript:alert(1)',
            ];
            if ($type === 'games') {
                $result = new GamesInfo((array) $result);
            }
            $html = Blade::render('<x-cover-card :type="$type" :result="$result" :genres="[17 => \'Adventure\']" />', compact('type', 'result'));
            $this->assertStringContainsString('Example &amp; Co', $html);
            if ($result instanceof GamesInfo) {
                $this->assertFalse($result->relationLoaded('genre'));
                $this->assertStringContainsString('Adventure', $html);
            }
            $this->assertStringContainsString('Sample &lt;script&gt;', $html);
            $this->assertStringNotContainsString('javascript:', $html);
            $this->assertStringContainsString('href="'.url('/details/'.$release->guid).'"', $html);
            $this->assertStringContainsString('Showing 1 of 3', $html);
            $this->assertStringContainsString('1 MB', $html);
            $this->assertStringContainsString('height="'.($type === 'music' ? '320' : '480').'"', $html);
            foreach (['download-nzb', 'add-to-cart', 'chkRelease', 'nfo-badge'] as $control) {
                $this->assertStringContainsString($control, $html);
            }
        }
    }
}
