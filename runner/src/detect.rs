//! Works out what lives in a folder and how Eien should serve it.

use std::fs;
use std::path::{Path, PathBuf};

pub struct App {
    pub framework: &'static str,
    pub root: PathBuf,
    pub docroot: PathBuf,
    /// The script to run as a worker. For Leaf this is the app's own index.php:
    /// `app()->run()` turns into the request loop when it runs under a worker.
    pub worker: Option<PathBuf>,
    pub php_files: usize,
    pub notes: Vec<String>,
}

pub fn detect(root: &Path) -> Result<App, String> {
    let root = root
        .canonicalize()
        .map_err(|_| format!("{} is not a folder", root.display()))?;

    let composer = fs::read_to_string(root.join("composer.json")).unwrap_or_default();
    let requires = |package: &str| composer.contains(&format!("\"{package}\""));

    let is_leaf = requires("leafs/leaf") || requires("leafs/mvc") || requires("leafs/mvc-core");
    let framework = if is_leaf { "Leaf" } else { "PHP" };

    let docroot = if root.join("public/index.php").is_file() {
        root.join("public")
    } else if root.join("index.php").is_file() {
        root.clone()
    } else {
        return Err(format!(
            "no index.php found in {0}/public or {0}",
            root.display()
        ));
    };

    let mut notes = Vec::new();
    let mut worker = None;

    if is_leaf {
        if leaf_supports_workers(&root) {
            worker = Some(docroot.join("index.php"));
        } else {
            notes.push("worker mode needs a newer leafs/leaf. Run: composer update leafs/leaf".into());
        }
    }

    Ok(App {
        framework,
        php_files: count_php_files(&root),
        root,
        docroot,
        worker,
        notes,
    })
}

/// Leaf core carries the worker loop itself, so support is a property of the installed version.
fn leaf_supports_workers(root: &Path) -> bool {
    fs::read_to_string(root.join("vendor/leafs/leaf/src/App.php"))
        .map(|source| source.contains("LEAF_WORKER"))
        .unwrap_or(false)
}

/// Counts .php files so OPcache can be sized to hold every script in the app.
fn count_php_files(dir: &Path) -> usize {
    let Ok(entries) = fs::read_dir(dir) else {
        return 0;
    };

    let mut count = 0;

    for entry in entries.flatten() {
        let Ok(kind) = entry.file_type() else {
            continue;
        };

        let name = entry.file_name();
        let name = name.to_string_lossy();

        if kind.is_dir() {
            if name.starts_with('.') || name == "node_modules" {
                continue;
            }

            count += count_php_files(&entry.path());
        } else if kind.is_file() && name.ends_with(".php") {
            count += 1;
        }
    }

    count
}
