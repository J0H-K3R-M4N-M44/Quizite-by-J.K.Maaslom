<?php
require_once __DIR__ . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    send_json([
        'ok' => true,
        'preferences' => $_SESSION['sp301']['preferences'],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_json(['ok' => false, 'error' => 'Method not allowed. Use GET or POST.'], 405);
}

$input = read_json_body();

if (array_key_exists('confirmIdentification', $input)) {
    $_SESSION['sp301']['preferences']['confirmIdentification'] = filter_var(
        $input['confirmIdentification'],
        FILTER_VALIDATE_BOOLEAN
    );
}

send_json([
    'ok' => true,
    'preferences' => $_SESSION['sp301']['preferences'],
]);