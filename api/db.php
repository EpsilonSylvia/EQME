<?php

require_once __DIR__ . '/config.php';

function get_pdo() {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $config = app_config()['database'] ?? [];

    $host = $config['host'] ?? '127.0.0.1';
    $db   = $config['name'] ?? 'equalizeme';
    $user = $config['user'] ?? 'root';
    $pass = $config['password'] ?? '';

    $pdo = new PDO(
        "mysql:host=$host;dbname=$db;charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,

            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    // Timestamps are written by MySQL's CURRENT_TIMESTAMP, which uses the
    // database server's own clock. The host runs on US time, so without
    // this a test taken at 7pm in Manila is recorded as 4am.
    //
    // An offset rather than a named zone: the named timezone tables are
    // not loaded on shared hosting, so SET time_zone = 'Asia/Manila'
    // fails there while '+08:00' always works. The Philippines has no
    // daylight saving, so a fixed offset loses nothing.
    //
    // Rows written before this was added are still in server time and are
    // fifteen hours behind. Correcting them is a one-off UPDATE, kept out
    // of here because it should run once, not on every connection.
    $pdo->exec("SET time_zone = '+08:00'");

    return $pdo;
}
