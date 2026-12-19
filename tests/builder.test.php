<?php

declare(strict_types=1);

use Leaf\Eien\Builder;

/**
 * A stand-in runtime that reports how it was started, so a built file can be run in tests
 */
function echoRuntime(string $path): string
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }

    file_put_contents($path, "#!/bin/sh\necho \"runtime \$* port=\$PORT app=\$EIEN_APP\"\n");
    chmod($path, 0755);

    return $path;
}

function mvcProject(): string
{
    return project([
        'public/index.php' => '<?php',
        'vendor/leafs/leaf/src/functions.php' => workerCore(),
        'app/routes/index.php' => '<?php',
        'storage/framework/views/.gitkeep' => '',
        'tests/example.test.php' => '<?php',
        'node_modules/pkg/index.js' => '',
        '.git/HEAD' => 'ref',
        '.env' => 'APP_KEY=secret',
        '.env.production' => 'APP_KEY=other',
        '.env.example' => 'APP_KEY=',
    ]);
}

/**
 * Run a built file the way a server would: its own unpack folder, its own working folder
 */
function runBuilt(string $file, string $args, string $cwd, array $env = []): string
{
    $vars = '';

    foreach ($env + ['EIEN_CACHE' => "$cwd/cache"] as $key => $value) {
        $vars .= $key . '=' . escapeshellarg($value) . ' ';
    }

    return (string) shell_exec('cd ' . escapeshellarg($cwd) . ' && ' . $vars . escapeshellarg($file) . " $args 2>&1");
}

test('the target defaults to this machine and accepts common spellings', function () {
    $root = project(['index.php' => '<?php']);

    expect(Builder::hostTarget('Linux', 'x86_64'))->toBe('linux-x86_64');
    expect(Builder::hostTarget('Darwin', 'arm64'))->toBe('mac-arm64');
    expect(Builder::hostTarget('Darwin', 'x86_64'))->toBeNull();
    expect(Builder::plan(['root' => $root, 'target' => 'linux-amd64'])['target'])->toBe('linux-x86_64');
    expect(Builder::plan(['root' => $root, 'target' => 'linux-arm64'])['target'])->toBe('linux-aarch64');
});

test('an unknown target is refused with the list of real ones', function () {
    $root = project(['index.php' => '<?php']);

    expect(fn () => Builder::plan(['root' => $root, 'target' => 'windows-x86_64']))
        ->toThrow(RuntimeException::class, 'linux-x86_64, linux-aarch64, mac-arm64');
});

test('Linux builds use the glibc runtime unless musl is asked for', function () {
    $root = project(['index.php' => '<?php']);

    expect(Builder::plan(['root' => $root, 'target' => 'linux-x86_64'])['asset'])->toBe('frankenphp-linux-x86_64-gnu');
    expect(Builder::plan(['root' => $root, 'target' => 'linux-x86_64', 'musl' => true])['asset'])->toBe('frankenphp-linux-x86_64');
    expect(Builder::plan(['root' => $root, 'target' => 'mac-arm64'])['asset'])->toBe('frankenphp-mac-arm64');
});

test('the file lands in build/ under a name made from the app folder', function () {
    $root = project(['index.php' => '<?php']);
    $plan = Builder::plan(['root' => $root, 'target' => 'linux-x86_64', 'name' => 'My Shop!']);

    expect($plan['name'])->toBe('my-shop');
    expect($plan['output'])->toBe("$root/build/my-shop");
});

test('the packed server config takes its paths, port and workers from the environment', function () {
    $config = Builder::caddyfile(Builder::plan(['root' => mvcProject(), 'target' => 'linux-x86_64']));

    expect($config)->toContain('root * "{$EIEN_APP}/public"');
    expect($config)->toContain('file "{$EIEN_APP}/public/index.php"');
    expect($config)->toContain(':{$PORT} {');
    expect($config)->toContain('num {$EIEN_THREADS}');
    expect($config)->toContain('opcache.validate_timestamps 0');
    expect($config)->not->toContain('watch');
    expect($config)->not->toContain('output file');
});

