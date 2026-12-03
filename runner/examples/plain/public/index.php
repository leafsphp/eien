<?php

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/json') {
    $users = [];

    for ($id = 1; $id <= 25; $id++) {
        $users[] = ['id' => $id, 'name' => "User $id", 'email' => "user$id@example.com"];
    }

    header('Content-Type: application/json');
    echo json_encode($users);

    return;
}

echo 'Hello from PHP ' . PHP_VERSION;
