<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Content;
use Illuminate\Support\Facades\Cache;

/**
 * Drops the cached sidebar links whenever a content row changes, so an edit shows up on
 * the next page load. Writes that skip model events (bulk updates) must forget
 * Content::USEFUL_LINKS_CACHE_KEY themselves.
 */
class ContentObserver
{
    public function saved(Content $content): void
    {
        Cache::forget(Content::USEFUL_LINKS_CACHE_KEY);
    }

    public function deleted(Content $content): void
    {
        Cache::forget(Content::USEFUL_LINKS_CACHE_KEY);
    }
}
