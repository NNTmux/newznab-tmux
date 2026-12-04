# Project rules index

Path-scoped and standing agent rules for NNTmux. Hand-written entries live here; Boost may also write under `.ai/rules/boost/` when scoped guidelines are enabled.

| Glob | File | Summary |
|------|------|---------|
| `**` | [command-execution.md](./command-execution.md) | Host WSL commands overrule Boost Sail “must use Sail” |
| `database/migrations/*cbp*` | [migrations.md](./migrations.md) | Keep `CBP_STORAGE_MIGRATION_EXECUTE` false after maintenance |
| `app/Console/Commands/OptimizeCbpStorage.php` | [migrations.md](./migrations.md) | Keep `CBP_STORAGE_MIGRATION_EXECUTE` false after maintenance |
| `**` | [git-workflow.md](./git-workflow.md) | Agents never commit or push; stage task files only; final replies require a change summary, file list, and a linked temporary Markdown file containing the complete diff |
| `app/Services/TvProcessing/**` | [tv-processing.md](./tv-processing.md) | Provider errors never become ShowNotFound; local relink before API retries; title-normalized show matching |
| `app/Services/{TmdbClient,TraktService,TvMazeClient,TvdbClient}.php` | [tv-processing.md](./tv-processing.md) | Only 404/empty is a miss; throw `TvProviderException` otherwise |
| `app/Services/{MovieService,MoviesProcessor}.php` | [movie-processing.md](./movie-processing.md) | Cache raw provider data and validate per release; normalized title comparison; TMDB translations for German titles |
| `app/Services/{TraktService,TvdbClient}.php` | [movie-processing.md](./movie-processing.md) | Movie lookups: Trakt title search with aliases, TVDB as last search and gap-filler |
| `app/Services/{OmdbClient,MdbListClient}.php` | [movie-processing.md](./movie-processing.md) | Rotten Tomatoes score from MDBList then OMDb; never blank a stored score; failures are not misses |
| `app/Console/Commands/{RelinkLocalTvEpisodes,RepairTvReleaseLinks,ReprocessUnmatchedTvReleases,ReprocessMissingEpisodes}.php` | [tv-processing.md](./tv-processing.md) | Local relink first, API requeue last |
| `app/Services/Tmux/**` | [tmux.md](./tmux.md) | Glyphs as `\u{}` escapes; session-scoped look, never `set -g`; server version from `#{version}`; worker-reported pane state |
| `config/tmux.{php,conf}` | [tmux.md](./tmux.md) | `tmux.conf` only loads when NNTmux starts the server; look lives in `config/tmux.php` `theme` |
| `app/{Services/RedisMonitorService,Support/TerminalFrame}.php` | [tmux.md](./tmux.md) | Self-redrawing panes draw through `TerminalFrame` and measure the terminal on every draw |
| `app/Services/Trending/**` | [trending.md](./trending.md) | One ranking in `TrendingService`; roll-up before the hourly download-log prune; daily totals hold no user ids; `day` is a string |
| `{routes/console.php,app/Http/Controllers/Api/RSS.php,resources/views/partials/trending-chart.blade.php}` | [trending.md](./trending.md) | Keep the roll-up inside the cleanup closure; feeds only list releases of the titles they are given |
| `app/Http/Controllers/{RssController.php,Api/RSS.php}` | [rss-feeds.md](./rss-feeds.md) | `num` is the item count and feeds have no offset; ids first, then join; time-only feed caches; auth and quota through the API services |
| `app/Services/Categorization/**` | [categorization.md](./categorization.md) | Categorizers get names with dots turned into spaces; JAV codes: curated labels anywhere, any code only in adult groups |
| `app/{Models/{User,UserRoleHistory},Observers/UserServiceObserver}.php` | [role-stacking.md](./role-stacking.md) | Pending role always starts at `rolechangedate`; `User::syncPendingRoleSchedule()` alone moves queued dates; no nested save in the `updated` event |
| `app/Console/Commands/{ManageRoleStacking,RepairStackedRoleActivations}.php` | [role-stacking.md](./role-stacking.md) | Change the expiry through the model so the queue follows; `role:manage sync-pending` fixes old rows |

Before editing, also `grep -rin 'keyword' .ai/rules` for related notes.
