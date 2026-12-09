<?php
require_once __DIR__ . '/includes/bootstrap.php';

$defaultPrefs = [
    'confirmIdentification'  => true,
    'examSecondsPerQuestion' => 60,
];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $prefs = load_preferences_with_fallback($_SESSION['sp301']['preferences'] ?? $defaultPrefs);
    $_SESSION['sp301']['preferences'] = $prefs;

    send_json([
        'ok'          => true,
        'preferences' => $prefs,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_json(['ok' => false, 'error' => 'Method not allowed. Use GET or POST.'], 405);
}

$input = read_json_body();
$currentPrefs = $_SESSION['sp301']['preferences'] ?? $defaultPrefs;

if (array_key_exists('confirmIdentification', $input)) {
    $currentPrefs['confirmIdentification'] = filter_var(
        $input['confirmIdentification'],
        FILTER_VALIDATE_BOOLEAN
    );
}

if (array_key_exists('examSecondsPerQuestion', $input)) {
    $currentPrefs['examSecondsPerQuestion'] = normalize_exam_seconds_per_question(
        $input['examSecondsPerQuestion']
    );
}

try {
    $savedPrefs = save_preferences_with_fallback($currentPrefs);
    $_SESSION['sp301']['preferences'] = $savedPrefs;

    send_json([
        'ok'          => true,
        'preferences' => $savedPrefs,
    ]);
} catch (RuntimeException $e) {
    send_json(['ok' => false, 'error' => $e->getMessage()], 500);
}