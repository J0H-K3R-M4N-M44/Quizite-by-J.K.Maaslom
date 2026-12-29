<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo = quizite_ensure_v1_ready();

if ($method === 'GET') {
    // Eligibility preview count without creating an attempt (S07)
    if (!empty($_GET['preview'])) {
        $eligible = quizite_select_eligible_questions($pdo, [
            'bankId' => $_GET['bankId'] ?? 'sp301',
            'topic'  => $_GET['topic'] ?? 'all',
            'type'   => $_GET['type'] ?? 'all',
        ]);
        send_json([
            'ok'            => true,
            'eligibleCount' => count($eligible),
        ]);
    }

    // Reload frozen active attempt on refresh (S08)
    $attemptId = trim((string) ($_GET['attemptId'] ?? ($_SESSION['sp301']['activeAttemptId'] ?? '')));
    if ($attemptId === '') {
        send_json(['ok' => true, 'activeAttempt' => null]);
    }

    $loaded = quizite_load_attempt($pdo, $attemptId);
    if ($loaded === null || ($loaded['status'] ?? '') !== 'active') {
        $_SESSION['sp301']['activeAttemptId'] = null;
        send_json(['ok' => true, 'activeAttempt' => null]);
    }

    send_json([
        'ok'            => true,
        'activeAttempt' => $loaded,
    ]);
}

if ($method !== 'POST') {
    send_json(['ok' => false, 'error' => 'Method not allowed. Use GET or POST.'], 405);
}

$input = read_json_body();
$prefs = $_SESSION['sp301']['preferences'] ?? [
    'confirmIdentification'  => true,
    'examSecondsPerQuestion' => 60,
];

$created = quizite_create_attempt($pdo, $input, $prefs);
if (empty($created['ok'])) {
    $status = (int) ($created['httpStatus'] ?? 400);
    unset($created['httpStatus']);
    send_json($created, $status);
}

$_SESSION['sp301']['activeAttemptId'] = $created['attemptId'];
send_json($created);