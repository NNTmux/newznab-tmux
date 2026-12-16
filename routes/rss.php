<?php

/*
|--------------------------------------------------------------------------
| RSS Routes
|--------------------------------------------------------------------------
|
| RSS feed routes
| Note: Authentication is handled manually in the controller via userCheck()
|       method which validates the api_token parameter.
|
*/

use App\Http\Controllers\RssController;
use App\Http\Controllers\RssHealthController;

Route::get('health', RssHealthController::class);

Route::middleware('apiRateLimit')->group(function (): void {
    Route::match(['GET', 'POST'], 'watchlist', [RssController::class, 'watchlistRss'])->name('rss.watchlist');
    Route::match(['GET', 'POST'], '{retired}', static fn () => response('This feed has retired. Update your subscription from Watchlist.', 410))
        ->whereIn('retired', ['myshows', 'mymovies']);
    Route::get('full-feed', [RssController::class, 'fullFeedRss']);
    Route::post('full-feed', [RssController::class, 'fullFeedRss']);
    Route::get('cart', [RssController::class, 'cartRss']);
    Route::post('cart', [RssController::class, 'cartRss']);
    Route::get('category', [RssController::class, 'categoryFeedRss']);
    Route::post('category', [RssController::class, 'categoryFeedRss']);
    Route::get('trending-movies', [RssController::class, 'trendingMoviesRss']);
    Route::post('trending-movies', [RssController::class, 'trendingMoviesRss']);
    Route::get('trending-shows', [RssController::class, 'trendingShowsRss']);
    Route::post('trending-shows', [RssController::class, 'trendingShowsRss']);
});
