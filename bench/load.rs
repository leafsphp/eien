//! Minimal HTTP/1.1 load generator for the Eien benchmarks. No dependencies.
//!
//!   eien-load <url> [--connections 64] [--seconds 6] [--warmup 2] [--prime /path]
//!
//! One thread per keep-alive connection. With --prime every connection first requests
//! that path and sends back the cookies it was given, the way a returning visitor would. Prints: requests/sec, p50 ms, p99 ms, non-200 count.

use std::env;
use std::io::{BufRead, BufReader, Read, Write};
use std::net::TcpStream;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::Arc;
use std::thread;
use std::time::{Duration, Instant};

struct Sample {
    micros: Vec<u32>,
    bad: u64,
}

fn main() {
    let args: Vec<String> = env::args().skip(1).collect();
    let url = args.first().expect("usage: eien-load <url> [--connections n] [--seconds n]");

    let flag = |name: &str, default: u64| {
        args.iter()
            .position(|a| a == name)
            .and_then(|i| args.get(i + 1))
            .and_then(|v| v.parse().ok())
            .unwrap_or(default)
    };

    let connections = flag("--connections", 64);
    let seconds = flag("--seconds", 6);
    let warmup = flag("--warmup", 2);

    let prime = args
        .iter()
        .position(|a| a == "--prime")
        .and_then(|i| args.get(i + 1))
        .cloned();

    let rest = url.strip_prefix("http://").expect("only http:// urls");
    let (host, path) = match rest.find('/') {
        Some(i) => (rest[..i].to_string(), rest[i..].to_string()),
        None => (rest.to_string(), "/".to_string()),
    };

    let recording = Arc::new(AtomicBool::new(false));
    let stop = Arc::new(AtomicBool::new(false));

    let workers: Vec<_> = (0..connections)
        .map(|_| {
            let (host, path) = (host.clone(), path.clone());
            let (recording, stop) = (recording.clone(), stop.clone());
            let prime = prime.clone();

            thread::spawn(move || {
                let cookies = prime.map(|path| cookies_from(&host, &path)).unwrap_or_default();

                client(&host, &path, &cookies, &recording, &stop)
            })
        })
        .collect();

    thread::sleep(Duration::from_secs(warmup));
    recording.store(true, Ordering::Relaxed);
    let started = Instant::now();
    thread::sleep(Duration::from_secs(seconds));
    stop.store(true, Ordering::Relaxed);
    let elapsed = started.elapsed().as_secs_f64();

    let mut micros = Vec::new();
    let mut bad = 0;

    for worker in workers {
        let sample = worker.join().unwrap();

        micros.extend(sample.micros);
        bad += sample.bad;
    }

    micros.sort_unstable();

    let at = |q: f64| {
        if micros.is_empty() {
            return 0.0;
        }

        micros[((micros.len() - 1) as f64 * q) as usize] as f64 / 1000.0
    };

    println!(
        "{:.0} req/s  p50 {:.2} ms  p99 {:.2} ms  non-200 {}",
        micros.len() as f64 / elapsed,
        at(0.50),
        at(0.99),
        bad
    );
}

/// Requests a path once and returns the cookies it set, as a request header line.
fn cookies_from(host: &str, path: &str) -> String {
    let mut response = String::new();

    if let Ok(mut stream) = TcpStream::connect(host) {
        let _ = stream.write_all(format!("GET {path} HTTP/1.1\r\nHost: {host}\r\nConnection: close\r\n\r\n").as_bytes());
        let _ = stream.read_to_string(&mut response);
    }

    let cookies: Vec<&str> = response
        .lines()
        .take_while(|line| !line.is_empty())
        .filter(|line| line.to_ascii_lowercase().starts_with("set-cookie:"))
        .filter_map(|line| line[11..].split(';').next())
        .map(str::trim)
        .collect();

    if cookies.is_empty() {
        String::new()
    } else {
        format!("Cookie: {}\r\n", cookies.join("; "))
    }
}

fn client(host: &str, path: &str, cookies: &str, recording: &AtomicBool, stop: &AtomicBool) -> Sample {
    let request = format!("GET {path} HTTP/1.1\r\nHost: {host}\r\n{cookies}Connection: keep-alive\r\n\r\n");
    let mut sample = Sample { micros: Vec::new(), bad: 0 };
    let mut connection: Option<BufReader<TcpStream>> = None;

    while !stop.load(Ordering::Relaxed) {
        let started = Instant::now();

        if connection.is_none() {
            let Ok(stream) = TcpStream::connect(host) else {
                thread::sleep(Duration::from_millis(5));
                continue;
            };

            let _ = stream.set_nodelay(true);
            let _ = stream.set_read_timeout(Some(Duration::from_secs(10)));
            connection = Some(BufReader::new(stream));
        }

        let reader = connection.as_mut().unwrap();

        let outcome = reader
            .get_mut()
            .write_all(request.as_bytes())
            .ok()
            .and_then(|_| read_response(reader));

        match outcome {
            Some((status, keep_alive)) => {
                if recording.load(Ordering::Relaxed) {
                    if status == 200 {
                        sample.micros.push(started.elapsed().as_micros() as u32);
                    } else {
                        sample.bad += 1;
                    }
                }

                if !keep_alive {
                    connection = None;
                }
            }
            None => connection = None,
        }
    }

    sample
}

/// Reads one full response. Returns (status, whether the connection can be reused).
fn read_response(reader: &mut BufReader<TcpStream>) -> Option<(u16, bool)> {
    let mut line = String::new();

    reader.read_line(&mut line).ok().filter(|n| *n > 0)?;

    let status: u16 = line.split_whitespace().nth(1)?.parse().ok()?;
    let mut length: Option<usize> = None;
    let mut chunked = false;
    let mut keep_alive = true;

    loop {
        line.clear();
        reader.read_line(&mut line).ok().filter(|n| *n > 0)?;

        let header = line.trim().to_ascii_lowercase();

        if header.is_empty() {
            break;
        }

        if let Some(value) = header.strip_prefix("content-length:") {
            length = value.trim().parse().ok();
        } else if header.starts_with("transfer-encoding:") && header.contains("chunked") {
            chunked = true;
        } else if header.starts_with("connection:") && header.contains("close") {
            keep_alive = false;
        }
    }

    if chunked {
        loop {
            line.clear();
            reader.read_line(&mut line).ok().filter(|n| *n > 0)?;

            let size = usize::from_str_radix(line.trim().split(';').next()?, 16).ok()?;

            // Each chunk is followed by CRLF. The final zero chunk too.
            skip(reader, size + 2)?;

            if size == 0 {
                break;
            }
        }
    } else if let Some(length) = length {
        skip(reader, length)?;
    } else {
        // No length and not chunked: the body runs until the server closes.
        let mut sink = Vec::new();

        reader.read_to_end(&mut sink).ok()?;
        keep_alive = false;
    }

    Some((status, keep_alive))
}

fn skip(reader: &mut BufReader<TcpStream>, mut bytes: usize) -> Option<()> {
    let mut buffer = [0u8; 16 * 1024];

    while bytes > 0 {
        let want = bytes.min(buffer.len());

        reader.read_exact(&mut buffer[..want]).ok()?;
        bytes -= want;
    }

    Some(())
}
