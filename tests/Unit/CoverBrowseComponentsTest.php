<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class CoverBrowseComponentsTest extends TestCase
{
    public function test_all_cover_pages_share_one_layout_card_and_release_list(): void
    {
        $views = __DIR__.'/../../resources/views/';
        foreach (['movies', 'books', 'music', 'console', 'games'] as $page) {
            $view = (string) file_get_contents($views.$page.'/index.blade.php');
            $this->assertStringContainsString("@extends('browse.covers'", $view, $page);
            $this->assertStringNotContainsString('@foreach', $view, $page);
        }

        $catalog = (string) file_get_contents($views.'browse/covers.blade.php');
        $this->assertStringContainsString('<x-cover-results-toolbar', $catalog);
        $this->assertStringContainsString('<x-cover-card', $catalog);
        $this->assertStringContainsString('<x-release-bulk-actions />', $catalog);
        $this->assertStringContainsString('<x-cover-release-list', (string) file_get_contents($views.'components/cover-card.blade.php'));
        $this->assertStringContainsString("@include('browse.partials.release-item'", (string) file_get_contents($views.'components/cover-release-list.blade.php'));
    }

    public function test_basket_keeps_its_specific_bulk_actions(): void
    {
        $cart = file_get_contents(__DIR__.'/../../resources/views/cart/index.blade.php');

        $this->assertStringContainsString('release-bulk-actions__button', $cart);
        $this->assertStringContainsString('nzb_multi_operations_download_cart', $cart);
        $this->assertStringNotContainsString('<h5', $cart);
    }

    public function test_page_heroes_sit_above_content_panels_instead_of_inside_them(): void
    {
        foreach (glob(__DIR__.'/../../resources/views/{*,*/*}.blade.php', GLOB_BRACE) ?: [] as $view) {
            if (str_contains($view, '/admin/') || str_contains($view, '/components/')) {
                continue;
            }

            $this->assertDoesNotMatchRegularExpression(
                '/<div class="[^"]*surface-panel[^"]*"[^>]*>\s*(?:@php.*?@endphp\s*)?<x-page-header/s',
                (string) file_get_contents($view),
                basename(dirname($view)).'/'.basename($view),
            );
        }

        $this->assertStringNotContainsString('<x-breadcrumb', (string) file_get_contents(__DIR__.'/../../resources/views/search/index.blade.php'));
    }
}
