//! Storage against a real MariaDB. Run with the schema from this file loaded:
//! `NNTMUX_TEST_DATABASE_URL=mysql://root:check@127.0.0.1:33118/check cargo test -p nntmux-binaries --test store -- --ignored`

use nntmux_binaries::db;
use nntmux_binaries::pipeline::PreparedHeader;
use sqlx::MySqlPool;

fn header(article: i64, part: u32, size: u32, total_parts: u32) -> PreparedHeader {
    PreparedHeader {
        article,
        subject: "Some.Release".to_owned(),
        binary_name: "Some.Release yEnc".to_owned(),
        clean_name: "Some.Release".to_owned(),
        regex_id: -10,
        from_name: "Poster <p@example.com>".to_owned(),
        posted_unix: 1_700_000_000,
        xref: "alt.binaries.test:1".to_owned(),
        xref_groups: vec!["alt.binaries.test".to_owned()],
        total_files: 1,
        file_number: 1,
        total_parts,
        collection_hash: [7; 20],
        binary_hash: [9; 16],
        message_id: format!("<{article}@example.com>"),
        part_number: part,
        size,
    }
}

#[tokio::test]
#[ignore = "needs NNTMUX_TEST_DATABASE_URL pointing at MariaDB with the CBP tables"]
async fn a_chunk_inserts_collection_binary_and_parts_and_a_repeat_does_not_duplicate() {
    let url = std::env::var("NNTMUX_TEST_DATABASE_URL").expect("NNTMUX_TEST_DATABASE_URL");
    let pool = MySqlPool::connect(&url).await.expect("connect");
    sqlx::query("DELETE FROM parts")
        .execute(&pool)
        .await
        .unwrap();
    sqlx::query("DELETE FROM collection_groups")
        .execute(&pool)
        .await
        .unwrap();
    sqlx::query("DELETE FROM binaries")
        .execute(&pool)
        .await
        .unwrap();
    sqlx::query("DELETE FROM collections")
        .execute(&pool)
        .await
        .unwrap();

    let failed = db::store_chunk(&pool, 1, &[header(10, 1, 100, 2), header(11, 2, 50, 2)])
        .await
        .expect("store");
    assert!(failed.is_empty());

    let parts: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM parts")
        .fetch_one(&pool)
        .await
        .unwrap();
    let current: i64 = sqlx::query_scalar("SELECT CAST(currentparts AS SIGNED) FROM binaries")
        .fetch_one(&pool)
        .await
        .unwrap();
    let partcheck: i64 = sqlx::query_scalar("SELECT CAST(partcheck AS SIGNED) FROM binaries")
        .fetch_one(&pool)
        .await
        .unwrap();
    assert_eq!((parts, current, partcheck), (2, 2, 1));

    // Same articles again: INSERT IGNORE keeps the originals, and the collection stays one row.
    let again = db::store_chunk(&pool, 1u32, &[header(10, 1, 999, 4)])
        .await
        .expect("store again");
    assert!(again.is_empty());
    let collections: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM collections")
        .fetch_one(&pool)
        .await
        .unwrap();
    let totalparts: i64 = sqlx::query_scalar("SELECT CAST(totalparts AS SIGNED) FROM binaries")
        .fetch_one(&pool)
        .await
        .unwrap();
    let size: i64 =
        sqlx::query_scalar("SELECT CAST(size AS SIGNED) FROM parts WHERE partnumber = 1")
            .fetch_one(&pool)
            .await
            .unwrap();
    assert_eq!((collections, totalparts, size), (1, 4, 100));
}
