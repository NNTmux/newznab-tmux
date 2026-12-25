# NNTmux API v2 developer guide

Use this guide to implement a native JSON indexer for Prowlarr, Sonarr, Radarr, Lidarr or Readarr. The [API reference](../nntmux_api_v2.md) covers the full request and response contract. The signed-in page at `/apiv2help` helps users configure a client and try searches.

## Building a native indexer

Implement a JSON provider for the application. Existing Newznab integrations can continue using v1 until the provider is installed. The v2 paths below are relative to `https://<host>/api/v2`.

1. Discover features with public `GET /capabilities`. Check `api.version`, `endpoints`, `limits` and the categories available on this site. Save the ETag and send it in `If-None-Match` for later checks. Reuse your cached document on HTTP 304.
2. Set `Authorization: Bearer <token>` on authenticated requests to this site. Verify credentials with `GET /search?limit=1`. Redact credentials and legacy download URLs in logs.
3. Choose a path and filters from `endpoints`. Read `results` as an array even when empty. Deduplicate on the site's release GUID. Fetch details only when needed.
4. Download one NZB using `links.download` with the same authorization. Check the origin before attaching credentials and stream the successful response to the download client.

| Newznab use | API v2 request | Consumer |
|---|---|---|
| `t=caps` | `/capabilities` | All providers |
| `t=search&q=ubuntu` | `/search?query=ubuntu&minage=1&maxsize=8589934592` | Prowlarr |
| `t=tvsearch` | `/tv?tvdbid=121361&season=2&episode=3` | Sonarr |
| Daily show | `/tv?query=Daily%20Show&airdate=2025-11-10` | Sonarr |
| `t=movie` | `/movies?tmdbid=157336&year=2014&include=media` | Radarr |
| `t=music` | `/audio?artist=Pink%20Floyd&album=The%20Wall&include=media` | Lidarr |
| `t=book` | `/books?author=Isaac%20Asimov&title=Foundation&include=media` | Readarr |
| `t=details` | `/details?id=GUID&include=media,availability,artwork` | Single release |
| `t=get` | `/getnzb?id=GUID` | NZB stream |

## Changes for existing v2 clients

Use camelCase for all JSON response keys, including nested objects. Request names and URLs are unchanged. For example, send `tvdbid` in the query and read `tvdbId` or `identifiers.tvdb` from the release.

| Existing input or result | Native implementation |
|---|---|
| `api_token` | Prefer an Authorization header. Both credential forms share the same throttle and request quota. |
| Search text in `id`, TV episode in `ep` | Use `query` and `episode`. Keep `id` for the GUID on details and downloads. Conflicting aliases return 400. |
| TV and movie searches | Omit selectors to browse recent releases. IDs take precedence over titles. For season packs omit the episode. For specials use season zero. |
| `maxage` and `minsize` | Add `minage` in days and `maxsize` in bytes. Apply all filters on the initial request and keep them unchanged when paging. |
| RSS item attributes or flat JSON properties | Read `categories`, `identifiers`, `mediaType`, `group`, `sizeBytes` and `tv` from the same release model for search and details. |
| `added` and `usenetDate` | Parse `indexedAt` and `publishedAt` as nullable UTC timestamps. |
| Search `url`, details `link` and the Newznab enclosure | Use token-free `links.download` and authenticate the request. `links.details` returns JSON and `links.web` opens the release page. |
| `total` and flat quota fields | Follow `pagination.nextCursor` or `pagination.nextOffset`. Check `usage.requests` and `usage.downloads` separately. |
| Error text | Branch on HTTP status and `code`. Check `retryable` and honor `Retry-After` when present. |

Request `include=media,artwork,availability` only when needed. Treat missing optional objects and nulls as unknown. For example, this excerpt from a movie result uses a string for IMDb to preserve leading zeros, a number for TMDB and a 64-bit byte count.

```json
{
  "guid": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
  "title": "Example.Movie.2014.1080p",
  "mediaType": "movie",
  "sizeBytes": 4294967296,
  "publishedAt": "2024-11-20T10:00:00Z",
  "identifiers": {"imdb": "tt0816692", "tmdb": 157336, "trakt": null},
  "movie": {"title": "Interstellar", "year": 2014},
  "links": {
    "details": "https://example.com/api/v2/details?id=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
    "download": "https://example.com/api/v2/getnzb?id=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
    "web": "https://example.com/details/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
  }
}
```

## Developer resources

- **OpenAPI 3.2** — Sign in with a verified account and open `/apiv2help/openapi` on your server to download the generated schema with that installation's URL and limits. Use tooling that supports the HTTP QUERY method.
- **[Postman collection](nntmux_api_v2.postman_collection.json)** — Set `baseUrl` to your site root and `apiToken` locally. Inspect saved JSON examples for each application. Run **Start cursor** before **Continue cursor**. Set `guid` from a result before requesting details. Run downloads and uploads individually to avoid consuming grabs or staging unwanted files. The signed-in download path is `/apiv2help/postman`.
- **[C# client](NNTmuxClient.cs)** — Replace Program.cs in a .NET 8 console project with the sample. Set `NNTMUX_URL` to the site root and `NNTMUX_TOKEN` to your token. The signed-in download path is `/apiv2help/sample`.

```bash
dotnet run
dotnet run -- "movies?tmdbid=157336&include=media"
dotnet run -- download GUID release.nzb
```

## Server implementation and verification

- [ApiV2Contract](../../app/Services/Api/V2/ApiV2Contract.php) defines discovery and drives the [OpenAPI schema](../../app/Services/Api/V2/ApiV2Schema.php). Keep advertised identifiers, filters and methods aligned with the routes and request validation.
- [NormalizeApiV2Input](../../app/Http/Middleware/NormalizeApiV2Input.php) resolves aliases before throttling, auditing and cursor validation. Equivalent GET and QUERY inputs share cursors.
- [ApiReleaseFilters](../../app/Services/Api/V2/ApiReleaseFilters.php) supplies index and SQL constraints before counting and pagination. Structured music and book searches check candidates against the requested metadata columns.
- [ApiV2Presenter](../../app/Services/Api/V2/ApiV2Presenter.php) adds typed fields after shared row caching. [ReleaseMetadata](../../app/Services/Api/V2/ReleaseMetadata.php) loads optional metadata in a batch. Keep credentials and user quotas out of shared caches.

Run the [request matrix](../../tests/Feature/ApiRequestMatrixTest.php) with `./vendor/bin/phpunit tests/Feature/ApiRequestMatrixTest.php`. For a provider, verify empty and multi-page searches, missing identifiers, invalid cursors, throttling and a streamed NZB. A live download consumes a grab.
