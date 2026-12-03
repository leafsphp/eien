<?php

/**
 * Where does a warm (worker mode) Leaf request spend its time?
 *
 *   php -d opcache.enable_cli=1 bench/profile.php <path-to-app>/vendor/autoload.php
 *
 * Boots Leaf once, then times each stage of a request in a tight loop, the same way a
 * worker serves it. Numbers are microseconds per request, PHP side only: no server,
 * no network. Compare them with the full cost of a request under load to see how
 * much a native (Rust) version of any stage could win.
 */

require $argv[1] ?? exit("usage: profile.php <vendor/autoload.php>\n");

$iterations = (int) ($argv[2] ?? 200_000);

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['HTTP_HOST'] = 'localhost';

$users = [];

for ($id = 1; $id <= 25; $id++) {
    $users[] = ['id' => $id, 'name' => "User $id", 'email' => "user$id@example.com"];
}

// a realistic route table: 60 static routes, 40 with params
for ($i = 0; $i < 60; $i++) {
    app()->get("/section$i/page", function () {
    });
}

for ($i = 0; $i < 40; $i++) {
    app()->get("/resource$i/{id}", function ($id) {
    });
}

app()->get('/empty', function () {
});

app()->get('/json', function () use ($users) {
    return response()->json($users);
});

app()->get('/users/{id}', function ($id) {
    return response()->json(['id' => $id]);
});

$freshRequest = static function () {
    \Leaf\Config::singleton('request', fn () => new \Leaf\Http\Request());
    \Leaf\Config::singleton('response', fn () => new \Leaf\Http\Response());
    \Leaf\Config::singleton('headers', fn () => new \Leaf\Http\Headers());
};

$dispatch = static function (string $uri) use ($freshRequest) {
    $_SERVER['REQUEST_URI'] = $uri;
    $freshRequest();
    \Leaf\Router::run();
};

$stages = [
    'whole request: GET /json (25 users)' => fn () => $dispatch('/json'),
    'whole request: GET /users/7 (route param)' => fn () => $dispatch('/users/7'),
    'whole request: GET /empty (does nothing)' => fn () => $dispatch('/empty'),
    '  fresh request/response/headers' => $freshRequest,
    '  route match, static' => function () {
        $_SERVER['REQUEST_URI'] = '/json';
        \Leaf\Router::setBasePath('/');
        \Leaf\Router::findRoute();
    },
    '  route match, with param' => function () {
        $_SERVER['REQUEST_URI'] = '/users/7';
        \Leaf\Router::setBasePath('/');
        \Leaf\Router::findRoute();
    },
    '  new Request()' => fn () => new \Leaf\Http\Request(),
    '  response()->json(25 users)' => fn () => response()->json($users),
    '  json_encode(25 users) alone' => fn () => json_encode($users),
];

// throw output away as it is produced, so the loop measures work and not buffer growth
ob_start(static fn () => '', 1 << 16);

$results = [];

foreach ($stages as $label => $stage) {
    // warm up, then take the best of 3 so a stray GC pause doesn't skew a stage
    for ($i = 0; $i < 2_000; $i++) {
        $stage();
    }

    $best = INF;

    for ($run = 0; $run < 3; $run++) {
        $start = hrtime(true);

        for ($i = 0; $i < $iterations; $i++) {
            $stage();
        }

        $best = min($best, (hrtime(true) - $start) / $iterations / 1000);
    }

    $results[$label] = $best;
}

ob_end_clean();

foreach ($results as $label => $micros) {
    printf("%-46s %7.2f µs\n", $label, $micros);
}
