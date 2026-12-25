# NNTmux API v2 Specification

Code-first reference for the JSON API under `/api/v2`.

All JSON response keys use camelCase, including `total`, `categoryName`, `imdbId` and `tvAirDate`. The API returns only the camelCase spelling. Request parameter names, URL paths and error code values are unchanged. For example, `endpoints.getNzb.path` is `/api/v2/getnzb` and `endpoints.getNzb.authenticationRequired` is true.

See the [API v2 developer guide](api-v2/README.md) for the Newznab migration map, implementation changes, C# client, OpenAPI schema and Postman collection.

## Authentication and Rate Limits

- `GET /capabilities` is public.
- Other endpoints accept Bearer authentication or the existing `api_token` parameter. Conflicting credentials return HTTP 400.
- Track the short-term throttle with `X-RateLimit-Limit` and `X-RateLimit-Remaining`.
- `POST /nzbadd` is intentionally exempt from route-level rate limiting and API request quotas, and uploads are not recorded as API usage. Authentication and posting privileges still apply.
- Daily quota: each role allows `apirequests` requests in a rolling 24 hours. Every authenticated request to a quota-counted endpoint (all except `capabilities` and `nzbadd`) is checked and recorded in one atomic step, so a user at exactly the limit is rejected and parallel requests cannot share the last slot. A request counts once it passes authentication, even if its parameters are then rejected.
- `/getnzb` also enforces the role's `downloadrequests` allowance; a user who has used it gets `429 Download limit reached`.
- Controller-level auth errors return a JSON error envelope:

```json
{
  "error": "Missing parameter (api_token)",
  "status": 400,
  "code": "missing_parameter",
  "retryable": false
}
```

Common auth/rate-limit statuses:

| HTTP | Error |
|---:|---|
| 400 | `Missing parameter (api_token)` |
| 401 | `Incorrect user credentials` |
| 403 | `Account suspended` |
| 429 | `Request limit reached` |
| 429 | `Too many concurrent requests, retry shortly` (another request for the same user held the quota lock for over 5 seconds) |

## Common Query Parameters

| Parameter | Type | Default | Notes |
|---|---|---:|---|
| `api_token` | string | - | Alternative to a Bearer header. |
| `query` or `id` | string | omitted | Search text. Conflicting aliases return 400. |
| `limit` | int | `250` | Rows per page. Values above `500` are capped at `500`; `0`, negative or non-integer values return JSON `400`. The server's actual default and cap are reported in `/capabilities` `limits` (`API_DEFAULT_LIMIT` / `API_MAX_LIMIT`). |
| `offset` | int | `0` | Zero-based pagination offset. Negative or non-integer values return JSON `400`. |
| `cat` | csv string | `-1` | Category filter; `TV_WEBDL` auto-add can apply when `TV_HD` is requested. |
| `group` | string | `-1` | Usenet group filter (where supported). |
| `minage` | int | `0` | Minimum posting age in days. |
| `maxage` | int | `-1` | Max post age in days. Invalid values return JSON `400`. |
| `minsize` | int | `0` | Min release size in bytes. |
| `maxsize` | int | `0` | Maximum release size in bytes. |
| `cursor` | string | omitted | Empty for first cursor page. |
| `include` | csv string | omitted | Any of `media`, `artwork`, `availability`. Also accepted on details. |
| `sort` | string | `posted_desc` | `cat|name|size|files|stats|posted` + `_asc|_desc`. |

Only `cat` accepts a list (`cat[]=2000&cat[]=5030`). Any other parameter sent as
an array (for example `id[]=ubuntu`) returns JSON `400` (`Parameter id has an
unsupported type`) before the request is counted.

Zero disables each size or age bound. Sizes are inclusive 64-bit byte counts. Ages use the Usenet post date and whole days of 86,400 seconds, with a maximum input of 100,000 days. The legacy value `maxage=-1` also disables that bound. Reversed active ranges return 400. Filtering precedes counting and paging. Discover effective limits on this site through `/capabilities`.

