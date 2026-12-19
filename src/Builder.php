<?php

declare(strict_types=1);

namespace Leaf\Eien;

/**
 * Packs a Leaf app and the runtime into one file that runs on a machine with no PHP.
 *
 * The file is a short shell script followed by a gzipped tar of the runtime, the app
 * and its server config. On first run it unpacks itself into a cache folder, then
 * starts the server from there.
 */
class Builder
{
    /** Targets Eien can build for, with the `uname` values each one runs on */
    public const TARGETS = [
        'linux-x86_64' => ['os' => 'Linux', 'arch' => 'x86_64 amd64', 'asset' => 'frankenphp-linux-x86_64'],
        'linux-aarch64' => ['os' => 'Linux', 'arch' => 'aarch64 arm64', 'asset' => 'frankenphp-linux-aarch64'],
        'mac-arm64' => ['os' => 'Darwin', 'arch' => 'arm64', 'asset' => 'frankenphp-mac-arm64'],
    ];

    protected const ALIASES = [
        'linux-amd64' => 'linux-x86_64',
        'linux-arm64' => 'linux-aarch64',
        'darwin-arm64' => 'mac-arm64',
        'macos-arm64' => 'mac-arm64',
    ];

    /** Left out of every build: version control, dev tooling and anything that holds secrets */
    protected const SKIP = ['.git', '.github', '.eien', '.idea', '.vscode', '.fleet', '.nova', '.DS_Store', 'node_modules', 'tests'];

    /**
     * The target this machine would build for by default, or null when FrankenPHP has no build for it
     */
    public static function hostTarget(?string $family = null, ?string $arch = null): ?string
    {
        $asset = Runtime::asset($family, $arch);

        foreach (static::TARGETS as $name => $target) {
            if ($target['asset'] === $asset) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Resolve the options into what will be built. Reads the project, writes nothing.
     *
     * Options: root, target, musl, output, name, runtime
     *
     * @return array<string, mixed>
     */
    public static function plan(array $options = []): array
    {
        $serve = Runner::plan(['root' => $options['root'] ?? (getcwd() ?: '.'), 'prod' => true]);
        $root = $serve['root'];

        $target = strtolower((string) ($options['target'] ?? static::hostTarget() ?? ''));
        $target = static::ALIASES[$target] ?? $target;

        if ($target === '') {
            throw new \RuntimeException('there is no FrankenPHP build for this machine. Pick one with --target: ' . implode(', ', array_keys(static::TARGETS)));
        }

        if (!isset(static::TARGETS[$target])) {
            throw new \RuntimeException("unknown target \"$target\". Pick one of: " . implode(', ', array_keys(static::TARGETS)));
        }

        $musl = (bool) ($options['musl'] ?? false);
        $asset = static::TARGETS[$target]['asset'];

        // FrankenPHP's own guide recommends its glibc build on Linux servers. The musl one is for Alpine.
        if (static::TARGETS[$target]['os'] === 'Linux' && !$musl) {
            $asset .= '-gnu';
        }

        $name = static::slug((string) ($options['name'] ?? basename($root)));
        $output = (string) ($options['output'] ?? ($root . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . $name));

        if ($output[0] !== DIRECTORY_SEPARATOR && !preg_match('/^[A-Za-z]:/', $output)) {
            $output = (getcwd() ?: '.') . DIRECTORY_SEPARATOR . $output;
        }

        $notes = $serve['notes'];

        if (static::hasDevPackages($root)) {
            $notes[] = 'vendor holds dev packages. Run composer install --no-dev first for a smaller file';
        }

        if (is_file("$root/package.json") && !is_dir($serve['docroot'] . '/build') && is_file("$root/vite.config.js")) {
            $notes[] = 'no built assets found. Run your asset build (npm run build) before eien build';
        }

        return [
            'root' => $root,
            'docroot' => $serve['docroot'],
            'worker' => $serve['worker'],
            'name' => $name,
            'target' => $target,
            'os' => static::TARGETS[$target]['os'],
            'arch' => static::TARGETS[$target]['arch'],
            'asset' => $asset,
            'output' => $output,
            'storage' => is_dir("$root/storage"),
            'env' => is_file("$root/.env") || is_file("$root/.env.example"),
            'runtime' => $options['runtime'] ?? null,
            'notes' => $notes,
        ];
    }

    /**
     * Build the file and return where it is and what went into it.
     *
     * @param callable|null $log Receives one-line progress messages
     * @return array{output: string, size: int, id: string, files: int, plan: array<string, mixed>}
     */
    public static function build(array $options = [], ?callable $log = null): array
    {
        $plan = static::plan($options);

        if (!static::hasTar()) {
            throw new \RuntimeException('eien build needs the tar command, which this machine does not have');
        }

        $runtime = $plan['runtime'] ?? Runtime::fetch($plan['asset'], $log);
        $stage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'eien-build-' . bin2hex(random_bytes(6));

        try {
            mkdir("$stage/payload", 0755, true);

            if ($log) {
                $log('Packing ' . $plan['root']);
            }

            $files = static::copyApp($plan['root'], "$stage/payload/app", $plan['output']);

            if (!@link($runtime, "$stage/payload/runtime") && !copy($runtime, "$stage/payload/runtime")) {
                throw new \RuntimeException("could not read the runtime at $runtime");
            }

            chmod("$stage/payload/runtime", 0755);
            file_put_contents("$stage/payload/Caddyfile", static::caddyfile($plan));

            // macOS tar adds its own file attributes, which Linux tar warns about on every file
            $tar = 'COPYFILE_DISABLE=1 tar %s -czf ' . escapeshellarg("$stage/payload.tgz") . ' -C ' . escapeshellarg("$stage/payload") . ' . 2>&1';

            exec(sprintf($tar, '--no-xattrs'), $output, $status);

            if ($status !== 0) {
                // a tar without that flag does not write the attributes either
                $output = [];
                exec(sprintf($tar, ''), $output, $status);
            }

            if ($status !== 0) {
                throw new \RuntimeException('could not pack the app: ' . implode(' ', $output));
            }

            $id = substr((string) hash_file('sha256', "$stage/payload.tgz"), 0, 12);
            $target = $plan['output'];

            if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
                throw new \RuntimeException('could not create ' . dirname($target));
            }

            $out = fopen($target . '.part', 'wb');
            $payload = fopen("$stage/payload.tgz", 'rb');

            if (!$out || !$payload) {
                throw new \RuntimeException("could not write $target");
            }

            fwrite($out, static::launcher($plan, $id));
            stream_copy_to_stream($payload, $out);
            fclose($payload);
            fclose($out);

            chmod($target . '.part', 0755);

            if (!rename($target . '.part', $target)) {
                throw new \RuntimeException("could not write $target");
            }
        } finally {
            static::remove($stage);
            isset($target) && is_file($target . '.part') && unlink($target . '.part');
        }

        clearstatcache(true, $target);

        return ['output' => $target, 'size' => (int) filesize($target), 'id' => $id, 'files' => $files, 'plan' => $plan];
    }

    /**
     * The server config that goes into the file. Paths, port and worker count are
     * placeholders the launcher fills from the environment when the file runs.
     */
    public static function caddyfile(array $plan): string
    {
        $inside = static fn (string $path): string => '{$EIEN_APP}' . str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($plan['root'])));

