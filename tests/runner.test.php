<?php

declare(strict_types=1);

use Leaf\Eien\Runner;

beforeEach(function () {
    // keep the machine's own runtime out of the picture
    putenv('EIEN_HOME=' . project());
});

test('a bare app is served from its own folder', function () {
    $root = project(['index.php' => '<?php']);

    $plan = Runner::plan(['root' => $root]);

    expect($plan['root'])->toBe($root);
    expect($plan['docroot'])->toBe($root);
    expect($plan['port'])->toBe(8000);
});

test('a Leaf MVC app is served from its public folder', function () {
    $root = project(['public/index.php' => '<?php', 'index.php' => '<?php']);

    expect(Runner::plan(['root' => $root])['docroot'])->toBe("$root/public");
});

test('a folder without an index.php is refused', function () {
    $root = project(['README.md' => '']);

    expect(fn () => Runner::plan(['root' => $root]))->toThrow(RuntimeException::class, 'no index.php found');
});

test('a path that is not a folder is refused', function () {
    expect(fn () => Runner::plan(['root' => '/definitely/not/here']))->toThrow(RuntimeException::class, 'is not a folder');
});

test('worker mode is used when the installed core supports it', function () {
    $root = project([
        'index.php' => '<?php',
        'vendor/leafs/leaf/src/functions.php' => workerCore(),
    ]);

    $plan = Runner::plan(['root' => $root]);

    expect($plan['worker'])->toBe("$root/index.php");
    expect($plan['mode'])->toBe('worker, watching for changes');
    expect($plan['notes'])->toBe([]);
});

test('an older core falls back to classic mode and says how to fix it', function () {
    $root = project([
        'index.php' => '<?php',
        'vendor/leafs/leaf/src/functions.php' => '<?php',
    ]);

    $plan = Runner::plan(['root' => $root]);

    expect($plan['worker'])->toBeNull();
    expect($plan['mode'])->toBe('classic, development');
    expect($plan['notes'][0])->toContain('composer update leafs/leaf');
});

test('--no-worker serves in classic mode without a note', function () {
    $root = project([
        'index.php' => '<?php',
        'vendor/leafs/leaf/src/functions.php' => workerCore(),
    ]);

    $plan = Runner::plan(['root' => $root, 'worker' => false]);

    expect($plan['worker'])->toBeNull();
    expect($plan['notes'])->toBe([]);
});

test('production turns file watching off and raises the worker count', function () {
    $root = project([
        'index.php' => '<?php',
        'vendor/leafs/leaf/src/functions.php' => workerCore(),
    ]);

    $dev = Runner::plan(['root' => $root]);
    $prod = Runner::plan(['root' => $root, 'prod' => true]);

    expect($dev['threads'])->toBe(4);
    expect($dev['watch'])->not->toBe([]);
    expect($prod['watch'])->toBe([]);
    expect($prod['threads'])->toBeGreaterThanOrEqual(2);
    expect($prod['mode'])->toBe('worker, production');
});

test('the watcher covers app code and skips what the app writes or installs', function () {
    $root = project([
        'index.php' => '<?php',
        'app/routes/index.php' => '<?php',
        'vendor/leafs/leaf/src/functions.php' => workerCore(),
        'node_modules/pkg/index.js' => '',
        'storage/logs/app.log' => '',
        '.git/config' => '',
    ]);

    $watch = Runner::plan(['root' => $root])['watch'];

    expect($watch)->toContain("$root/*.php");
    expect($watch)->toContain("$root/.env");
    expect($watch)->toContain("$root/app/**/*.php");
    expect(implode(' ', $watch))->not->toContain('vendor');
    expect(implode(' ', $watch))->not->toContain('node_modules');
    expect(implode(' ', $watch))->not->toContain('storage');
    expect(implode(' ', $watch))->not->toContain('.git');
});

