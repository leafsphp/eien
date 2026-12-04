<?php

declare(strict_types=1);

/**
 * Build a throwaway project folder and return its real path.
 *
 * @param array<string, string> $files Relative path => contents
 */
function project(array $files = []): string
{
    $root = sys_get_temp_dir() . '/eien-test-' . bin2hex(random_bytes(6));

    mkdir($root, 0755, true);

    foreach ($files as $path => $contents) {
        $full = "$root/$path";

        if (!is_dir(dirname($full))) {
            mkdir(dirname($full), 0755, true);
        }

        file_put_contents($full, $contents);
    }

    $GLOBALS['eienProjects'][] = $root;

    return realpath($root);
}

/**
 * The line in leafs/leaf that tells Eien the installed core has the worker loop
 */
function workerCore(): string
{
    return "<?php\n\\define('LEAF_WORKER', false);\n";
}

/**
 * A stand-in runtime: an executable that answers `version` with the given exit code
 */
function fakeRuntime(string $path, int $exitCode = 0): string
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }

    file_put_contents($path, "#!/bin/sh\necho \"FrankenPHP test\"\nexit $exitCode\n");
    chmod($path, 0755);

    return $path;
}

function removeFolder(string $folder): void
{
    if (!is_dir($folder)) {
        return;
    }

    foreach (scandir($folder) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $path = "$folder/$entry";

        is_dir($path) && !is_link($path) ? removeFolder($path) : unlink($path);
    }

    rmdir($folder);
}

uses()->afterEach(function () {
    foreach ($GLOBALS['eienProjects'] ?? [] as $root) {
        removeFolder($root);
    }

    $GLOBALS['eienProjects'] = [];

    putenv('EIEN_HOME');
    putenv('EIEN_RUNTIME');
})->in(__DIR__);
