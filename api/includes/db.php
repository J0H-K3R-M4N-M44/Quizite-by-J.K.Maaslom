<?php
declare(strict_types=1);

require_once __DIR__ . '/schema_v1.php';

/**
 * Determine active versioned storage driver (provisional D04 default: sqlite when available).
 * Controlled via QUIZITE_DB_DRIVER=sqlite|mysql|none.
 */
function quizite_get_storage_driver(): string
{
    $configured = getenv('QUIZITE_DB_DRIVER');
    if ($configured !== false && trim((string) $configured) !== '') {
        $driver = strtolower(trim((string) $configured));
        if (in_array($driver, ['sqlite', 'mysql', 'none'], true)) {
            return $driver;
        }
    }

    if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return 'sqlite';
    }

    return 'none';
}

/**
 * Location of the local SQLite database file inside the private writable data directory.
 */
function quizite_get_sqlite_path(): string
{
    $custom = getenv('QUIZITE_SQLITE_PATH');
    if ($custom !== false && trim((string) $custom) !== '') {
        return trim((string) $custom);
    }

    return get_data_dir() . '/quizite.sqlite';
}

/**
 * Open a PDO connection to the versioned v1 store (SQLite WAL or MariaDB/MySQL InnoDB).
 *
 * When $createIfMissing is false, SQLite returns null if the database file does not yet exist
 * so pure read operations never create files on disk unexpectedly.
 */
function quizite_open_store_pdo(bool $createIfMissing = true): ?PDO
{
    $driver = quizite_get_storage_driver();
    if ($driver === 'none' || !class_exists('PDO')) {
        return null;
    }

    if ($driver === 'sqlite') {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            return null;
        }

        $path = quizite_get_sqlite_path();
        if (!$createIfMissing && !is_file($path)) {
            return null;
        }

        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }

        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');

        quizite_apply_schema_v1($pdo);
        return $pdo;
    }

    // driver === 'mysql'
    $pdo = get_pdo_connection();
    if (!$pdo) {
        return null;
    }

    quizite_apply_schema_v1($pdo);
    return $pdo;
}

/**
 * Create a consistent isolated SQLite snapshot via VACUUM INTO and verify integrity.
 *
 * @return array{ok:bool,path:string,integrity:string,bytes:int}
 */
function quizite_create_sqlite_backup(PDO $pdo, string $destinationPath): array
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver !== 'sqlite') {
        throw new RuntimeException('SQLite backup requires a SQLite PDO connection.');
    }

    $dir = dirname($destinationPath);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Could not create backup directory: {$dir}");
    }

    if (is_file($destinationPath)) {
        @unlink($destinationPath);
    }

    $pdo->exec('VACUUM INTO ' . $pdo->quote($destinationPath));

    $verifyPdo = new PDO('sqlite:' . $destinationPath, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $integrity = (string) $verifyPdo->query('PRAGMA integrity_check')->fetchColumn();
    $verifyPdo = null;

    return [
        'ok'        => ($integrity === 'ok' && is_file($destinationPath)),
        'path'      => $destinationPath,
        'integrity' => $integrity,
        'bytes'     => is_file($destinationPath) ? (int) filesize($destinationPath) : 0,
    ];
}
