<!-- markdownlint-disable no-inline-html -->
<p align="center">
  <br><br>
  <img src="https://leafphp.dev/logo-circle.png" height="100"/>
  <br>
</p>

<h1 align="center">Leaf Eien</h1>

<br />

Eien is Leaf's runtime. It runs your Leaf app on [FrankenPHP](https://frankenphp.dev) in worker mode, where the app boots once and every request after that is served from memory. Your code stays the same: the `index.php` that runs under PHP-FPM or `leaf serve` runs under Eien.

> **Preview.** Worker mode lives on the `v5.x` branches of Leaf and its modules and is not in a tagged release yet. The `eien` command is built from source for now.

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

Worker mode needs the development versions of Leaf core and the HTTP module:

```bash
composer require leafs/leaf:v5.x-dev leafs/http:v5.x-dev
```

If your app uses Auth, Form, Lingo or Inertia, require their `v5.x-dev` versions as well. Those versions clear their per-request state between requests in a worker.

### Build the eien command

You need [Rust](https://rustup.rs).

```bash
git clone -b v5.x https://github.com/leafsphp/eien
cd eien/runner
cargo build --release
```

The binary is left at `runner/target/release/eien`. Put it somewhere on your `PATH`, then download the FrankenPHP runtime once:

```bash
eien install
```

### Serve your app

Run this inside a Leaf project:

```bash
eien serve --prod
```

| Command | What it does |
| :-- | :-- |
| `eien serve` | Serves the app in classic mode, so code edits show up on the next request |
| `eien serve --prod` | Serves the app in worker mode with file checks turned off |
| `eien info` | Shows what Eien detected and how it would serve the app, without starting anything |
| `eien install` | Downloads FrankenPHP into `~/.eien` |

`serve` and `info` accept `--port`, `--threads`, `--worker`, `--no-worker`, `--jit`, `--dry-run` and `--verbose`. Run `eien help` for details.

Eien writes the server config it generates into a `.eien` folder in your project on every run. That folder ignores itself in git.

### Without the eien command

If you already have FrankenPHP installed you can skip the build and point it at your entry file:

```bash
# Leaf MVC
frankenphp php-server --root public --worker public/index.php --listen :8000

# Leaf
frankenphp php-server --worker index.php --listen :8000
```

## What to know about worker mode

- **Code edits need a restart.** A worker keeps your code in memory, which is why `eien serve` without `--prod` stays in classic mode.
- **Statics and singletons outlive the request.** Anything you keep in a static property or a global is still there for the next request, which may be a different visitor. Keep per-visitor data in the session, the database or the request.
- **Use the response helpers to end a request early.** `response()->exit()`, `response()->redirect()` and `app()->halt()` end the request and keep the worker running. A raw `exit()` or `die()` still returns the right response, but the worker has to boot again afterwards.
- **Sessions are isolated between requests** by FrankenPHP itself.

Leaf's Auth, Form, Lingo, Inertia and CSRF modules reset their per-request state before each request on their `v5.x` branches. The database, queue, cache, Redis, mail, file system and Vite modules have not been reviewed for worker mode yet.

Packages that keep request data on long-lived objects can register a reset with `Leaf\App::onWorkerRequest()`, which Leaf runs before every request a worker serves.

## Benchmarks

Measured on a 15-core Mac with a fresh Leaf MVC app, 32 connections, median of three runs, no database:

| Route | Classic mode | Worker mode |
| :-- | :-- | :-- |
| JSON response | 10,681 req/s | 54,671 req/s |
| Route with a parameter | 10,698 req/s | 54,968 req/s |
| Blade view | 9,013 req/s | 26,449 req/s |

Your numbers will differ with hardware and with what your routes do. Routes that spend most of their time in the database gain less, since worker mode removes boot time and leaves query time as it is.

To run the comparison against your own app, build the runner, run `eien install`, then:

```bash
cd runner
bench/run.sh /path/to/your/app /some-route /another-route
```

`bench/profile.php` times each stage of a warm request inside PHP, and `bench/load.rs` is the load generator the script uses.

## What Eien does not do yet

- WebSockets. `app()->ws()` was removed in Leaf 5 and Eien does not replace it yet.
- Worker mode while developing. Eien does not watch your files yet.
- Prebuilt binaries. The `eien` command has to be built from source.

## In this repository

| Path | What it is |
| :-- | :-- |
| `runner/` | The `eien` command, written in Rust |
| `runner/bench/` | The benchmark script, load generator and request profiler |
| `src/`, `test/` | The earlier Swoole-based Eien. It is no longer maintained and is kept for reference. |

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
