<?php
// Start a PHP session so user preferences, active run questions, and scores persist across requests
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Always return JSON from API endpoints
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/helpers.php';

// Initialize default session structure if this is a brand-new visitor
if (!isset($_SESSION['sp301'])) {
    $_SESSION['sp301'] = [
        'preferences' => [
            'confirmIdentification' => true,
        ],
        'run' => null,
    ];
}