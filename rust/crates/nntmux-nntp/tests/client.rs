mod support;

use std::io::Write as _;
use std::time::Duration;

use flate2::Compression;
use flate2::write::ZlibEncoder;
use nntmux_core::config::TlsConfig;
use nntmux_nntp::{ActiveGroup, ClientSettings, NntpClient, NntpError};
use support::{MockServer, Step, line, raw};

const GREETING: &str = "200 server ready - posting allowed";
const OVERVIEW_FORMAT: [&str; 8] = [
    "Subject:",
    "From:",
    "Date:",
    "Message-ID:",
    "References:",
    ":bytes",
    ":lines",
    "Xref:full",
];

fn settings(port: u16) -> ClientSettings {
    ClientSettings {
        host: "127.0.0.1".to_owned(),
        port,
        tls: false,
        tls_config: TlsConfig {
            verify_peer: true,
            verify_host: true,
            allow_self_signed: false,
            cafile: None,
            capath: None,
        },
        username: String::new(),
        password: String::new(),
        connect_timeout: Duration::from_secs(5),
        socket_timeout: Duration::from_secs(5),
        attempts: 1,
        retry_backoff: Duration::from_millis(10),
        compressed_overview: false,
    }
}

fn format_block() -> Vec<Step> {
    let mut steps = vec![line("215 Order of fields follows")];
    steps.extend(OVERVIEW_FORMAT.iter().map(|name| line(name)));
    steps.push(line("."));
    steps
}

fn overview_line(number: usize, subject: &str) -> String {
    format!(
        "{number}\t{subject}\tposter@example.com\tFri, 09 Oct 2026 15:13:49 +0000\t<{number}@example.com>\t\t740112\t5690\tXref: x alt.test:{number}"
    )
}

/// Overview lines with deterministic subjects. Each line ends with `.`, so the
/// uncompressed data contains `.\r\n` for the reader to skip over.
fn dotted_overview_lines(count: usize) -> Vec<String> {
    let mut state: u64 = 1;
    (1..=count)
        .map(|number| {
            state = state
                .wrapping_mul(6_364_136_223_846_793_005)
                .wrapping_add(1_442_695_040_888_963_407);
            format!(
                "{}.",
                overview_line(number, &format!("{state:016x} yEnc (1/3)"))
            )
        })
        .collect()
}

fn zlib_stream(lines: &[String], level: Compression) -> Vec<u8> {
    let mut encoder = ZlibEncoder::new(Vec::new(), level);
    encoder
        .write_all(format!("{}\r\n", lines.join("\r\n")).as_bytes())
        .expect("compress overview");
    encoder.finish().expect("finish overview")
}

fn subjects(records: &[nntmux_nntp::OverviewRecord]) -> Vec<String> {
    records
        .iter()
        .map(|record| record["Subject"].clone())
        .collect()
}