test('the worker config boots the app once and keeps one spare thread', function () {
    $root = project([
        'public/index.php' => '<?php',
        'vendor/leafs/leaf/src/functions.php' => workerCore(),
    ]);

    $config = Runner::caddyfile(Runner::plan(['root' => $root, 'prod' => true, 'threads' => 6, 'port' => 9100]));

    expect($config)->toContain("file \"$root/public/index.php\"");
    expect($config)->toContain("\t\t\tnum 6");
    expect($config)->toContain("\t\tnum_threads 1");
    expect($config)->toContain(':9100 {');
    expect($config)->toContain("root * \"$root/public\"");
    expect($config)->toContain('php_ini opcache.validate_timestamps 0');
    expect($config)->not->toContain('watch ');
});

test('the classic config has no worker block', function () {
    $root = project(['index.php' => '<?php']);

    $config = Runner::caddyfile(Runner::plan(['root' => $root, 'threads' => 3]));

    expect($config)->not->toContain('worker {');
    expect($config)->toContain("\t\tnum_threads 3");
    expect($config)->toContain('php_ini opcache.validate_timestamps 1');
});

test('a development worker restarts when watched files change', function () {
    $root = project([
        'index.php' => '<?php',
        'vendor/leafs/leaf/src/functions.php' => workerCore(),
    ]);

    expect(Runner::caddyfile(Runner::plan(['root' => $root])))->toContain("watch \"$root/*.php\"");
});

test('private files are blocked when the project folder is the web root', function () {
    $bare = project(['index.php' => '<?php']);
    $mvc = project(['public/index.php' => '<?php']);

    expect(Runner::caddyfile(Runner::plan(['root' => $bare])))->toContain('respond @private 404');
    expect(Runner::caddyfile(Runner::plan(['root' => $mvc])))->not->toContain('@private');
});

test('localhost binds to both loopback addresses and 0.0.0.0 to everything', function () {
    $root = project(['index.php' => '<?php']);

    expect(Runner::caddyfile(Runner::plan(['root' => $root])))->toContain('bind 127.0.0.1 [::1]');
    expect(Runner::caddyfile(Runner::plan(['root' => $root, 'host' => '0.0.0.0'])))->not->toContain('bind ');
    expect(Runner::caddyfile(Runner::plan(['root' => $root, 'host' => '192.168.1.20'])))->toContain('bind 192.168.1.20');
});

test('requests are logged to stderr when asked for, and never in production', function () {
    $root = project(['index.php' => '<?php']);

    expect(Runner::caddyfile(Runner::plan(['root' => $root])))->not->toContain('output stderr');
    expect(Runner::caddyfile(Runner::plan(['root' => $root, 'requests' => true])))->toContain("log {\n\t\toutput stderr\n\t\tformat json");
    expect(Runner::caddyfile(Runner::plan(['root' => $root, 'requests' => true, 'prod' => true])))->not->toContain('output stderr');
});

test('the jit flag adds the tracing JIT settings', function () {
    $root = project(['index.php' => '<?php']);

    expect(Runner::caddyfile(Runner::plan(['root' => $root, 'jit' => true])))->toContain('php_ini opcache.jit tracing');
    expect(Runner::caddyfile(Runner::plan(['root' => $root])))->not->toContain('opcache.jit');
});

test('prepare writes the config into a self-ignoring .eien folder and returns the command', function () {
    $root = project(['index.php' => '<?php']);
    $runtime = fakeRuntime(project() . '/frankenphp');

    putenv("EIEN_RUNTIME=$runtime");

    $prepared = Runner::prepare(['root' => $root]);

    expect($prepared['binary'])->toBe($runtime);
    expect($prepared['args'])->toBe(['run', '--config', "$root/.eien/Caddyfile", '--adapter', 'caddyfile']);
    expect(file_get_contents("$root/.eien/.gitignore"))->toBe("*\n");
    expect(file_get_contents("$root/.eien/Caddyfile"))->toContain('php_server');
});
