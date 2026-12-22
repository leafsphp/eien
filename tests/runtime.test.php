<?php

declare(strict_types=1);

use Leaf\Eien\Runtime;

/**
 * Runtime with the network taken out: "downloads" a local stand-in instead
 */
class OfflineRuntime extends Runtime
{
    public static int $exitCode = 0;

    public static bool $reachable = true;

    protected static function download(string $url, string $to, ?string $newerThan = null): bool
    {
        if (!static::$reachable) {
            return false;
        }

        fakeRuntime($to, static::$exitCode);

        return true;
    }
}

beforeEach(function () {
    $this->home = project();

    putenv("EIEN_HOME={$this->home}");

    // a FrankenPHP installed on this machine must not decide what these tests find
    $this->path = getenv('PATH');
    putenv('PATH=' . project());

    OfflineRuntime::$exitCode = 0;
    OfflineRuntime::$reachable = true;
});

afterEach(function () {
    putenv("PATH={$this->path}");
});

test('EIEN_HOME decides where the shared runtime lives', function () {
    expect(Runtime::home())->toBe($this->home);
    expect(Runtime::managedPath())->toBe("{$this->home}/bin/frankenphp");
});

test('EIEN_RUNTIME wins over the managed runtime', function () {
    fakeRuntime(Runtime::managedPath());
    $custom = fakeRuntime(project() . '/my-frankenphp');

    putenv("EIEN_RUNTIME=$custom");

    expect(Runtime::locate())->toBe($custom);
});

test('the managed runtime is found once it is installed', function () {
    fakeRuntime(Runtime::managedPath());

    expect(Runtime::locate())->toBe(Runtime::managedPath());
});

test('a FrankenPHP on the PATH wins over the managed runtime', function () {
    fakeRuntime(Runtime::managedPath());

    $bin = project();
    $system = fakeRuntime("$bin/frankenphp");

    putenv("PATH=$bin");

    expect(Runtime::locate())->toBe($system);
});

test('EIEN_RUNTIME wins over a FrankenPHP on the PATH', function () {
    $bin = project();
    fakeRuntime("$bin/frankenphp");
    $custom = fakeRuntime(project() . '/my-frankenphp');

    putenv("PATH=$bin");
    putenv("EIEN_RUNTIME=$custom");

    expect(Runtime::locate())->toBe($custom);
});

test('the download points at the pinned release for this machine', function () {
    $asset = Runtime::asset();

    if ($asset === null) {
        expect(fn () => Runtime::downloadUrl())->toThrow(RuntimeException::class);

        return;
    }

    expect($asset)->toStartWith('frankenphp-');
    expect(Runtime::downloadUrl())->toBe('https://github.com/php/frankenphp/releases/download/v' . Runtime::VERSION . '/' . $asset);
});

test('only machines FrankenPHP has a build for get a download', function () {
    expect(Runtime::asset('Darwin', 'arm64'))->toBe('frankenphp-mac-arm64');
    expect(Runtime::asset('Linux', 'x86_64'))->toBe('frankenphp-linux-x86_64');
    expect(Runtime::asset('Linux', 'aarch64'))->toBe('frankenphp-linux-aarch64');

    expect(Runtime::asset('Darwin', 'x86_64'))->toBeNull();
    expect(Runtime::asset('Windows', 'AMD64'))->toBeNull();
    expect(Runtime::asset('Linux', 'riscv64'))->toBeNull();
    expect(Runtime::asset('BSD', 'amd64'))->toBeNull();
});

test('install puts a working runtime in place and reports progress', function () {
    $lines = [];

    $path = OfflineRuntime::install(function (string $line) use (&$lines) {
        $lines[] = $line;
    });

    expect($path)->toBe("{$this->home}/bin/frankenphp");
    expect(is_executable($path))->toBeTrue();
    expect(file_exists("$path.part"))->toBeFalse();
    expect($lines[0])->toContain(Runtime::VERSION);
})->skip(fn () => Runtime::asset() === null, 'no FrankenPHP build for this machine');

test('a download that does not run is thrown away', function () {
    OfflineRuntime::$exitCode = 1;

    expect(fn () => OfflineRuntime::install())->toThrow(RuntimeException::class, 'does not run on this machine');
    expect(file_exists(Runtime::managedPath()))->toBeFalse();
    expect(file_exists(Runtime::managedPath() . '.part'))->toBeFalse();
})->skip(fn () => Runtime::asset() === null, 'no FrankenPHP build for this machine');

test('a failed download leaves nothing behind', function () {
    OfflineRuntime::$reachable = false;

    expect(fn () => OfflineRuntime::install())->toThrow(RuntimeException::class, 'could not download');
    expect(file_exists(Runtime::managedPath() . '.part'))->toBeFalse();
})->skip(fn () => Runtime::asset() === null, 'no FrankenPHP build for this machine');

test('runs() tells a working binary from a broken or missing one', function () {
    expect(Runtime::runs(fakeRuntime(project() . '/ok')))->toBeTrue();
    expect(Runtime::runs(fakeRuntime(project() . '/broken', 1)))->toBeFalse();
    expect(Runtime::runs('/definitely/not/here'))->toBeFalse();
});

test('the version line gives the FrankenPHP and PHP versions', function () {
    $versions = Runtime::parseVersion('FrankenPHP v1.14.1 PHP 8.6.0 Caddy v2.11.9 h1:abc=');

    expect($versions)->toBe(['frankenphp' => '1.14.1', 'php' => '8.6.0']);
    expect(Runtime::parseVersion('command not found'))->toBeNull();
});

test('a PHP below the patched release of its branch is behind', function () {
    expect(Runtime::behind('8.6.0'))->toBe('8.6.1');
    expect(Runtime::behind('8.4.28'))->toBe('8.4.29');
    expect(Runtime::behind('8.3.38'))->toBeNull();
    expect(Runtime::behind('8.6.2'))->toBeNull();
    expect(Runtime::behind('9.0.0'))->toBeNull();
});

test('only the copy in the Eien folder counts as managed', function () {
    expect(Runtime::managed(Runtime::managedPath()))->toBeTrue();
    expect(Runtime::managed('/usr/bin/frankenphp'))->toBeFalse();
});

test('a runtime is stale when its FrankenPHP or its PHP is behind', function () {
    expect(Runtime::stale(['frankenphp' => '1.14.1', 'php' => '8.6.1']))->toBe('FrankenPHP 1.14.1 is missing the security fixes in ' . Runtime::VERSION);
    expect(Runtime::stale(['frankenphp' => Runtime::VERSION, 'php' => '8.6.0']))->toBe('PHP 8.6.0 is missing the security fixes in PHP 8.6.1');
    expect(Runtime::stale(['frankenphp' => Runtime::VERSION, 'php' => '8.6.1']))->toBeNull();
    expect(Runtime::stale(['frankenphp' => 'test', 'php' => '8.6.1']))->toBeNull();
});
