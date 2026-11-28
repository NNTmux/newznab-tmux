<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Tmux Configuration
    |--------------------------------------------------------------------------
    |
    | Settings for the tmux processing session. Runtime behaviour (session name,
    | sequential mode, optional windows) lives in the tmux_configurations table.
    |
    */

    // Empty: share the default tmux server, so a plain `tmux attach` sees the session.
    'socket_name' => env('TMUX_SOCKET_NAME', ''),

    // Server-level options and key bindings. tmux only reads it when NNTmux
    // starts the server; the look of the session is the "theme" section below.
    'config_file' => env('TMUX_CONFIG_FILE', config_path('tmux.conf')),

    'fonts' => [
        // Icons and powerline separators need a Nerd Font in the terminal you
        // attach from (./install-tmux-fonts.sh). Set to false for plain labels.
        'use_nerd_fonts' => env('TMUX_USE_NERD_FONTS', true),
    ],

    /*
    | Applied by `tmux:start` to the NNTmux session and its windows only, so
    | other sessions on the same tmux server keep their own look.
    */
    'theme' => [
        'enabled' => env('TMUX_THEME_ENABLED', true),

        // tmux colour names: colour0-colour255, #rrggbb, or names such as "red".
        'colors' => [
            'base' => 'colour234',     // status bar and popup background
            'surface' => 'colour236',  // raised segments, inactive tabs
            'overlay' => 'colour238',  // inactive pane borders
            'muted' => 'colour245',    // inactive pane titles, footers
            'subtext' => 'colour250',  // secondary text
            'text' => 'colour255',     // primary text
            'accent' => 'colour75',    // active pane, active tab
            'green' => 'colour114',    // running
            'yellow' => 'colour221',   // sleeping
            'red' => 'colour210',      // failed
        ],

        // single, double, heavy, simple or number
        'border_lines' => 'heavy',

        // Scrollback lines kept per pane.
        'history_limit' => 6000,

        // Seconds between status bar and pane border refreshes.
        'status_interval' => 5,

        // Pane scrollbars while scrolling back (tmux 3.6 and newer).
        'scrollbars' => true,

        // Prefix + this key opens the NNTmux action menu (jump to a pane, restart it,
        // read its log, zoom). Key bindings are server-wide; set to '' for no menu.
        'menu_key' => 'N',
    ],

    'paths' => [
        'logs' => storage_path('logs/tmux'),
    ],

    'monitor' => [
        'delay' => env('TMUX_MONITOR_DELAY', 10),
        'refresh_interval' => env('TMUX_REFRESH_INTERVAL', 60),
        // Seconds the full-table process counts (proc_query 1) are cached; they only gate panes and fill the monitor.
        'proc1_cache_ttl' => (int) env('TMUX_PROC1_CACHE_TTL', 300),
        // Seconds the exact releases/binaries/parts/missed_parts row counts are cached (0 = count every refresh).
        'table_counts_ttl' => (int) env('TMUX_TABLE_COUNTS_TTL', 300),
        // Seconds the per-category release counts shown in the monitor are cached.
        'category_counts_interval' => (int) env('TMUX_CATEGORY_COUNTS_INTERVAL', 300),
    ],
];
