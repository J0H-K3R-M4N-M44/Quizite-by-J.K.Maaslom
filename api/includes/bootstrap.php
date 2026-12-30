<?php
declare(strict_types=1);

// Prevent raw HTML PHP warnings/fatals from leaking paths or corrupting JSON API responses.
ini_set('display_errors', '0');
ini_set('html_errors', '0');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

set_exception_handler(static function (Throwable $exception): void {
    error_log('[Quizite API] Uncaught exception: ' . $exception->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['ok' => false, 'error' => 'Internal server error.'], JSON_UNESCAPED_UNICODE);
    exit;
});

register_shutdown_function(static function (): void {
    $lastError = error_get_last();
    if ($lastError === null) {
        return;
    }

    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if (!in_array($lastError['type'], $fatalTypes, true)) {
        return;
    }

    error_log('[Quizite API] Fatal error: ' . ($lastError['message'] ?? 'unknown'));
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['ok' => false, 'error' => 'Internal server error.'], JSON_UNESCAPED_UNICODE);
});

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => $isHttps,
    ]);
    session_start();
}

require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/helper.php';
require_once __DIR__ . '/schema_v1.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/starter_loader.php';
require_once __DIR__ . '/content_repository.php';
require_once __DIR__ . '/attempt_repository.php';
require_once __DIR__ . '/backup_repository.php';
require_once __DIR__ . '/migration_repository.php';

if (!isset($_SESSION['sp301'])) {
    $defaultPrefs = [
        'confirmIdentification'  => true,
        'examSecondsPerQuestion' => 60,
    ];
    $_SESSION['sp301'] = [
        'preferences' => load_preferences_with_fallback($defaultPrefs),
        'run'         => null,
    ];
}