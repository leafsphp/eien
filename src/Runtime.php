<?php

declare(strict_types=1);

namespace Leaf\Eien;

/**
 * Finds (or fetches) the FrankenPHP binary Eien runs apps on.
 */
class Runtime
{
    /** The FrankenPHP release Eien is tested against */
    public const VERSION = '1.14.2';

    protected const RELEASES = 'https://github.com/php/frankenphp/releases/download';

    /**
     * First PHP release on each branch that carries the security fixes
     * of 17 Dec 2026. A runtime below these gets a note at serve time.
     */
    public const PATCHED = [
        '8.2' => '8.2.37',
        '8.3' => '8.3.38',
        '8.4' => '8.4.29',
        '8.5' => '8.5.14',
        '8.6' => '8.6.1',
    ];

    /**
     * Folder Eien keeps its own files in, shared by every project
     */
    public static function home(): string
    {
        $base = getenv('EIEN_HOME') ?: ((getenv('HOME') ?: getenv('USERPROFILE') ?: sys_get_temp_dir()) . DIRECTORY_SEPARATOR . '.eien');

        return rtrim($base, '/\\');
    }

    public static function managedPath(): string
    {
        return static::home() . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'frankenphp';
    }

    /**
     * Order: $EIEN_RUNTIME, then a FrankenPHP on the PATH, then ~/.eien/bin/frankenphp.
     * One on the PATH comes from a package manager, which keeps it patched, so it
     * wins over the copy Eien downloaded.
     */
    public static function locate(): ?string
    {
        $custom = getenv('EIEN_RUNTIME');

        if ($custom && is_file($custom)) {
            return $custom;
        }

        foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '') as $dir) {
            $candidate = $dir . DIRECTORY_SEPARATOR . 'frankenphp';

            if ($dir !== '' && is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        if (is_file(static::managedPath())) {
            return static::managedPath();
        }

        return null;
    }

    /**
     * Name of the prebuilt binary for a machine (this one by default), or null when
     * Eien has none to fetch. FrankenPHP publishes no Intel Mac build, and its Windows
     * build is a zip Eien does not unpack yet.
     */
    public static function asset(?string $family = null, ?string $arch = null): ?string
    {
        $family = $family ?? PHP_OS_FAMILY;
        $arch = strtolower($arch ?? php_uname('m'));
        $arm = in_array($arch, ['arm64', 'aarch64'], true);
        $intel = in_array($arch, ['x86_64', 'amd64'], true);

        if ($family === 'Darwin') {
            return $arm ? 'frankenphp-mac-arm64' : null;
        }

        if ($family === 'Linux') {
            return $arm ? 'frankenphp-linux-aarch64' : ($intel ? 'frankenphp-linux-x86_64' : null);
        }

        return null;
    }

    /**
     * Can Eien run here at all? True when a runtime is present or can be fetched.
     */
    public static function supported(): bool
    {
        return static::locate() !== null || static::asset() !== null;
    }

    public static function downloadUrl(): string
    {
        $asset = static::asset();

        if ($asset === null) {
            throw new \RuntimeException('there is no FrankenPHP build for ' . PHP_OS_FAMILY . '/' . php_uname('m') . ' yet');
        }

        return static::RELEASES . '/v' . static::VERSION . '/' . $asset;
    }

    /**
     * Download the runtime into ~/.eien and return its path
     *
     * @param callable|null $log Receives one-line progress messages
     */
    public static function install(?callable $log = null, bool $again = false): string
    {
        $url = static::downloadUrl();
        $target = static::managedPath();
        $partial = $target . '.part';

        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
            throw new \RuntimeException('could not create ' . dirname($target));
        }

        if ($log) {
            $log('Fetching FrankenPHP ' . static::VERSION . ($again ? ' again for its latest PHP build' : ' (shared by all your apps)'));
        }

        if (!static::download($url, $partial)) {
            is_file($partial) && unlink($partial);

            throw new \RuntimeException("could not download $url");
        }

        chmod($partial, 0755);

        // a cut-off download or an error page saved as the binary would only fail later, at serve time
        if (!static::runs($partial)) {
            is_file($partial) && unlink($partial);

            throw new \RuntimeException("the runtime downloaded from $url does not run on this machine. Try again, or install FrankenPHP yourself and point EIEN_RUNTIME at it");
        }

        if (!rename($partial, $target)) {
            throw new \RuntimeException("could not move the runtime to $target");
        }

        return $target;
    }

    /**
     * A prebuilt binary for any machine, kept in ~/.eien/runtimes for `eien build`.
     * Asks the server for a newer copy each time, so a build picks up FrankenPHP's
     * rebuilds, and keeps the copy it has when the download cannot be reached.
     *
     * @param callable|null $log Receives one-line progress messages
     */
    public static function fetch(string $asset, ?callable $log = null): string
    {
        $target = static::home() . DIRECTORY_SEPARATOR . 'runtimes' . DIRECTORY_SEPARATOR . static::VERSION . DIRECTORY_SEPARATOR . $asset;
        $partial = $target . '.part';
        $url = static::RELEASES . '/v' . static::VERSION . '/' . $asset;
        $have = is_file($target);

        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
            throw new \RuntimeException('could not create ' . dirname($target));
        }

        if ($log) {
            $log($have ? "Checking for a newer $asset" : 'Fetching ' . $asset . ' (FrankenPHP ' . static::VERSION . ', kept for later builds)');
        }

        $ok = static::download($url, $partial, $have ? $target : null);

        if ($ok && is_file($partial) && filesize($partial) > 0) {
            chmod($partial, 0755);
            rename($partial, $target);
        } else {
            is_file($partial) && unlink($partial);
        }

        if (!is_file($target)) {
            throw new \RuntimeException("could not download $url");
        }

        return $target;
    }

    /**
     * Does the binary at this path start and report its version?
     */
    public static function runs(string $binary): bool
    {
        if (!is_file($binary) || !is_executable($binary)) {
            return false;
        }

        exec(escapeshellarg($binary) . ' version 2>&1', $output, $status);

        return $status === 0;
    }

    /**
     * Did Eien download this binary itself?
     */
    public static function managed(string $binary): bool
    {
        return $binary === static::managedPath();
    }

    /**
     * FrankenPHP and PHP versions of a binary, or null when it does not say
     *
     * @return array{frankenphp: string, php: string}|null
     */
    public static function describe(string $binary): ?array
    {
        if (!is_file($binary) || !is_executable($binary)) {
            return null;
        }

        exec(escapeshellarg($binary) . ' version 2>&1', $output, $status);

        return $status === 0 ? static::parseVersion(implode("\n", $output)) : null;
    }

    /**
     * Read "FrankenPHP v1.14.1 PHP 8.6.0 Caddy v2.11.9 ..."
     *
     * @return array{frankenphp: string, php: string}|null
     */
    public static function parseVersion(string $output): ?array
    {
        if (!preg_match('/FrankenPHP\s+v?(\S+)\s+PHP\s+(\d+\.\d+\.\d+)/', $output, $found)) {
            return null;
        }

        return ['frankenphp' => $found[1], 'php' => $found[2]];
    }

    /**
     * The PHP release this version should move to for the latest security
     * fixes, or null when it already has them (or its branch is not listed).
     */
    public static function behind(string $php): ?string
    {
        $branch = implode('.', array_slice(explode('.', $php), 0, 2));
        $patched = static::PATCHED[$branch] ?? null;

        return $patched !== null && version_compare($php, $patched, '<') ? $patched : null;
    }

    /**
     * Why a runtime should be updated, or null when it is current: its FrankenPHP is
     * older than the release Eien is tested against, or its PHP misses security fixes.
     *
     * @param array{frankenphp: string, php: string} $versions
     */
    public static function stale(array $versions): ?string
    {
        if (preg_match('/^\d+(\.\d+)+$/', $versions['frankenphp']) && version_compare($versions['frankenphp'], static::VERSION, '<')) {
            return "FrankenPHP {$versions['frankenphp']} is missing the security fixes in " . static::VERSION;
        }

        $patched = static::behind($versions['php']);

        return $patched === null ? null : "PHP {$versions['php']} is missing the security fixes in PHP $patched";
    }

    /**
     * Fetch the runtime again. FrankenPHP rebuilds its binaries when PHP ships
     * security fixes, and the copy in ~/.eien only changes when this runs.
     *
     * @return array{path: string, before: ?string, after: ?string}
     */
    public static function update(?callable $log = null): array
    {
        $before = static::describe(static::managedPath());
        $path = static::install($log, true);
        $after = static::describe($path);

        return ['path' => $path, 'before' => $before['php'] ?? null, 'after' => $after['php'] ?? null];
    }

    /**
     * @param string|null $newerThan Only download when the server's copy is newer than this file
     */
    protected static function download(string $url, string $to, ?string $newerThan = null): bool
    {
        // curl shows a progress bar and resumes cleanly; fall back to PHP streams without it
        if (static::hasCurlBinary()) {
            $onlyNewer = $newerThan === null ? '' : ' -z ' . escapeshellarg($newerThan);

            passthru('curl -fL --progress-bar' . $onlyNewer . ' -o ' . escapeshellarg($to) . ' ' . escapeshellarg($url), $status);

            return $status === 0;
        }

        if ($newerThan !== null) {
            return false;
        }

        $source = @fopen($url, 'rb');

        if (!$source) {
            return false;
        }

        $copied = stream_copy_to_stream($source, fopen($to, 'wb'));

        fclose($source);

        return $copied !== false && $copied > 0;
    }

    protected static function hasCurlBinary(): bool
    {
        exec('command -v curl 2>/dev/null', $output, $status);

        return $status === 0;
    }
}
