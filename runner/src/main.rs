mod config;
mod detect;
mod runtime;

use std::env;
use std::fs::File;
use std::net::TcpListener;
use std::path::PathBuf;
use std::process::{Command, ExitCode};
use std::thread;

const HELP: &str = "\
Eien: Leaf's runtime. Boots your app once and serves every request from memory.

Usage:
  eien serve [path]     Serve the app in this folder
  eien info [path]      Show what Eien detected and how it would serve it
  eien install          Fetch the runtime into ~/.eien

Options for serve and info:
  --port <n>         Port to listen on (default 8000)
  --prod             Production: worker mode, no file checks
  --worker <file>    Use this worker script
  --no-worker        Never use worker mode
  --threads <n>      PHP threads (default: 2 per CPU core)
  --jit              Turn on the tracing JIT
  --dry-run          Write the config and print it without starting the server
  --verbose          Print the server's own logs instead of writing them to .eien/server.log
";

struct Options {
    path: PathBuf,
    port: u16,
    prod: bool,
    worker: Option<PathBuf>,
    no_worker: bool,
    threads: Option<usize>,
    jit: bool,
    dry_run: bool,
    verbose: bool,
}

fn main() -> ExitCode {
    let mut args = env::args().skip(1);
    let command = args.next().unwrap_or_default();

    let result = match command.as_str() {
        "serve" => parse(args).and_then(|options| serve(options, true)),
        "info" => parse(args).and_then(|options| serve(options, false)),
        "install" => runtime::install().map(|path| println!("Runtime ready at {}", path.display())),
        "" | "help" | "--help" | "-h" => {
            print!("{HELP}");
            Ok(())
        }
        other => Err(format!("unknown command \"{other}\". Try: eien help")),
    };

    match result {
        Ok(()) => ExitCode::SUCCESS,
        Err(message) => {
            eprintln!("eien: {message}");
            ExitCode::FAILURE
        }
    }
}

fn parse(mut args: impl Iterator<Item = String>) -> Result<Options, String> {
    let mut options = Options {
        path: PathBuf::from("."),
        port: 8000,
        prod: false,
        worker: None,
        no_worker: false,
        threads: None,
        jit: false,
        dry_run: false,
        verbose: false,
    };

    while let Some(arg) = args.next() {
        let mut value = |name: &str| args.next().ok_or(format!("{name} needs a value"));

        match arg.as_str() {
            "--port" => {
                options.port = value("--port")?
                    .parse()
                    .map_err(|_| "--port must be a number".to_string())?;
            }
            "--threads" => {
                options.threads = Some(
                    value("--threads")?
                        .parse()
                        .map_err(|_| "--threads must be a number".to_string())?,
                );
            }
            "--worker" => options.worker = Some(PathBuf::from(value("--worker")?)),
            "--prod" => options.prod = true,
            "--no-worker" => options.no_worker = true,
            "--jit" => options.jit = true,
            "--dry-run" => options.dry_run = true,
            "--verbose" => options.verbose = true,
            flag if flag.starts_with("--") => return Err(format!("unknown option {flag}")),
            path => options.path = PathBuf::from(path),
        }
    }

    Ok(options)
}

fn serve(options: Options, start: bool) -> Result<(), String> {
    let app = detect::detect(&options.path)?;

    let cores = thread::available_parallelism().map_or(4, |n| n.get());
    let threads = options.threads.unwrap_or(cores * 2);

    // Worker mode keeps code in memory, so edits would not show up. Dev stays classic
    // unless a worker is asked for by name.
    let worker = if options.no_worker {
        None
    } else if let Some(custom) = &options.worker {
        let custom = custom
            .canonicalize()
            .map_err(|_| format!("worker script {} not found", custom.display()))?;

        Some(custom)
    } else if options.prod {
        app.worker.clone()
    } else {
        None
    };

    let settings = config::Settings {
        port: options.port,
        prod: options.prod,
        threads,
        jit: options.jit,
        worker,
    };

    let runtime = runtime::locate();

    let mode = match (&settings.worker, settings.prod) {
        (Some(_), true) => "worker, production",
        (Some(_), false) => "worker, dev (restart to see code changes)",
        (None, true) => "classic, production",
        (None, false) if app.worker.is_some() => "classic, dev (--prod switches to worker mode)",
        (None, false) => "classic, dev",
    };

    println!("Eien");
    println!("  app       {} ({})", app.framework, app.root.display());
    println!("  docroot   {}", app.docroot.display());
    println!("  mode      {mode}");
    println!("  threads   {threads}");
    println!(
        "  scripts   {} PHP file{}",
        app.php_files,
        if app.php_files == 1 { "" } else { "s" }
    );
    println!(
        "  runtime   {}",
        runtime
            .as_ref()
            .map_or("not installed".to_string(), |path| path.display().to_string())
    );

    for note in &app.notes {
        println!("  note      {note}");
    }

    if !start {
        return Ok(());
    }

    let written = config::write(&app, &settings).map_err(|e| format!("could not write config: {e}"))?;

    if options.dry_run {
        println!("\n# {}", written.caddyfile.display());
        print!("{}", config::caddyfile(&app, &settings));
        println!("\n# {}", written.ini_dir.join("99-eien.ini").display());
        print!("{}", config::php_ini(&app, &settings));

        return Ok(());
    }

    let runtime = runtime.ok_or("the runtime is not installed yet. Run: eien install")?;

    // The server's own "address in use" error would land in the log file, so check first.
    if TcpListener::bind(("0.0.0.0", settings.port)).is_err() {
        return Err(format!(
            "port {0} is already in use. Try: eien serve --port {1}",
            settings.port,
            settings.port + 1
        ));
    }

    let mut command = Command::new(runtime);

    if !options.verbose {
        let log_path = app.root.join(".eien").join("server.log");
        let log = File::create(&log_path).map_err(|e| format!("could not open the log file: {e}"))?;

        command.stderr(log);
        println!("  logs      {}", log_path.display());
    }

    println!("\n  http://localhost:{}\n", settings.port);

    command
        .arg("run")
        .arg("--config")
        .arg(&written.caddyfile)
        .args(["--adapter", "caddyfile"])
        .current_dir(&app.root)
        // The leading separator keeps any ini files the runtime already scans.
        .env(
            "PHP_INI_SCAN_DIR",
            format!(":{}", written.ini_dir.display()),
        );

    run(command)
}

#[cfg(unix)]
fn run(mut command: Command) -> Result<(), String> {
    use std::os::unix::process::CommandExt;

    // Replace this process so signals go straight to the server.
    Err(format!("could not start the runtime: {}", command.exec()))
}

#[cfg(not(unix))]
fn run(mut command: Command) -> Result<(), String> {
    let status = command
        .status()
        .map_err(|e| format!("could not start the runtime: {e}"))?;

    if status.success() {
        Ok(())
    } else {
        Err("the runtime exited with an error".into())
    }
}
