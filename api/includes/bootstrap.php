<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/helpers.php';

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