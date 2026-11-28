//! A scripted NNTP server for the client tests. Each accepted connection follows its
//! own script. The server records every line that differs from what the script
//! expected, and the test asserts that list is empty.

use std::time::Duration;

use tokio::io::{AsyncBufReadExt, AsyncWriteExt, BufReader};
use tokio::net::TcpListener;
use tokio::task::JoinHandle;

pub enum Step {
    /// Write these bytes to the client.
    Send(Vec<u8>),
    /// Read one client line and check it matches exactly.
    Expect(&'static str),
    Pause(Duration),
    /// Drop the connection.
    Close,
}

/// A status line or text line, with CRLF added.
pub fn line(text: &str) -> Step {
    Step::Send(format!("{text}\r\n").into_bytes())
}

pub fn raw(bytes: &[u8]) -> Step {
    Step::Send(bytes.to_vec())
}

pub struct MockServer {
    pub port: u16,
    task: JoinHandle<Vec<String>>,
}

impl MockServer {
    pub async fn start(connections: Vec<Vec<Step>>) -> Self {
        let listener = TcpListener::bind("127.0.0.1:0")
            .await
            .expect("bind mock server");
        let port = listener.local_addr().expect("local addr").port();
        let task = tokio::spawn(async move {
            let mut mismatches = Vec::new();
            for script in connections {
                let Ok((socket, _)) = listener.accept().await else {
                    mismatches.push("accept failed".to_owned());
                    break;
                };
                if let Some(problem) = run_script(socket, script).await {
                    mismatches.push(problem);
                }
            }
            mismatches
        });
        Self { port, task }
    }

    /// Wait for the scripts to finish and return what went wrong. Scripts that never
    /// get a connection surface as a timeout here.
    pub async fn finish(self) -> Vec<String> {
        match tokio::time::timeout(Duration::from_secs(10), self.task).await {
            Ok(Ok(mismatches)) => mismatches,
            Ok(Err(err)) => vec![format!("mock server panicked: {err}")],
            Err(_) => vec!["mock server did not finish its scripts".to_owned()],
        }
    }
}

async fn run_script(socket: tokio::net::TcpStream, script: Vec<Step>) -> Option<String> {
    let mut reader = BufReader::new(socket);
    for step in script {
        match step {
            Step::Send(bytes) => {
                if reader.get_mut().write_all(&bytes).await.is_err() {
                    return Some("client went away while the server was writing".to_owned());
                }
            }
            Step::Expect(expected) => {
                let mut buffer = String::new();
                match reader.read_line(&mut buffer).await {
                    Ok(0) | Err(_) => {
                        return Some(format!("expected {expected:?} but the client closed"));
                    }
                    Ok(_) => {
                        let got = buffer.trim_end_matches(['\r', '\n']);
                        if got != expected {
                            return Some(format!(
                                "expected {expected:?} but the client sent {got:?}"
                            ));
                        }
                    }
                }
            }
            Step::Pause(duration) => tokio::time::sleep(duration).await,
            Step::Close => return None,
        }
    }
    None
}
