# Trending movies and TV

The trending pages (`/trending-movies`, `/trending-tv`) and feeds (`/rss/trending-movies`, `/rss/trending-shows`) all get their chart from `App\Services\Trending\TrendingService`. Do not add another ranking query to a controller or to `Api\RSS`.

## Roll-up runs before the download log is pruned

`user_downloads` is pruned after one day by the hourly `cleanup-api-request-logs` closure in `routes/console.php`. `TrendingRollupService::rollUp()` is called in that same closure, before the delete, so the first run after midnight still sees all of the previous day. Do not move it into its own schedule entry (ordering would then depend on file order) and do not lengthen the raw log's retention: `RssController::userCheck()` and the profile download list assume one day of rows.

The roll-up never lowers a stored total (max-merge in PHP, because SQLite has no `GREATEST`). A day that is being pruned therefore keeps the highest count ever seen.

## `trending_daily_stats` holds no user ids

It stores per-title totals per calendar day (`users` = distinct users that day). The 7 and 30 day charts add those up, so a user counts once per title per day; never label that number "unique users" for the whole range.

- `day` is a `Y-m-d` string in the app timezone and is not cast to a date: Eloquent would write `Y-m-d 00:00:00` on SQLite and break the unique key.
- Day bounds are computed in PHP and bound as parameters. Do not use SQL `NOW()`/`CURDATE()` on `user_downloads.timestamp`.
- `media_id` is `movieinfo.id` for movies, joined through `imdbid` (`releases.movieinfo_id` can be empty beside a valid imdbid), and `videos.id` for shows (`videos.type = 0`).

## Visibility is applied when reading

The roll-up counts every download in the movie or TV category range. `TrendingService::top()` then drops titles with no release the viewer may see (excluded categories, password setting; feeds use `showPasswordsForRss()`). The cached chart stores cover paths relative to `/covers/`, never absolute URLs.

## Feeds

`Api\RSS::getTrendingMoviesRss()` / `getTrendingShowsRss()` only list the newest releases of the titles they are given. That SQL is MySQL-only (`FIELD()`, `CONCAT()`), so `TrendingPagesTest` replaces the `RSS` instance and asserts the titles passed in.
