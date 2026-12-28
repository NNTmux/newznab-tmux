<?php

return [
    'db_name' => env('DB_DATABASE', 'nntmux'),
    'items_per_page' => env('ITEMS_PER_PAGE', 50),
    'items_per_cover_page' => env('ITEMS_PER_COVER_PAGE', 20),
    'max_pager_results' => env('MAX_PAGER_RESULTS', 125000),
    'echocli' => env('ECHOCLI', true),
    'rename_par2' => env('RENAME_PAR2', true),
    'rename_music_mediainfo' => env('RENAME_MUSIC_MEDIAINFO', true),
    // PreDB sources whose filename is never used to match releases (comma-separated, case-insensitive).
    'predb_filename_untrusted_sources' => array_values(array_filter(array_map(
        static fn (string $source): string => strtolower(trim($source)),
        explode(',', (string) env('NN_PREDB_FILENAME_UNTRUSTED_SOURCES', 'xrel,xrelp2p'))
    ))),
    // A PreDB filename or fuzzy match is refused once this many releases already use that PreDB row.
    'predb_max_releases_per_pre' => (int) env('NN_PREDB_MAX_RELEASES_PER_PRE', 5),
    'cache_expiry_short' => (int) env('CACHE_EXPIRY_SHORT', 5),
    'cache_expiry_medium' => (int) env('CACHE_EXPIRY_MEDIUM', 10),
    'cache_expiry_long' => (int) env('CACHE_EXPIRY_LONG', 15),
    'admin_username' => env('ADMIN_USER', 'admin'),
    'admin_password' => env('ADMIN_PASS', 'admin'),
    'admin_email' => env('ADMIN_EMAIL', 'admin@example.com'),
    'crc_token' => env('CRC_TOKEN', null),
    'multiprocessing_max_child_time' => env('NN_MULTIPROCESSING_MAX_CHILD_TIME', 1800),
    'concurrency_timeout' => env('NN_CONCURRENCY_TIMEOUT'),
    // Files of an obfuscated multi-file release whose first segment is checked for an archive.
    'archive_probe_files' => (int) env('NN_ARCHIVE_PROBE_FILES', 3),
    // Season packs packed one archive set per episode: sets (first volume of each) listed per release; 1 = only the first set.
    'season_pack_archive_sets' => (int) env('NN_SEASON_PACK_ARCHIVE_SETS', 3),
    // Season packs: inner files stored in release_files (other releases keep 11).
    'season_pack_max_release_files' => (int) env('NN_SEASON_PACK_MAX_RELEASE_FILES', 30),
    // Read the release's PAR2 index to find samples, videos and archives behind obfuscated names.
    'par2_media_mapping' => (bool) env('NN_PAR2_MEDIA_MAPPING', true),
    // Articles of the PAR2 index downloaded per release.
    'par2_index_max_segments' => (int) env('NN_PAR2_INDEX_MAX_SEGMENTS', 2),
    // Mapped files whose first article is checked against the PAR2 16 KiB hash.
    'par2_verify_files' => (int) env('NN_PAR2_VERIFY_FILES', 2),
    // Cut stored (uncompressed) videos out of downloaded RAR/ZIP volumes for previews.
    'media_archive_slicing' => (bool) env('NN_MEDIA_ARCHIVE_SLICING', true),
    // Take a preview from the main video file when the release has no sample.
    'media_main_video_fallback' => (bool) env('NN_MEDIA_MAIN_VIDEO_FALLBACK', true),
    // Also fetch a chunk from the middle of a video when its opening frames are unusable.
    'media_mid_sources' => (bool) env('NN_MEDIA_MID_SOURCES', false),
    // Enable automatic MP4 tail recovery for XXX releases after a successful probe.
    'media_mp4_tail' => (bool) env('NN_MEDIA_MP4_TAIL', false),
    // Extra bytes one release may download for preview sources.
    'media_max_bytes' => (int) env('NN_MEDIA_MAX_BYTES', 16777216),
    // Bytes of the start of a video handed to ffmpeg.
    'media_sample_max_bytes' => (int) env('NN_MEDIA_SAMPLE_MAX_BYTES', 8388608),
    // Bytes fetched from the middle of a video.
    'media_mid_bytes' => (int) env('NN_MEDIA_MID_BYTES', 3145728),
    // Smallest file treated as a main video rather than a sample.
    'media_main_video_min_bytes' => (int) env('NN_MEDIA_MAIN_VIDEO_MIN_BYTES', 104857600),
    // Largest posted image downloaded whole as a release's sample picture.
    'media_image_max_bytes' => (int) env('NN_MEDIA_IMAGE_MAX_BYTES', 8388608),
    // Seconds one release may spend on preview sources after the regular downloads.
    'media_stage_max_seconds' => (int) env('NN_MEDIA_STAGE_MAX_SECONDS', 30),
    // Seconds one ffmpeg or ffprobe call may run.
    'media_ffmpeg_timeout' => (int) env('NN_MEDIA_FFMPEG_TIMEOUT', 30),
    // Threads one thumbnail ffmpeg call may use; 0 lets ffmpeg start one per core.
    'media_ffmpeg_threads' => (int) env('NN_MEDIA_FFMPEG_THREADS', 1),
    // Keyframes compared when choosing a preview frame.
    'thumbnail_frame_attempts' => (int) env('NN_THUMBNAIL_FRAME_ATTEMPTS', 4),
    // Frames with less brightness variation than this are treated as blank.
    'thumbnail_min_stddev' => (float) env('NN_THUMBNAIL_MIN_STDDEV', 12),
    // Frames darker or brighter on average than these limits are rejected.
    'thumbnail_min_luma' => (float) env('NN_THUMBNAIL_MIN_LUMA', 24),
    'thumbnail_max_luma' => (float) env('NN_THUMBNAIL_MAX_LUMA', 232),
    'stream_fork_output' => env('STREAM_FORK_OUTPUT', false),
    // NZBSPLIT uploads carry no PAR2: hold their collections until every declared [n/m] file has
    // arrived (dropped at collection_timeout_hours otherwise) and never release sample-only sets.
    'nzbsplit_require_complete_sets' => (bool) env('NN_NZBSPLIT_REQUIRE_COMPLETE_SETS', true),
    'cbp' => [
        // Bound the amount of header data retained and written in one transaction.
        'header_chunk_size' => (int) env('CBP_HEADER_CHUNK_SIZE', 500),
        // Hard limit for rows represented by a generated raw SQL statement.
        'sql_chunk_size' => (int) env('CBP_SQL_CHUNK_SIZE', 500),
        // Number of stale collections reconciled by one release-processing batch.
        'reconcile_batch_size' => (int) env('CBP_RECONCILE_BATCH_SIZE', 500),
        // Maximum flattened binary/part rows loaded while streaming an NZB.
        'nzb_stream_rows' => (int) env('CBP_NZB_STREAM_ROWS', 5000),
        // Collection ids checked for missing binaries per global release run (cursor wraps around).
        'orphan_collection_window' => (int) env('CBP_ORPHAN_COLLECTION_WINDOW', 100000),
        // Explicit maintenance-window approval for the destructive hash/key migration.
        'storage_migration_execute' => (bool) env('CBP_STORAGE_MIGRATION_EXECUTE', false),
        // Store an image posted under a name of its own ("[5/6] 00-thumbnail.jpg") in the collection
        // of the upload it was posted with, so it reaches the NZB. See CompanionImageMatcher.
        'companion_images' => (bool) env('CBP_COMPANION_IMAGES', true),
        // Rebuild uploads whose every article carries its own random subject (each article
        // otherwise becomes a one-part collection that is never released). See ObfuscatedUploadAssembler.
        'obfuscated' => [
            'enabled' => (bool) env('CBP_OBFUSCATED_ENABLED', false),
            'verify_articles' => (int) env('CBP_OBFUSCATED_VERIFY_ARTICLES', 0),
            // An upload is only assembled once no article of it arrived for this long.
            'quiet_minutes' => (int) env('CBP_OBFUSCATED_QUIET_MINUTES', 20),
            // Single-part collections one poster needs for one (file count, part count) to count as randomized.
            'min_articles' => (int) env('CBP_OBFUSCATED_MIN_ARTICLES', 50),
            // A time gap larger than this starts a new file or upload.
            'gap_minutes' => (int) env('CBP_OBFUSCATED_GAP_MINUTES', 30),
            // Held articles that saw nothing new for this long go back to the normal stale path.
            'hold_minutes' => (int) env('CBP_OBFUSCATED_HOLD_MINUTES', 360),
            // Share of an upload's parts that must be present (PAR2 repairs the rest).
            'min_completion_percent' => (float) env('CBP_OBFUSCATED_MIN_COMPLETION_PERCENT', 98),
            // Same-size files that cannot be told apart: rank (assign by posting order), drop, or skip.
            'ambiguous_policy' => (string) env('CBP_OBFUSCATED_AMBIGUOUS_POLICY', 'rank'),
            // Uploads above this many parts are left alone.
            'max_parts_per_upload' => (int) env('CBP_OBFUSCATED_MAX_PARTS_PER_UPLOAD', 250000),
            // Uploads merged per group in one release-processing run.
            'max_uploads_per_run' => (int) env('CBP_OBFUSCATED_MAX_UPLOADS_PER_RUN', 200),
        ],
    ],
    'purge_inactive_users' => env('PURGE_INACTIVE_USERS', false),
    'purge_inactive_users_days' => env('PURGE_INACTIVE_USERS_DAYS', 180),
    'mysql_search_fallback' => env('MYSQL_SEARCH_FALLBACK', false), // Disable MySQL LIKE fallback when Manticore/Elasticsearch return no results
    'api' => [
        'release_cache_ttl' => (int) env('API_RELEASE_CACHE_TTL', 600),
        'release_cache_jitter' => (int) env('API_RELEASE_CACHE_JITTER', 60),
        'release_cache_stale_ttl' => (int) env('API_RELEASE_CACHE_STALE_TTL', 900),
        'release_cache_lock_ttl' => (int) env('API_RELEASE_CACHE_LOCK_TTL', 15),
        // TV post-processing invalidates cached release results at most once per this many seconds (0 = on every linked batch).
        'release_cache_tv_bump_interval' => (int) env('API_RELEASE_CACHE_TV_BUMP_INTERVAL', 60),
        'async_audit' => (bool) env('API_ASYNC_AUDIT', true),
        'audit_queue' => env('API_AUDIT_QUEUE', 'api-audit'),
        'access_update_interval' => (int) env('API_ACCESS_UPDATE_INTERVAL', 60),
        'metrics_sample_rate' => (float) env('API_METRICS_SAMPLE_RATE', 0.01),
        // Max JSON body for HTTP QUERY API requests; nginx bounds QUERY bodies before PHP decodes them.
        'query_max_body_bytes' => (int) env('API_QUERY_MAX_BODY_BYTES', 8192),
        // Rows per search page, advertised in caps as <limits max default>; clients such as
        // Lidarr and Prowlarr page with the advertised default.
        'max_limit' => (int) env('API_MAX_LIMIT', 500),
        'default_limit' => (int) env('API_DEFAULT_LIMIT', 250),
    ],
    'block_proxy_indexer_apps' => (bool) env('BLOCK_PROXY_INDEXER_APPS', false),
    'block_proxy_indexer_app_user_agents' => env('BLOCK_PROXY_INDEXER_APP_USER_AGENTS', 'Prowlarr/,NZBHydra2'),

    // Where BlockAbusiveServices looks up the ASN of a request address: 'ip-api' (ip-api.com), 'internetdata' or 'ip2location'.
    // InternetData answers without a key; the key is optional and sent as a bearer token when set.
    'asn_lookup_provider' => env('ASN_LOOKUP_PROVIDER', 'ip-api'),
    'internetdata_api_key' => env('INTERNETDATA_API_KEY'),
    // IP2Location.io answers without a key up to 1,000 lookups a day; a free key raises that. Sent as a bearer token when set.
    'ip2location_io_api_key' => env('IP2LOCATION_IO_API_KEY'),

    // Behavioural detection of direct proxy fetches (NZBHydra2/Prowlarr) that spoof a downloader UA.
    // Combines Referer, UA-pair, download/search ratio, and IP-correlation signals into a score; blocks
    // only when the score meets the threshold, so legitimate redirected grabs are left untouched.
    'proxy_detection_enabled' => (bool) env('PROXY_DETECTION_ENABLED', false),
    'proxy_detection_threshold' => (int) env('PROXY_DETECTION_THRESHOLD', 50),
    'proxy_detection_window_seconds' => (int) env('PROXY_DETECTION_WINDOW_SECONDS', 3600),
    'proxy_detection_ratio_min' => (float) env('PROXY_DETECTION_RATIO_MIN', 0.8),
    'proxy_detection_min_searches' => (int) env('PROXY_DETECTION_MIN_SEARCHES', 20),
    // Only apps that fetch NZBs directly from the indexer belong here. NZBHydra2 and Prowlarr issue their
    // own download requests, so they can proxy an NZB fetch. The *arr suite (Sonarr, Radarr, Lidarr,
    // Readarr, Bazarr) only search — directly or via Prowlarr/NZBHydra2 — and never download from the
    // indexer, so listing them here would only risk false positives. Jackett is torrent-only (Torznab)
    // and cannot query a newznab/Usenet indexer, so it never fetches NZBs here either.
    'proxy_detection_indexer_referer_patterns' => env('PROXY_DETECTION_INDEXER_REFERER_PATTERNS', 'hydra,prowlarr'),

    /*
    |--------------------------------------------------------------------------
    | IP block list
    |--------------------------------------------------------------------------
    |
    | Addresses in the blocked_ips table are refused site-wide by the DenyBlockedIps
    | middleware. An address is blocked automatically once it (or the browser cookie
    | it shares with other addresses) has tried to sign in to `unknown_account_threshold`
    | different accounts that do not exist within `window_hours`. An address or device
    | that also signed in successfully within the window is a member mistyping a name and
    | gets the higher `signed_in_unknown_account_threshold`. Names of deleted accounts
    | never count. The first block lasts `block_hours` and each repeat doubles, up to
    | `max_block_hours`. Automatic blocking reads login_attempts, so it needs
    | SUSPICIOUS_LOGIN_ENABLED=true.
    |
    */
    'ip_blocking' => [
        'enabled' => (bool) env('IP_BLOCKING_ENABLED', true),
        'auto_block' => (bool) env('LOGIN_ABUSE_AUTO_BLOCK', true),
        'unknown_account_threshold' => (int) env('LOGIN_ABUSE_UNKNOWN_ACCOUNT_THRESHOLD', 2),
        'signed_in_unknown_account_threshold' => (int) env('LOGIN_ABUSE_SIGNED_IN_UNKNOWN_ACCOUNT_THRESHOLD', 3),
        'window_hours' => (int) env('LOGIN_ABUSE_WINDOW_HOURS', 24),
        'block_hours' => (int) env('LOGIN_ABUSE_BLOCK_HOURS', 24),
        'max_block_hours' => (int) env('LOGIN_ABUSE_MAX_BLOCK_HOURS', 720),
        // IPs or CIDR ranges that are never blocked (comma-separated). Private addresses and
        // trusted proxies are always exempt.
        'allowlist' => array_values(array_filter(array_map(
            static fn (string $entry): string => trim($entry),
            explode(',', (string) env('IP_BLOCKING_ALLOWLIST', ''))
        ))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Release dedupe (import-time)
    |--------------------------------------------------------------------------
    |
    | Size tolerance for matching an existing release when deduping imports
    | (collections / NZB). Default 0.05 = ±5% on total bytes (par2/RAR drift).
    |
    */
    'release_dedupe_size_tolerance' => (float) env('RELEASE_DEDUPE_SIZE_TOLERANCE', 0.05),
    'btcpay_webhook_secret' => env('BTCPAY_SECRET'),
    'tmp_unrar_path' => env('TEMP_UNRAR_PATH', storage_path('tmp/unrar/')),
    'tmp_unzip_path' => env('TEMP_UNZIP_PATH', storage_path('tmp/unzip/')),
    'nzb_import_folder' => env('NZB_IMPORT_FOLDER'),
    'nzb_upload_folder' => env('NZB_UPLOAD_FOLDER'),
    'nzb_max_bytes' => (int) env('NZB_MAX_BYTES', 100 * 1024 * 1024),
    'redis_fast_degrade' => (bool) env('REDIS_FAST_DEGRADE', true),
    'redis_tcp_check_seconds' => (float) env('REDIS_TCP_CHECK_SECONDS', 0.2),
    'categorization' => [
        'log' => (bool) env('NNTMUX_CATEGORIZATION_LOG', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Releases table normalization migration
    |--------------------------------------------------------------------------
    |
    | Knobs for the one-off releases rebuild. Skip the in-migration preflight
    | only after `php artisan releases:optimize-preflight` has passed, since the
    | checks are four full scans of the largest table. The free-space guard
    | aborts before a COPY-algorithm ALTER that would fill the data volume.
    |
    */
    'releases_optimize' => [
        'skip_preflight' => (bool) env('RELEASES_OPTIMIZE_SKIP_PREFLIGHT', false),
        'skip_free_space_check' => (bool) env('RELEASES_OPTIMIZE_SKIP_FREE_SPACE_CHECK', false),
        'chunk_size' => (int) env('RELEASES_OPTIMIZE_CHUNK_SIZE', 5000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Admin log viewer
    |--------------------------------------------------------------------------
    |
    | Search shells out to GNU grep when available (set the binary to an empty
    | string to force the slower pure-PHP scanner). The timeout applies per
    | search request; the browser fans a search out over several requests.
    |
    | When the index is enabled, `nntmux:index-logs` (scheduled every minute)
    | tails every log into a Manticore RT table. Searches over files that are
    | caught up use that table; regex searches, files still being indexed and
    | Manticore outages fall back to grep per file.
    |
    */
    'log_viewer' => [
        'path' => storage_path('logs'),
        'grep_binary' => (string) env('LOG_VIEWER_GREP_BINARY', 'grep'),
        'search_timeout' => (int) env('LOG_VIEWER_SEARCH_TIMEOUT', 20),
        'max_results_per_file' => 100,
        'max_files_per_search' => 25,
        'delete_guard_minutes' => 10,
        'index' => [
            'enabled' => (bool) env('LOG_VIEWER_INDEX_ENABLED', true),
            'table' => (string) env('LOG_VIEWER_INDEX_TABLE', 'app_logs_rt'),
            'batch_size' => (int) env('LOG_VIEWER_INDEX_BATCH_SIZE', 1000),
            'max_bytes_per_run' => (int) env('LOG_VIEWER_INDEX_MAX_BYTES_PER_RUN', 268_435_456),
            'max_bytes_per_file' => (int) env('LOG_VIEWER_INDEX_MAX_BYTES_PER_FILE', 67_108_864),
            'lag_tolerance_bytes' => (int) env('LOG_VIEWER_INDEX_LAG_TOLERANCE_BYTES', 1_048_576),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Trending movies and TV
    |--------------------------------------------------------------------------
    |
    | The trending pages and feeds rank titles by how many users grabbed them.
    | The 24 hour chart reads the download log; 7 and 30 days read the daily
    | totals in `trending_daily_stats`, which are kept for `retention_days`.
    |
    */
    'trending' => [
        'limit' => 30,
        'rss_limit' => 15,
        'cache_ttl' => 900,
        'retention_days' => 35,
    ],
];
