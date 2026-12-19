<!-- markdownlint-disable no-inline-html -->
<p align="center">
  <br><br>
  <img src="https://leafphp.dev/logo-circle.png" height="100"/>
  <br>
</p>

<h1 align="center">Leaf Eien</h1>

<br />

Eien is Leaf's runtime. It runs your Leaf app on [FrankenPHP](https://frankenphp.dev) in worker mode, where the app boots once and every request after that is served from memory. Your code stays the same: install Eien and `leaf serve` starts using it.

```bash
leaf install eien
leaf serve
```

> **Preview.** Worker mode lives on the `v5.x` branches of Leaf, its modules and this package, and is not in a tagged release yet. See [Trying it](#trying-it) for the versions to install today.

## How it works

On a classic setup PHP starts from nothing on every request and rebuilds your whole app before answering. Under Eien your `index.php` runs once per worker, and when it reaches `app()->run()` Leaf stays there and handles requests in a loop. Routes, middleware, config and loaded classes stay in memory, while each request gets its own request and response objects.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

app()->get('/', function () {
    return response()->json(['message' => 'Hello']);
});

app()->run();
```

That file is a complete Eien app. Leaf MVC apps work the same way.

## Trying it

Until the tagged release, install the development versions of Eien, Leaf core and the HTTP module:

```bash
leaf install eien@v5.x-dev leaf@v5.x-dev http@v5.x-dev
```

If your app uses Auth, Form, Lingo, Inertia, CSRF, CORS, Vite or Mail, install their `v5.x-dev` versions as well. Those versions clear their per-request state between requests in a worker.

Then serve your app the way you always have:

```bash
leaf serve
```

The first run downloads FrankenPHP, about 206 MB, into `~/.eien`, which happens once and is shared by all your apps. After that, `leaf serve` runs your app in worker mode and restarts the workers whenever you edit a PHP file or your `.env`, so you still see changes on the next request.

| Command | What it does |
| :-- | :-- |
| `leaf serve` | Serves the app on Eien in worker mode, restarting workers when files change |
| `leaf serve --prod` | Serves the way production does: no file watching, no file checks, two workers per CPU core |
| `leaf serve --classic` | Uses PHP's built-in server, as if Eien was not installed |

Every request prints one line with the time, status, method, path and how long it took.

The `leaf serve` integration needs Leaf CLI 5.1 and, for MVC apps, `leafs/mvc-core` 5.3. `--classic` and the request lines need Leaf CLI 5.2 and `leafs/mvc-core` 5.7, and before those the flag is `--no-eien`, which still works. On older versions, or on a server where the Leaf CLI is not installed, use the command that ships with the package:

```bash
php vendor/bin/eien serve --prod
```

| Command | What it does |
| :-- | :-- |
| `eien serve` | Same as `leaf serve` with Eien installed |
| `eien info` | Shows how Eien would serve the app, without starting anything |
| `eien install` | Downloads FrankenPHP into `~/.eien` |

`serve` and `info` accept `--port`, `--host`, `--prod`, `--threads`, `--no-worker`, `--no-watch`, `--jit` and `--verbose`. Run `php vendor/bin/eien help` for details.

Eien writes the server config it generates into a `.eien` folder in your project on every run, along with the server's log. That folder ignores itself in git. On Windows and on Intel Macs, where Eien has no runtime to download, `leaf serve` keeps using PHP's built-in server. The same happens when the download fails. With `--prod` Eien stops with an error instead, since PHP's built-in server is not meant for production.

### One file to deploy

`eien build` packs your app and the runtime into a single file. Copy it to a server and run it. The server needs no PHP, no web server and no Composer.

```bash
php vendor/bin/eien build --target linux-x86_64
```

```bash
./build/my-app --port 8080
```

The file is written to `build/`, named after your app folder. Targets are `linux-x86_64`, `linux-aarch64` and `mac-arm64`, and you can build any of them from any of them. Without `--target` you get a file for the machine you are on.

What goes in and what stays out:

- Your app and its `vendor` folder go in as they are. Run `composer install --no-dev` and your asset build first.
- `.env` files never go in. The file reads `.env` from the folder you run it in, and real environment variables work too.
- `.git`, `node_modules`, `tests` and editor folders are left out.

What happens when it runs:

- On first start it unpacks into `~/.cache/eien` and removes older builds of the same app. Later starts skip that step.
- `storage/` is created in the folder you run it in, starting from the copy in your project, and stays there across new builds. Anything your app writes outside `storage/` is replaced by the next build.
- `./my-app php leaf db:migrate` runs a script inside the app with the packed PHP.
- `PORT`, `EIEN_THREADS`, `EIEN_STORAGE` and `EIEN_CACHE` change the port, the worker count and the two folders.

Linux builds use FrankenPHP's glibc runtime, which suits Debian, Ubuntu and most servers. Pass `--musl` for Alpine. The server needs `sh`, `tar` and `gzip`, which every common distribution has.

A built file carries the PHP it was built with. Build again after a PHP security release, since each build fetches the newest runtime.

### Updating the runtime

PHP ships security fixes every few weeks, and FrankenPHP rebuilds its binaries with them. The copy Eien downloaded stays as it was until you fetch it again:

```bash
php vendor/bin/eien update
```

`eien serve` and `eien info` show the PHP version of the runtime, and print a note when it is older than the latest security release Eien knows about. A FrankenPHP you installed yourself is yours to update, with the package manager that installed it.

### In production

The FrankenPHP that Eien downloads is the standalone binary. It is there so `leaf serve` works on your machine with nothing to set up. Don't serve production traffic with it:

- On Linux the standalone binary is built against musl, and FrankenPHP's own [performance guide](https://frankenphp.dev/docs/performance/) recommends a glibc build for production because PHP runs slower on musl.
- Eien only replaces it when you run `eien update`, so it does not pick up later PHP security fixes by itself.

On a server, install FrankenPHP from its [deb, rpm or apk packages](https://frankenphp.dev/docs/#getting-started) and let your package manager keep it up to date. Eien looks for a runtime in this order and downloads one only when it finds none:

1. The binary the `EIEN_RUNTIME` environment variable points at
2. A `frankenphp` on your `PATH`, which is where the system packages put it
3. The copy Eien downloaded into `~/.eien`

So with the package installed, the same command serves your app on it and nothing is downloaded:

```bash
php vendor/bin/eien serve --prod
```

Run `php vendor/bin/eien info` to see which runtime Eien will use. To use a build that is not on your `PATH`, point Eien at it:

```bash
EIEN_RUNTIME=/opt/frankenphp/frankenphp php vendor/bin/eien serve --prod
```

If you deploy with containers, start from FrankenPHP's Debian-based [Docker image](https://frankenphp.dev/docs/docker/) and rebuild it regularly.

### Without Eien

Eien is a thin layer over FrankenPHP. If you already have FrankenPHP installed you can point it at your entry file yourself:

```bash
# Leaf MVC
frankenphp php-server --root public --worker public/index.php --listen :8000

# Leaf
frankenphp php-server --worker index.php --listen :8000
```

## What to know about worker mode

- **Code edits restart the workers.** A worker keeps your code in memory, so in development Eien watches your PHP files and `.env` and restarts the workers when they change. With `--prod` nothing is watched and a deploy needs a server restart.
- **Statics and singletons outlive the request.** Anything you keep in a static property or a global is still there for the next request, which may be a different visitor. Keep per-visitor data in the session, the database or the request.
- **Use the response helpers to end a request early.** `response()->exit()`, `response()->redirect()` and `app()->halt()` end the request and keep the worker running. A failed CSRF check, an auth middleware that turns a visitor away and a CORS preflight do the same. A raw `exit()` or `die()` still returns the right response, but the worker has to boot again afterwards.
- **Sessions are isolated between requests** by FrankenPHP itself.

Leaf's Auth, Form, Lingo, Inertia, CSRF, CORS, Vite, Mail and database modules reset their per-request state between requests on their `v5.x` branches. A transaction a request leaves open is rolled back when the request ends, and Leaf Db reconnects when the database server has closed an idle connection. The cache, Redis, queue, file system, session and cookie modules were reviewed and needed no changes.

Packages that keep request data on long-lived objects can register a reset with `Leaf\App::onWorkerRequest()`, which Leaf runs before every request a worker serves. `Leaf\App::afterWorkerRequest()` runs right after a request instead, for things that must be released straight away. A package that ends a request itself can call `Leaf\Http\Halt::now()` where it used to call `exit`.

## Benchmarks

Measured on a 15-core Mac with a fresh Leaf MVC app, 32 connections, median of three runs, no database:

| Route | Classic mode | Worker mode |
| :-- | :-- | :-- |
| JSON response | 10,681 req/s | 54,671 req/s |
| Route with a parameter | 10,698 req/s | 54,968 req/s |
| Blade view | 9,013 req/s | 26,449 req/s |

Your numbers will differ with hardware and with what your routes do. Routes that spend most of their time in the database gain less, since worker mode removes boot time and leaves query time as it is.

To run the comparison against your own app, clone this repository and build the load generator, which needs [Rust](https://rustup.rs):

```bash
cargo build --release --manifest-path bench/Cargo.toml
```

```bash
bench/run.sh /path/to/your/app /some-route /another-route
```

`bench/profile.php` times each stage of a warm request inside PHP, and `bench/load.rs` is the load generator the script uses.

## What Eien does not do yet

- WebSockets. `app()->ws()` was removed in Leaf 5 and Eien does not replace it yet.
- Windows and Intel Macs. FrankenPHP publishes a Windows build that Eien does not use yet, and it has no Intel Mac build.
- Native extensions. Eien runs stock FrankenPHP today and ships no compiled code of its own.

## In this repository

| Path | What it is |
| :-- | :-- |
| `src/` | The runner: works out how to serve an app, writes the server config and fetches FrankenPHP |
| `tests/` | Tests for the runner. Run them with `composer test` |
| `bin/eien` | The `eien` command |
| `bench/` | The benchmark script, load generator and request profiler. Not shipped in the Composer package. |

The earlier Swoole-based Eien (versions up to 0.3) is no longer maintained.

## Contributing

We are glad to have you. All contributions are welcome! To get started, familiarize yourself with our [contribution guide](https://leafphp.dev/community/contributing.html) and you'll be ready to make your first pull request 🚀.

To report a security vulnerability, you can reach out to [@mychidarko](https://twitter.com/mychidarko) or [@leafphp](https://twitter.com/leafphp) on twitter. We will coordinate the fix and eventually commit the solution in this project.

### Code contributors

<table>
	<tr>
		<td align="center">
			<a href="https://github.com/mychidarko">
				<img src="https://avatars.githubusercontent.com/u/26604242?v=4" width="120px" alt=""/>
				<br />
				<sub>
					<b>Michael Darko</b>
				</sub>
			</a>
		</td>
	</tr>
</table>

## Sponsoring Leaf

Your cash contributions go a long way to help us make Leaf even better for you. You can sponsor Leaf and any of our packages on [open collective](https://opencollective.com/leaf) or check the [contribution page](https://leafphp.dev/support/) for a list of ways to contribute.

And to all our existing cash/code contributors, we love you all ❤️

### Cash contributors

You can view all sponsors @ [https://leafphp.dev/#sponsors](https://leafphp.dev/#sponsors)