Text search with `sort=name_asc|name_desc` orders by name across the 2,000 most
recent matches (after all filters); `total` is capped at that number, so paging
never goes past what the ordering covers.

## Search and browse

All six search paths accept GET or QUERY. Omit selectors to browse recent releases on all except anime. Explicit category filters override browse defaults.

| Path | Additional selectors | Default browse category |
|---|---|---|
| `/search` | `group` | All allowed |
| `/tv` | `vid` (local), `tvdbid`, `tvmazeid`, `rid` (TVRage), `traktid`, `tmdbid`, `imdbid`, `season`, `episode` or `ep`, `airdate` | 5000 |
| `/movies` | `imdbid`, `tmdbid`, `traktid`, `year` | 2000 |
| `/audio` | `group`, `artist`, `album`, `year` | 3000 |
| `/books` | `group`, `author`, `title` | 7000 |
| `/anime` | `anidbid`, `anilistid` | Requires an ID or text |

External IDs take precedence over text. A missing match yields an empty page. IMDb accepts digits with or without `tt`. For TV, supply a title or show ID with episode filters. Season 0 selects specials. Season-only show lookups include linked packs named with a season token such as `S02` or `Season.2`. Send `airdate=YYYY-MM-DD` separately from season and episode, or use the legacy `season=YYYY&ep=MM/DD`. Years on movies and audio have four digits. Structured music and book filters narrow linked metadata, with up to 2,000 matching metadata IDs considered. Releases without linked metadata may require a generic title search.

## Reading pages and releases

Each page includes `total`, `results`, flat quota fields, `pagination` and `usage`.

```json
{
  "pagination": {
    "total": 85, "offset": 0, "limit": 50, "returned": 50,
    "hasMore": true, "nextOffset": 50, "nextCursor": null
  },
  "usage": {
    "requests": {"used": 10, "limit": 1000, "remaining": 990},
    "downloads": {"used": 2, "limit": 100, "remaining": 98}
  }
}
```

Follow `nextOffset` for offset paging. For cursor paging start with `cursor=`, URL-encode each opaque `nextCursor` and keep every filter, include and page size unchanged. Stop at null. A nonzero offset with a cursor returns 400. Restart on `invalid_cursor` and skip previously seen GUIDs. For periodic sync start a new newest-first search each run and overlap pages to tolerate inserts.

Use a single release model for `results[]` and `GET /details?id=GUID`.

| Field | Meaning |
|---|---|
| `guid`, `title`, `group`, `mediaType` | Stable release key, display title, nullable Usenet group and media classification |
| `publishedAt`, `indexedAt` | UTC ISO 8601 posting and indexing times, nullable |
| `sizeBytes` | Nullable 64-bit integer |
| `categories` | Primary subcategory (`id`, `name`) and parent (`parentId`, `parentName`). Names can be null. |
| `categories.subcategories`, `categoryIds` | For releases with multiple subcategories, these lists contain all assigned subcategories as `{id, name}` objects and numeric IDs respectively, primary first. The parent is separate. |
| `identifiers` | Applicable provider IDs. IMDb uses a tt-prefixed string, others are integers. Unknown values can be null. |
| `tv` | Nullable `season`, `episode`, `episodeTitle` and `airDate` for TV and anime |
| `links` | Token-free `details`, `download` and `web` URLs. Legacy `url` on results and `link` on details still contain a token. |
| `include=media` | Applicable `movie`, `music`, `book` or `anime` object with nullable metadata |
| `include=availability,artwork` | Nullable boolean `availability.nfo`, `preview` and `password`, plus nullable `artwork.cover` |

```bash
curl -fsS -H "Authorization: Bearer $NNTMUX_TOKEN" "$NNTMUX_URL/api/v2/search?limit=50&cursor="
curl -fsS -H "Authorization: Bearer $NNTMUX_TOKEN" "$NNTMUX_URL/api/v2/details?id=$GUID"
curl -fsS -H "Authorization: Bearer $NNTMUX_TOKEN" "$NNTMUX_URL/api/v2/getnzb?id=$GUID" -o release.nzb
```

