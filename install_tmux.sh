#!/usr/bin/env bash
#
# Build and install tmux from the upstream release tarball (Debian/Ubuntu).
#
#   ./install_tmux.sh            install the pinned version, skip if already installed
#   ./install_tmux.sh --force    rebuild even if that version is already installed
#
# TMUX_VERSION and TMUX_SHA256 override the pinned release; a different version
# needs its own checksum (the "digest" of the tarball on the GitHub release page).
set -Eeuo pipefail

readonly pinned_version='3.8'
readonly pinned_sha256='e79c699c7e949dccd0a4a125e17b8d1261e311b16979dbc8eb34542f3966d82e'

force=false
for argument in "$@"; do
    case "$argument" in
        --force) force=true ;;
        *)
            echo "Usage: $0 [--force]" >&2
            exit 2
            ;;
    esac
done

version="${TMUX_VERSION:-$pinned_version}"
if [[ "$version" == "$pinned_version" ]]; then
    sha256="${TMUX_SHA256:-$pinned_sha256}"
else
    sha256="${TMUX_SHA256:-}"
fi

if [[ ! "$version" =~ ^[0-9]+\.[0-9]+[a-z]?$ ]]; then
    echo "TMUX_VERSION '$version' is not a tmux release version (expected e.g. 3.8 or 3.7b)." >&2
    exit 2
fi
if [[ ! "$sha256" =~ ^[0-9a-f]{64}$ ]]; then
    echo "TMUX_SHA256 must be the SHA-256 of tmux-$version.tar.gz; refusing to build an unverified tarball." >&2
    exit 2
fi

if [[ "$force" == false ]] && command -v tmux >/dev/null 2>&1 && [[ "$(tmux -V 2>/dev/null)" == "tmux $version" ]]; then
    echo "tmux $version is already installed ($(command -v tmux)); use --force to rebuild."
    exit 0
fi

# Build in an owned temporary directory; leave unrelated files in /tmp alone.
build_dir="$(mktemp -d "${TMPDIR:-/tmp}/nntmux-tmux.XXXXXXXX")"
trap 'rm -rf -- "$build_dir"' EXIT

sudo apt-get update
sudo apt-get install -y build-essential pkg-config libevent-dev libncurses-dev \
    bison curl ca-certificates

archive="$build_dir/tmux-$version.tar.gz"
curl -fsSL --retry 3 -o "$archive" \
    "https://github.com/tmux/tmux/releases/download/$version/tmux-$version.tar.gz"

if ! printf '%s  %s\n' "$sha256" "$archive" | sha256sum --check --status; then
    echo "Checksum mismatch for tmux-$version.tar.gz; nothing was installed." >&2
    exit 1
fi

tar -xzf "$archive" -C "$build_dir"
cd "$build_dir/tmux-$version"
./configure
make -j"$(nproc)"
sudo make install

hash -r
installed="$(tmux -V 2>/dev/null || true)"
echo "Installed tmux $version; 'tmux' on PATH is now: ${installed:-not found} ($(command -v tmux || echo 'no tmux on PATH'))."
if [[ "$installed" != "tmux $version" ]]; then
    echo "Another tmux comes first on PATH; put the install prefix (/usr/local/bin) ahead of it." >&2
fi
echo "A tmux server that is already running keeps the old binary until it is restarted:"
echo "  php artisan tmux:stop, close your other tmux sessions (or run 'tmux kill-server'), then php artisan tmux:start"
