---
paths:
  - 'app/Http/Controllers/{RssController.php,Api/RSS.php}'
---

# RSS feeds

Applies to `App\Http\Controllers\RssController` and `App\Http\Controllers\Api\RSS`.

## `num` is the item count, and feeds have no offset

As in newznab plus, `num` is how many items a feed returns (default and maximum `RSS::MAX_FEED_ITEMS`, 100) and every feed starts at the newest release. `limit` is an older NNTmux alias for `num`. An earlier refactor read `num` as an offset, so clients sending `num=100` silently lost the newest 100 releases. Do not add an offset parameter: one page per feed also keeps one cache entry per feed.

## Pick release ids first, then join

Every feed query selects ids from `releases` (plus the user's list or cart) with the `ORDER BY r.postdate DESC LIMIT`, and only then joins categories, groups and media tables for those ids (`hydrateReleases()`). Joining before the `LIMIT` makes MariaDB start from `categories` and sort every release of the requested categories. Keep `ORDER BY r.postdate DESC` without an `id` tie-break: the tie-break stops the postdate indexes from serving the sort.

The Watchlist feed always carries a `LIMIT` because a followed show can match over 100,000 releases. Skip empty IMDb IDs so they cannot match every unidentified release.

## The search index's empty answer is not trusted

The search drivers return no ids both for "nothing matches" and for a failed query. `getRss()` therefore runs the SQL id query whenever the index returns nothing, and never caches the index's empty answer on its own.

## Release updates use time-based feed caching

Feed rows are cached under `rss:` keys for `nntmux.cache_expiry_medium` minutes and deliberately ignore `releases:cache_version`: a bump would rebuild every feed each time any release changes. The cart feed is never cached.

## Hidden categories apply to every feed except the cart

`getRss()`, like the Watchlist and trending feeds, takes the categories hidden from the user (`User::getCachedCategoryExclusionById()`) and applies them in both the search-index criteria and the SQL id query. The id query text, with the sorted exclusion list in it, is the cache key, so users who may see different releases never share cached rows. Never cache feed rows under a key that leaves the exclusions out. The cart feed ignores exclusions, as the cart page does.

## Feed items need the columns the description is built from

`XML_Response::writeRssCdata()` builds covers from `musicinfo_id` / `consoleinfo_id` / `bookinfo_id` and the NFO link from `nfostatus`. A column missing from the hydrate query reads as null and the cover or link silently disappears. `o=json` returns the same items through `XML_Response::returnArray()`.

## Authentication and quota go through the API services

`RssController::userCheck()` uses `ApiUserResolver::v1()` and `ApiUsageService::reserve()` / `statistics()`, the same as the API. Do not add per-request queries or a `users` update there; the last-access update is the throttled `UpdateUserApiAccess` job.

## Tests

`tests/Feature/RssFeedQueryTest.php` runs the feed SQL on SQLite by registering `CONCAT`, `FIELD` and `FIND_IN_SET` as PDO functions. Watchlist `airdate` filters only the TV branch.

## One personal Watchlist feed
Keep /rss/watchlist and the web release tab on WatchlistReleaseQuery. Limit each media branch before combining and applying one global feed limit. WatchlistItem writes rotate only the owner’s feed cache key. The retired movie and show feed URLs return HTTP 410.