Check for `application/x-nzb` on a successful grab. A grab consumes quota. Redact the token-bearing `X-DNZB-Failure` response header. Avoid blindly replaying downloads or uploads.

## Errors

Use HTTP status and `code` for control flow. Keep `error` for display. Validation can include `parameter`. Retry temporary failures only with bounded backoff. Respect `Retry-After` and `retryAfter` (seconds) when available. A rolling quota may require waiting hours.

| HTTP | Codes |
|---|---|
| 400 | `missing_parameter`, `invalid_parameter`, `invalid_cursor` |
| 401 / 403 | `invalid_credentials`, `account_disabled`, `insufficient_privileges` |
| 404 / 409 | `release_not_found`, `nzb_not_found`, `duplicate_nzb` |
| 413 / 415 | `request_too_large`, `unsupported_media_type` |
| 429 | `rate_limit_exceeded`, `request_limit_reached`, `download_limit_reached`, `concurrent_requests` |
| 503 | `search_unavailable` |

Other JSON failures can return `request_failed`. Proxies can return non-JSON errors.

## HTTP QUERY Method (RFC 10008)

The read-only search endpoints also accept the HTTP `QUERY` method, which carries
the filters in a JSON request body instead of the URL. This avoids URL-length limits
for long filter sets. Existing `GET` clients do not need to change.

Endpoints that accept `QUERY`: `/search`, `/tv`, `/movies`, `/audio`, `/books`,
`/anime`, `/details` (and `/api/v1/api` for read-only `t` functions, see the v1
API help page). `/getnzb`, `/nzbadd` and `/capabilities` do not accept `QUERY`
and return `405`.

```bash
curl -X QUERY https://<host>/api/v2/search \
  -H 'Content-Type: application/json' \
  -d '{"api_token":"<token>","id":"ubuntu","cat":[2000,5030],"limit":50,"sort":"posted_desc"}'
```

The parameters, results, quotas, rate limits and errors are the same as the
equivalent `GET` request.

### Body contract

- `Content-Type` must be exactly `application/json` (optionally `; charset=utf-8`).
  Other types, including `+json` variants and form bodies, return `415`.
- The body must be a JSON object, at most 8,192 bytes (`API_QUERY_MAX_BODY_BYTES`).
- Values must be strings or numbers. `cat` may also be a JSON array of strings or
  numbers; `[2000, 5030]` is the same as `"2000,5030"`. `null`, booleans, nested
  objects and arrays for other parameters return `400`.
- An empty string (`"id": ""`) behaves exactly like an empty URL parameter (`?id=`).
- Parameter names may contain only letters, digits and underscores (max 32
  characters). At most 64 parameters are accepted (URL and body combined).
- Parameters may also be sent in the URL, but the same parameter must not appear in
  both the URL and the body (`400`).

### Status codes specific to QUERY

| HTTP | Source | Meaning |
|---:|---|---|
| 400 | app | Malformed JSON, non-object body, unsupported value type, invalid or duplicate parameter |
| 405 | app | Endpoint does not accept `QUERY` |
| 411 | web server | No `Content-Length` (deployment policy of the bundled nginx config) |
| 413 | app / web server | Body over 8,192 bytes (app) or 10,000 bytes or more (web server) |
| 415 | app | `Content-Type` is not `application/json` |

### Caching and discovery

- `QUERY` responses are sent with `Cache-Control: private, no-store`: they contain
  per-user quota data and token-bearing download links.
- Responses of QUERY-capable endpoints include `Accept-Query: application/json`.
  `OPTIONS` on those endpoints returns `204` with `Allow` and `Accept-Query`.
- CORS preflights for `QUERY` are allowed, and `Accept-Query` and `Allow` are
  exposed to browser clients.

### Cursor pagination

A search cursor is bound to the endpoint and to the effective filters (URL and body
combined, after normalization), not to the HTTP method. A cursor obtained with `GET`
can therefore continue with `QUERY` when the filters are the same. A cursor used with
different filters, a different sort or on another endpoint returns `400`.