test('a build is one runnable file that leaves out secrets and dev folders', function () {
    $target = Builder::hostTarget();

    if ($target === null || PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('no build target for this machine');
    }

    $root = mvcProject();
    $built = Builder::build(['root' => $root, 'name' => 'shop', 'runtime' => echoRuntime("$root/../rt-" . basename($root))]);
    $GLOBALS['eienProjects'][] = dirname($root) . '/rt-' . basename($root);

    expect($built['output'])->toBe("$root/build/shop");
    expect(is_executable($built['output']))->toBeTrue();
    expect(fgets(fopen($built['output'], 'rb')))->toBe("#!/bin/sh\n");

    $cwd = project();
    $app = trim(runBuilt($built['output'], 'unpack', $cwd));

    expect($app)->toBe("$cwd/cache/shop-{$built['id']}/app");
    expect(is_file("$app/public/index.php"))->toBeTrue();
    expect(is_file("$app/vendor/leafs/leaf/src/functions.php"))->toBeTrue();
    expect(is_file("$app/.env.example"))->toBeTrue();
    expect(file_exists("$app/.env.production"))->toBeFalse();
    expect(file_exists("$app/.git"))->toBeFalse();
    expect(file_exists("$app/tests"))->toBeFalse();
    expect(file_exists("$app/node_modules"))->toBeFalse();
    expect(file_exists("$app/build"))->toBeFalse();
});

test('a built file serves on the chosen port and keeps env and storage in the folder it runs in', function () {
    if (Builder::hostTarget() === null || PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('no build target for this machine');
    }

    $root = mvcProject();
    $built = Builder::build(['root' => $root, 'name' => 'shop', 'runtime' => echoRuntime("$root/../rt-" . basename($root))]);
    $GLOBALS['eienProjects'][] = dirname($root) . '/rt-' . basename($root);

    $cwd = project(['.env' => 'APP_KEY=server']);
    $app = "$cwd/cache/shop-{$built['id']}/app";
    $out = runBuilt($built['output'], '--port 9123', $cwd);

    expect($out)->toContain('shop is on http://localhost:9123');
    expect($out)->toContain("runtime run --config $cwd/cache/shop-{$built['id']}/Caddyfile --adapter caddyfile port=9123 app=$app");
    expect(file_get_contents("$app/.env"))->toBe('APP_KEY=server');
    expect(is_link("$app/storage"))->toBeTrue();
    expect(is_file("$cwd/storage/framework/views/.gitkeep"))->toBeTrue();

    // what the app wrote survives the next start
    file_put_contents("$cwd/storage/kept.txt", 'data');
    runBuilt($built['output'], '', $cwd, ['PORT' => '9124']);

    expect(file_get_contents("$cwd/storage/kept.txt"))->toBe('data');
    expect(runBuilt($built['output'], 'php leaf db:migrate', $cwd))->toContain('runtime php-cli leaf db:migrate');
});

test('without an env file the app gets an empty one and the start says so', function () {
    if (Builder::hostTarget() === null || PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('no build target for this machine');
    }

    $root = mvcProject();
    $built = Builder::build(['root' => $root, 'name' => 'shop', 'runtime' => echoRuntime("$root/../rt-" . basename($root))]);
    $GLOBALS['eienProjects'][] = dirname($root) . '/rt-' . basename($root);

    $cwd = project();
    $out = runBuilt($built['output'], '', $cwd);

    expect($out)->toContain('no .env in');
    expect(file_get_contents("$cwd/cache/shop-{$built['id']}/app/.env"))->toBe('');
});

test('a file built for another machine refuses to start and says why', function () {
    $other = Builder::hostTarget() === 'mac-arm64' ? 'linux-x86_64' : 'mac-arm64';

    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('built files are shell scripts');
    }

    $root = project(['index.php' => '<?php']);
    $built = Builder::build(['root' => $root, 'target' => $other, 'runtime' => echoRuntime("$root/../rt-" . basename($root))]);
    $GLOBALS['eienProjects'][] = dirname($root) . '/rt-' . basename($root);

    expect(runBuilt($built['output'], '', project()))->toContain("was built for $other");
});
