# syntax=docker/dockerfile:1
# Build from the rust/ directory:  docker build -t nntmux-rust rust
FROM rust:1.99-bookworm AS build
WORKDIR /src
COPY . .
RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,target=/src/target \
    cargo build --release --locked -p nntmux-indexer \
    && install -D target/release/nntmux-indexer /out/nntmux-indexer

# PCRE2 is compiled in statically; TLS uses rustls, so only CA certificates are needed.
FROM debian:bookworm-slim AS production
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates \
    && rm -rf /var/lib/apt/lists/*
COPY --from=build /out/nntmux-indexer /usr/local/bin/nntmux-indexer
# uid/gid 33 is www-data, the owner of the shared /app/storage volume (NZB files).
USER 33:33
ENTRYPOINT ["nntmux-indexer"]
CMD ["--help"]