### Web-server body limit (operators)

Laravel decodes the JSON body before any middleware runs, so the app limit is a
contract limit. The resource limit belongs in the web server. It must cover both
`/api/v1/api` and the v2 search paths without lowering the 100m limit that `POST`
NZB uploads need. The bundled `docker/8.6/nginx.conf` does this:

```nginx
map "$request_method:$http_content_length" $nntmux_query_body_status {
    default             0;
    "~^QUERY:$"         411;  # deployment policy: QUERY must declare Content-Length
    "~^QUERY:\d{5,}$"   413;  # 10000 bytes or more
}
# in server {}:
if ($nntmux_query_body_status = 411) { return 411; }
if ($nntmux_query_body_status = 413) { return 413; }
```

The `411` rule is a deployment policy, not an RFC 10008 requirement. HTTP/2 clients
may legitimately omit `Content-Length`, and browser JavaScript cannot set it. Only
keep the rule if every proxy hop into nginx forwards the length; without it,
`client_max_body_size` and the app limit still apply.

Apache equivalent. `LimitRequestBody` allows exactly N bytes, so `9999` matches
nginx's "10,000 or more is rejected". This rule limits size only and does not
require `Content-Length`:

```apache
<If "%{REQUEST_METHOD} == 'QUERY'">
    LimitRequestBody 9999
</If>
```

### Before enabling QUERY in production

Test with a production-equivalent proxy setup first:

- The CDN/WAF (for example Cloudflare) forwards `QUERY` with its body intact and does
  not block the method. Most CDNs do not cache non-`GET` requests by default.
- CORS preflights work through the CDN.
- The QUERY body limit applies at every layer, for both `/api/v1/api` and the v2 paths.
- The real browser → CDN → origin path, including `fetch` over HTTP/2, delivers
  `Content-Length` to nginx; otherwise drop the `411` rule.
- Run these checks on the nginx/Apache versions actually deployed.

## Add NZB

- `POST /nzbadd`
- Auth: required; the user must have posting privileges (`can_post`)
- Content type: `multipart/form-data`

Fields:

| Field | Required | Notes |
|---|---|---|
| `api_token` | conditional | Required without a Bearer header. |
| `nzb` | yes | Valid `.nzb` file staged for deferred import. |
| `nfo` | no | `.nfo` file with any safe basename, maximum 65,535 bytes. |
| `cat` | no | Echoed as response metadata; it does not affect import categorization. |

When `nfo` is supplied, its basename does not need to match the NZB basename.
The request is atomic: both files are validated before staging in an isolated
upload directory, and a partial write is rolled back.

NZB-only example:

```bash
curl -X POST -F "api_token=<token>" -F "nzb=@Release.nzb" https://<host>/api/v2/nzbadd
```

Paired example:

```bash
curl -X POST -F "api_token=<token>" -F "cat=5040" -F "nzb=@Release.nzb" -F "nfo=@scene-info.nfo" https://<host>/api/v2/nzbadd
```

Successful staging returns HTTP `201`:

```json
{
  "success": true,
  "status": "staged",
  "name": "Release",
  "category": "5040",
  "files": {
    "nzb": { "filename": "Release.nzb", "type": "nzb" },
    "nfo": { "filename": "scene-info.nfo", "type": "nfo" }
  }
}
```

Staging does not synchronously create a release. Import the NZB files first,
then import their paired NFO files using the manifest identity recorded by the
NZB importer:

```bash
php artisan nntmux:import-nzbs --folder=/path/to/NZB_UPLOAD_FOLDER
php artisan nntmux:import-nfos --folder=/path/to/NZB_UPLOAD_FOLDER
```

The NFO importer replaces an existing NFO for the resolved release. Add
`--delete` to remove successfully imported NFO payloads or `--delete-failed`
to remove payloads that cannot be linked. NZB-only responses set `files.nfo`
to `null`.