        return Runner::caddyfile([
            'root' => '{$EIEN_APP}',
            'docroot' => $inside($plan['docroot']),
            'port' => '{$PORT}',
            'host' => '0.0.0.0',
            'prod' => true,
            'worker' => $plan['worker'] ? $inside($plan['worker']) : null,
            'watch' => [],
            'threads' => '{$EIEN_THREADS}',
            'jit' => false,
            // a deployed app logs to stderr, where systemd, Docker and friends pick it up
            'verbose' => true,
            'requests' => false,
        ]);
    }

    /**
     * The shell script at the top of the file. Everything after its last line is the payload.
     */
    public static function launcher(array $plan, string $id): string
    {
        $script = (string) file_get_contents(__DIR__ . '/launcher.sh');
        $lines = substr_count($script, "\n") + 1;

        return strtr($script, [
            '__NAME__' => $plan['name'],
            '__ID__' => $id,
            '__TARGET__' => $plan['target'],
            '__OS__' => $plan['os'],
            '__ARCH__' => $plan['arch'],
            '__ENV__' => ($plan['env'] ?? false) ? 'yes' : 'no',
            '__BUILT__' => gmdate('Y-m-d H:i') . ' UTC',
            '__PAYLOAD_LINE__' => (string) $lines,
        ]);
    }

    /**
     * Copy the app into the build, following symlinks so linked packages come along,
     * and leaving out what must not ship. Returns the number of files copied.
     */
    protected static function copyApp(string $from, string $to, string $output, int $depth = 0): int
    {
        if ($depth > 40) {
            throw new \RuntimeException("$from is nested too deep to pack. A symlink may point back at its own parent");
        }

        mkdir($to, 0755, true);

        $count = 0;

        foreach (scandir($from) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || static::skipped($entry, $depth)) {
                continue;
            }

            $source = $from . DIRECTORY_SEPARATOR . $entry;

            // never pack an earlier build of this same file into the new one
            if ($source === $output || $source === $output . '.part') {
                continue;
            }

            if (is_dir($source)) {
                $count += static::copyApp($source, $to . DIRECTORY_SEPARATOR . $entry, $output, $depth + 1);
            } elseif (is_file($source)) {
                copy($source, $to . DIRECTORY_SEPARATOR . $entry);
                chmod($to . DIRECTORY_SEPARATOR . $entry, fileperms($source) & 0777);
                $count++;
            }
        }

        return $count;
    }

    protected static function skipped(string $entry, int $depth): bool
    {
        if (in_array($entry, static::SKIP, true) && ($depth === 0 || $entry === '.git' || $entry === '.DS_Store')) {
            return true;
        }

        // env files hold one machine's secrets and settings. The server brings its own.
        return $depth === 0 && ($entry === '.env' || (strpos($entry, '.env.') === 0 && $entry !== '.env.example'));
    }

    protected static function hasDevPackages(string $root): bool
    {
        $installed = "$root/vendor/composer/installed.json";

        if (!is_file($installed)) {
            return false;
        }

        $data = json_decode((string) file_get_contents($installed), true);

        return !empty($data['dev']) && !empty($data['dev-package-names']);
    }

    protected static function slug(string $name): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9_-]+/', '-', strtolower($name)), '-');

        return $slug === '' ? 'app' : $slug;
    }

    protected static function hasTar(): bool
    {
        exec('command -v tar 2>/dev/null', $output, $status);

        return $status === 0;
    }

    protected static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                static::remove($path . DIRECTORY_SEPARATOR . $entry);
            }
        }

        rmdir($path);
    }
}
