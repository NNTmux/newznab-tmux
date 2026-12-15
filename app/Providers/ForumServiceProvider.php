<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Forum\Category;
use App\Models\Forum\Post;
use App\Models\Forum\Thread;
use App\Policies\CategoryPolicy;
use App\Policies\ForumPolicy;
use App\Policies\PostPolicy;
use App\Policies\ThreadPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

final class ForumServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(Category::class, CategoryPolicy::class);
        Gate::policy(Thread::class, ThreadPolicy::class);
        Gate::policy(Post::class, PostPolicy::class);
        Gate::define('moderate-forum', [ForumPolicy::class, 'moderate']);
        View::composer('forum.partials.bulk', function ($view): void {
            if ($view->getData()['kind'] === 'thread') {
                $view->with('destinations', Category::where('accepts_threads', true)->orderBy('_lft')->get());
            }
        });
        $this->loadTranslationsFrom(lang_path('vendor/forum'), 'forum');
    }
}