#[tokio::test]
async fn greeting_200_allows_posting() {
    let server = MockServer::start(vec![vec![
        line(GREETING),
        Step::Expect("QUIT"),
        line("205 bye"),
    ]])
    .await;
    let client = NntpClient::connect(settings(server.port)).await.unwrap();
    assert!(client.posting_allowed());
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn greeting_201_is_read_only() {
    let server = MockServer::start(vec![vec![
        line("201 read only"),
        Step::Expect("QUIT"),
        line("205 bye"),
    ]])
    .await;
    let client = NntpClient::connect(settings(server.port)).await.unwrap();
    assert!(!client.posting_allowed());
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn bad_greeting_is_a_protocol_error() {
    let server = MockServer::start(vec![vec![line("400 service unavailable")]]).await;
    let err = NntpClient::connect(settings(server.port))
        .await
        .err()
        .unwrap();
    assert!(
        matches!(err, NntpError::Protocol { code: 400, .. }),
        "{err:?}"
    );
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn authenticates_with_user_then_pass() {
    let server = MockServer::start(vec![vec![
        line(GREETING),
        Step::Expect("AUTHINFO USER alice"),
        line("381 password required"),
        Step::Expect("AUTHINFO PASS secret pass"),
        line("281 authentication accepted"),
        Step::Expect("QUIT"),
        line("205 bye"),
    ]])
    .await;
    let mut settings = settings(server.port);
    settings.username = "alice".to_owned();
    settings.password = "secret pass".to_owned();

    let client = NntpClient::connect(settings).await.unwrap();
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn wrong_password_is_an_auth_error_after_every_attempt() {
    let failing = || {
        vec![
            line(GREETING),
            Step::Expect("AUTHINFO USER alice"),
            line("381 password required"),
            Step::Expect("AUTHINFO PASS wrong"),
            line("481 authentication failed"),
            Step::Close,
        ]
    };
    let server = MockServer::start(vec![failing(), failing()]).await;
    let mut settings = settings(server.port);
    settings.username = "alice".to_owned();
    settings.password = "wrong".to_owned();
    settings.attempts = 2;

    let err = NntpClient::connect(settings).await.err().unwrap();
    assert!(matches!(err, NntpError::Auth { code: 481, .. }), "{err:?}");
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn a_dropped_connection_is_retried() {
    let server = MockServer::start(vec![
        vec![Step::Close],
        vec![line(GREETING), Step::Expect("QUIT"), line("205 bye")],
    ])
    .await;
    let mut settings = settings(server.port);
    settings.attempts = 2;

    let client = NntpClient::connect(settings).await.unwrap();
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn a_silent_server_times_out() {
    let server =
        MockServer::start(vec![vec![Step::Pause(Duration::from_secs(2)), Step::Close]]).await;
    let mut settings = settings(server.port);
    settings.socket_timeout = Duration::from_millis(100);

    let err = NntpClient::connect(settings).await.err().unwrap();
    assert!(matches!(err, NntpError::Timeout), "{err:?}");
    server.finish().await;
}

#[tokio::test]
async fn select_group_parses_the_summary() {
    let server = MockServer::start(vec![vec![
        line(GREETING),
        Step::Expect("GROUP alt.test"),
        line("211 3 10 12 alt.test"),
        Step::Expect("QUIT"),
        line("205 bye"),
    ]])
    .await;
    let mut client = NntpClient::connect(settings(server.port)).await.unwrap();

    let summary = client.select_group("alt.test").await.unwrap();
    assert_eq!((summary.count, summary.first, summary.last), (3, 10, 12));
    assert_eq!(client.group(), Some("alt.test"));
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn unknown_group_is_no_such_group() {
    let server = MockServer::start(vec![vec![
        line(GREETING),
        Step::Expect("GROUP alt.gone"),
        line("411 no such newsgroup"),
        Step::Expect("QUIT"),
        line("205 bye"),
    ]])
    .await;
    let mut client = NntpClient::connect(settings(server.port)).await.unwrap();

    let err = client.select_group("alt.gone").await.err().unwrap();
    assert!(
        matches!(err, NntpError::NoSuchGroup(ref group) if group == "alt.gone"),
        "{err:?}"
    );
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn list_active_skips_malformed_lines() {
    let server = MockServer::start(vec![vec![
        line(GREETING),
        Step::Expect("LIST ACTIVE"),
        line("215 list of groups follows"),
        line("alt.test 12 3 y"),
        line("alt.broken x 3 y"),
        line("alt.moderated 9 1 m"),
        line("."),
        Step::Expect("QUIT"),
        line("205 bye"),
    ]])
    .await;
    let mut client = NntpClient::connect(settings(server.port)).await.unwrap();

    let groups = client.list_active().await.unwrap();
    assert_eq!(
        groups,
        vec![
            ActiveGroup {
                name: "alt.test".to_owned(),
                high: 12,
                low: 3,
                status: "y".to_owned(),
            },
            ActiveGroup {
                name: "alt.moderated".to_owned(),
                high: 9,
                low: 1,
                status: "m".to_owned(),
            },
        ]
    );
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn group_names_cannot_inject_commands() {
    let server = MockServer::start(vec![vec![
        line(GREETING),
        Step::Expect("QUIT"),
        line("205 bye"),
    ]])
    .await;
    let mut client = NntpClient::connect(settings(server.port)).await.unwrap();

    let err = client.select_group("alt.test\r\nQUIT").await.err().unwrap();
    assert!(matches!(err, NntpError::Config(_)), "{err:?}");
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn overview_format_is_fetched_once_per_connection() {
    let mut script = vec![line(GREETING), Step::Expect("LIST OVERVIEW.FMT")];
    script.extend(format_block());
    script.extend([Step::Expect("QUIT"), line("205 bye")]);
    let server = MockServer::start(vec![script]).await;
    let mut client = NntpClient::connect(settings(server.port)).await.unwrap();

    let first = client.overview_format().await.unwrap().to_vec();
    let second = client.overview_format().await.unwrap().to_vec();
    assert_eq!(first, second);
    assert_eq!(first[5..], ["Bytes", "Lines", "Xref"]);
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn plain_xover_maps_fields_and_strips_the_xref_prefix() {
    let mut script = vec![
        line(GREETING),
        Step::Expect("GROUP alt.test"),
        line("211 2 1 2 alt.test"),
        Step::Expect("LIST OVERVIEW.FMT"),
    ];
    script.extend(format_block());
    script.extend([
        Step::Expect("XOVER 1-2"),
        line("224 overview follows"),
        line(&overview_line(1, "first")),
        line(&overview_line(2, "second")),
        line("."),
        Step::Expect("QUIT"),
        line("205 bye"),
    ]);
    let server = MockServer::start(vec![script]).await;
    let mut client = NntpClient::connect(settings(server.port)).await.unwrap();
    client.select_group("alt.test").await.unwrap();

    let records = client.xover("1-2").await.unwrap();
    assert_eq!(subjects(&records), ["first", "second"]);
    let first = &records[0];
    assert_eq!(first["Number"], "1");
    assert_eq!(first["From"], "poster@example.com");
    assert_eq!(first["References"], "");
    assert_eq!(first["Bytes"], "740112");
    assert_eq!(first["Lines"], "5690");
    assert_eq!(first["Xref"], "x alt.test:1");
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn xover_needs_a_selected_group() {
    let server = MockServer::start(vec![vec![
        line(GREETING),
        Step::Expect("QUIT"),
        line("205 bye"),
    ]])
    .await;
    let mut client = NntpClient::connect(settings(server.port)).await.unwrap();

    let err = client.xover("1-2").await.err().unwrap();
    assert!(matches!(err, NntpError::Config(_)), "{err:?}");
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

/// Stored (uncompressed) zlib blocks keep the `.\r\n` bytes visible in the stream, so the
/// reader must not treat them as the end of the body.
#[tokio::test]
async fn compressed_xover_skips_terminator_bytes_inside_the_stream() {
    let lines = dotted_overview_lines(400);
    let compressed = zlib_stream(&lines, Compression::none());
    assert!(compressed.windows(3).any(|window| window == b".\r\n"));
    let mut script = compressed_script("1-400", 400);
    script.extend([
        raw(&compressed),
        raw(b".\r\n"),
        Step::Expect("QUIT"),
        line("205 bye"),
    ]);
    let server = MockServer::start(vec![script]).await;

    let mut settings = settings(server.port);
    settings.compressed_overview = true;
    let mut client = NntpClient::connect(settings).await.unwrap();
    client.select_group("alt.test").await.unwrap();

    let records = client.xover("1-400").await.unwrap();
    let expected: Vec<String> = lines
        .iter()
        .map(|text| text.split('\t').nth(1).unwrap().to_owned())
        .collect();
    assert_eq!(subjects(&records), expected);
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

/// Real deflate output, delivered in small reads with the terminator after the stream.
#[tokio::test]
async fn compressed_xover_reads_deflate_output_in_small_chunks() {
    let lines = dotted_overview_lines(400);
    let compressed = zlib_stream(&lines, Compression::default());
    let mut script = compressed_script("1-400", 400);
    for chunk in compressed.chunks(700) {
        script.push(raw(chunk));
        script.push(Step::Pause(Duration::from_millis(1)));
    }
    script.extend([raw(b".\r\n"), Step::Expect("QUIT"), line("205 bye")]);
    let server = MockServer::start(vec![script]).await;

    let mut settings = settings(server.port);
    settings.compressed_overview = true;
    let mut client = NntpClient::connect(settings).await.unwrap();
    client.select_group("alt.test").await.unwrap();

    let records = client.xover("1-400").await.unwrap();
    assert_eq!(records.len(), 400);
    assert_eq!(records[399]["Number"], "400");
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

/// Script up to the `224` reply to `XOVER range` for a compressed overview of `count`
/// articles. The caller adds the body and whatever follows it.
fn compressed_script(range: &'static str, count: usize) -> Vec<Step> {
    let mut script = vec![
        line(GREETING),
        Step::Expect("GROUP alt.test"),
        line(&format!("211 {count} 1 {count} alt.test")),
        Step::Expect("XFEATURE COMPRESS GZIP"),
        line("290 feature enabled"),
        Step::Expect("LIST OVERVIEW.FMT"),
    ];
    script.extend(format_block());
    script.extend([
        Step::Expect(range_command(range)),
        line("224 Overview information follows COMPRESS=GZIP"),
    ]);
    script
}

fn range_command(range: &str) -> &'static str {
    match range {
        "1-400" => "XOVER 1-400",
        "1-50" => "XOVER 1-50",
        other => panic!("no script for range {other}"),
    }
}

#[tokio::test]
async fn corrupt_compressed_body_falls_back_to_plain_xover_on_a_new_connection() {
    let mut first = vec![
        line(GREETING),
        Step::Expect("GROUP alt.test"),
        line("211 2 1 2 alt.test"),
        Step::Expect("XFEATURE COMPRESS GZIP"),
        line("290 feature enabled"),
        Step::Expect("LIST OVERVIEW.FMT"),
    ];
    first.extend(format_block());
    first.extend([
        Step::Expect("XOVER 1-2"),
        line("224 Overview information follows COMPRESS=GZIP"),
        raw(b"\xff\xff\xff not a zlib stream\r\n.\r\n"),
        Step::Close,
    ]);

    // The fallback reconnects without compression, so no XFEATURE is sent here.
    let mut second = vec![
        line(GREETING),
        Step::Expect("GROUP alt.test"),
        line("211 2 1 2 alt.test"),
        Step::Expect("LIST OVERVIEW.FMT"),
    ];
    second.extend(format_block());
    second.extend([
        Step::Expect("XOVER 1-2"),
        line("224 Overview information follows"),
        line(&overview_line(1, "plain one")),
        line(&overview_line(2, "plain two")),
        line("."),
        Step::Expect("QUIT"),
        line("205 bye"),
    ]);
    let server = MockServer::start(vec![first, second]).await;

    let mut settings = settings(server.port);
    settings.compressed_overview = true;
    let mut client = NntpClient::connect(settings).await.unwrap();
    client.select_group("alt.test").await.unwrap();

    let records = client.xover("1-2").await.unwrap();
    assert_eq!(subjects(&records), ["plain one", "plain two"]);
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn truncated_compressed_body_is_a_lost_connection() {
    let compressed = zlib_stream(&dotted_overview_lines(50), Compression::default());
    let mut script = compressed_script("1-50", 50);
    script.extend([raw(&compressed[..20]), Step::Close]);
    let server = MockServer::start(vec![script]).await;

    let mut settings = settings(server.port);
    settings.compressed_overview = true;
    let mut client = NntpClient::connect(settings).await.unwrap();
    client.select_group("alt.test").await.unwrap();

    let err = client.xover("1-50").await.err().unwrap();
    assert!(matches!(err, NntpError::Closed), "{err:?}");
    assert!(err.is_connection_lost());
    server.finish().await;
}

#[tokio::test]
async fn refused_compression_is_not_requested_again() {
    let mut script = vec![
        line(GREETING),
        Step::Expect("GROUP alt.test"),
        line("211 2 1 2 alt.test"),
        Step::Expect("XFEATURE COMPRESS GZIP"),
        line("500 unknown command"),
        Step::Expect("LIST OVERVIEW.FMT"),
    ];
    script.extend(format_block());
    script.extend([
        Step::Expect("XOVER 1-1"),
        line("224 overview follows"),
        line(&overview_line(1, "one")),
        line("."),
        // No second XFEATURE: the refusal is remembered for the connection.
        Step::Expect("XOVER 2-2"),
        line("224 overview follows"),
        line(&overview_line(2, "two")),
        line("."),
        Step::Expect("QUIT"),
        line("205 bye"),
    ]);
    let server = MockServer::start(vec![script]).await;

    let mut settings = settings(server.port);
    settings.compressed_overview = true;
    let mut client = NntpClient::connect(settings).await.unwrap();
    client.select_group("alt.test").await.unwrap();

    assert_eq!(subjects(&client.xover("1-1").await.unwrap()), ["one"]);
    assert_eq!(subjects(&client.xover("2-2").await.unwrap()), ["two"]);
    client.quit().await;
    assert!(server.finish().await.is_empty());
}

#[tokio::test]
async fn xover_reconnects_and_reselects_the_group_after_a_lost_connection() {
    let mut first = vec![
        line(GREETING),
        Step::Expect("GROUP alt.test"),
        line("211 1 1 1 alt.test"),
    ];
    first.extend([Step::Expect("LIST OVERVIEW.FMT")]);
    first.extend(format_block());
    first.extend([Step::Expect("XOVER 1-1"), Step::Close]);

    let mut second = vec![
        line(GREETING),
        Step::Expect("GROUP alt.test"),
        line("211 1 1 1 alt.test"),
    ];
    second.extend([Step::Expect("LIST OVERVIEW.FMT")]);
    second.extend(format_block());
    second.extend([
        Step::Expect("XOVER 1-1"),
        line("224 overview follows"),
        line(&overview_line(1, "after reconnect")),
        line("."),
        Step::Expect("QUIT"),
        line("205 bye"),
    ]);
    let server = MockServer::start(vec![first, second]).await;

    let mut settings = settings(server.port);
    settings.attempts = 2;
    let mut client = NntpClient::connect(settings).await.unwrap();
    client.select_group("alt.test").await.unwrap();

    let records = client.xover("1-1").await.unwrap();
    assert_eq!(subjects(&records), ["after reconnect"]);
    client.quit().await;
    assert!(server.finish().await.is_empty());
}
