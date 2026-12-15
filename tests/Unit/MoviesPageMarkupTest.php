<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class MoviesPageMarkupTest extends TestCase
{
    public function test_movie_page_exposes_a_semantic_heading_and_accessible_filters(): void
    {
        $markup = $this->resource('views/movies/index.blade.php')
            .$this->resource('views/browse/covers.blade.php')
            .$this->resource('views/components/cover-results-toolbar.blade.php');

        $this->assertStringContainsString('<x-page-header :title="$catalogTitle"', $markup);
        $this->assertStringContainsString('aria-label="{{ $catalogTitle }} filters"', $markup);
        $this->assertStringContainsString('<label for="title"', $markup);
        $this->assertStringContainsString('<label for="{{ $key }}"', $markup);
        foreach (['genre', 'year', 'rating'] as $facet) {
            $this->assertStringContainsString("'{$facet}' => [", $markup);
        }
        $this->assertStringContainsString('absolute inset-y-0 left-0 flex w-10 items-center justify-center', $markup);
        $this->assertStringContainsString('class="catalog-filter-control pl-10"', $markup);
        $this->assertStringContainsString("route('trending-movies')", $markup);
        $this->assertStringContainsString('route($catalogRoute)', $markup);
        $this->assertStringContainsString(':aria-label="layout === 1', $markup);
    }

    public function test_movie_page_uses_the_shared_hero_and_paginates_above_and_below_the_covers(): void
    {
        $markup = $this->resource('views/movies/index.blade.php')
            .$this->resource('views/browse/covers.blade.php')
            .$this->resource('views/components/cover-results-toolbar.blade.php');

        $this->assertStringNotContainsString('movies-hero', $markup);
        $this->assertStringContainsString('<x-slot:actions>', $markup);
        $this->assertStringContainsString('workspace-hero__action--accent', $markup);
        $sections = explode('$results->links()', $markup);
        $this->assertCount(3, $sections);
        $this->assertStringContainsString('class="catalog-grid"', $sections[1]);
    }

    public function test_movie_cards_reserve_poster_space_and_reuse_release_rows(): void
    {
        $card = $this->resource('views/components/cover-card.blade.php');

        $this->assertStringContainsString('<article class="catalog-card', $card);
        $this->assertStringContainsString('width="320"', $card);
        $this->assertStringContainsString('320 : 480', $card);
        $this->assertStringContainsString('loading="lazy"', $card);
        $this->assertStringContainsString('decoding="async"', $card);
        $this->assertStringContainsString('<x-cover-release-list', $card);
        $this->assertStringContainsString('fetchpriority="high"', $card);
        $this->assertStringContainsString('srcset=', $card);
        $sources = $this->resource('views/movies/partials/sources.blade.php');
        $this->assertStringContainsString('rel="noopener noreferrer"', $sources);
        $this->assertStringContainsString('(opens in a new tab)', $sources);
    }

    public function test_movie_styles_cover_grid_list_dark_and_container_widths(): void
    {
        $stylesheet = $this->resource('css/csp-safe.css');

        $this->assertStringContainsString('.catalog-grid[data-layout="2"]', $stylesheet);
        $this->assertStringContainsString('.catalog-grid[data-layout="1"] .catalog-card', $stylesheet);
        $this->assertStringContainsString('.dark .catalog-filter-control', $stylesheet);
        $this->assertStringContainsString('@container (min-width: 62rem)', $stylesheet);
        $this->assertStringContainsString('container-type: inline-size', $stylesheet);
    }

    public function test_layout_toggle_retains_persistence_and_clear_state_labels(): void
    {
        $script = $this->resource('js/alpine/components/cover-catalog.js');

        $this->assertStringContainsString("'Comfortable list'", $script);
        $this->assertStringContainsString("'Compact grid'", $script);
        $this->assertStringContainsString('fetch(this.layoutUrl', $script);
        $this->assertStringContainsString('localStorage.setItem(this.storageKey', $script);
        $this->assertStringContainsString("route('movies.update-layout')", $this->resource('views/browse/covers.blade.php'));
        $this->assertStringContainsString('body: JSON.stringify({ layout: this.layout })', $script);
    }

    private function resource(string $path): string
    {
        return (string) file_get_contents(__DIR__."/../../resources/{$path}");
    }
}
