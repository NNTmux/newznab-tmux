//! Compressed OVER/XOVER bodies: `NNTPService::_getXFeatureTextResponse()`.
//!
//! After `XFEATURE COMPRESS GZIP` the server sends one zlib stream, then `.\r\n`.
//! The stream is inflated as it arrives. The body ends only once zlib reports the
//! end of the stream and the terminator has been seen after it, so a `.\r\n` that
//! happens to appear inside the compressed bytes cannot end the response early.

use std::time::Duration;

use flate2::{Decompress, FlushDecompress, Status};
use tokio::io::{AsyncBufRead, AsyncBufReadExt};

use crate::error::{NntpError, Result};

const SCRATCH_BYTES: usize = 64 * 1024;

/// Read and inflate one compressed body. Returns its lines without the terminator.
///
/// The reader must be positioned at the first compressed byte. Bytes that follow
/// the terminator are consumed, so the reader must not be reused for pipelined
/// replies.
pub async fn read_compressed_lines<R>(reader: &mut R, idle: Duration) -> Result<Vec<String>>
where
    R: AsyncBufRead + Unpin,
{
    let mut inflater = Decompress::new(true);
    let mut inflated = Vec::new();
    let mut scratch = vec![0u8; SCRATCH_BYTES];

    loop {
        let available = fill(reader, idle).await?;
        let (consumed, produced, status) = inflate_step(&mut inflater, available, &mut scratch)?;
        inflated.extend_from_slice(&scratch[..produced]);
        reader.consume(consumed);

        if status == Status::StreamEnd {
            break;
        }
    }

    let mut tail = Vec::new();
    while !contains_terminator(&tail) {
        let available = fill(reader, idle).await?;
        tail.extend_from_slice(available);
        let len = available.len();
        reader.consume(len);
    }

    let text = String::from_utf8_lossy(&inflated);
    Ok(text.trim().split("\r\n").map(str::to_owned).collect())
}

fn inflate_step(
    inflater: &mut Decompress,
    input: &[u8],
    scratch: &mut [u8],
) -> Result<(usize, usize, Status)> {
    let before_in = inflater.total_in();
    let before_out = inflater.total_out();
    let status = inflater
        .decompress(input, scratch, FlushDecompress::Sync)
        .map_err(|err| NntpError::Decompression {
            what: "OVER headers",
            message: err.to_string(),
        })?;
    let consumed = usize::try_from(inflater.total_in() - before_in).unwrap_or(usize::MAX);
    let produced = usize::try_from(inflater.total_out() - before_out).unwrap_or(usize::MAX);

    if status != Status::StreamEnd && consumed == 0 && produced == 0 {
        return Err(NntpError::Decompression {
            what: "OVER headers",
            message: "decompressor made no progress".to_owned(),
        });
    }
    Ok((consumed, produced, status))
}

fn contains_terminator(bytes: &[u8]) -> bool {
    bytes.windows(3).any(|window| window == b".\r\n")
}

async fn fill<R>(reader: &mut R, idle: Duration) -> Result<&[u8]>
where
    R: AsyncBufRead + Unpin,
{
    match tokio::time::timeout(idle, reader.fill_buf()).await {
        Err(_) => Err(NntpError::Timeout),
        Ok(Err(err)) => Err(NntpError::Io(err)),
        Ok(Ok([])) => Err(NntpError::Closed),
        Ok(Ok(buffer)) => Ok(buffer),
    }
}
