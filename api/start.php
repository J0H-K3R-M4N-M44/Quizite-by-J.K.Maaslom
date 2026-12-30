<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo = quizite_ensure_v1_ready();

if ($method === 'GET') {
    // Missed-item retry preview (B13 / S18 / T21 / D05) — strips internal answer keys before returning
    if (!empty($_GET['retryPreview'])) {
        $srcId = isset($_GET['sourceAttemptId']) ? trim((string) $_GET['sourceAttemptId']) : '';
        $plan = quizite_prepare_retry_plan($pdo, $srcId !== '' ? $srcId : null, [
            'bankId' => $_GET['bankId'] ?? 'all',
            'mode'   => $_GET['mode'] ?? '',
            'type'   => $_GET['type'] ?? 'all',
        ]);
        if (empty($plan['ok'])) {
            $status = (int) ($plan['httpStatus'] ?? 400);
            unset($plan['httpStatus']);
            send_json($plan, $status);
        }
        // Never leak answer keys or choices in retry preview
        unset($plan['eligibleQuestions']);
        send_json($plan);
    }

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

    // Reload frozen active attempt or auto-finalized expired Exam on reopen (S08/S11/S16/T18/T19)
    $explicitAttemptId = trim((string) ($_GET['attemptId'] ?? ''));
    $attemptId = $explicitAttemptId !== ''
        ? $explicitAttemptId
        : (quizite_find_resumable_attempt_id($pdo, $_SESSION['sp301']['activeAttemptId'] ?? null) ?? '');

    if ($attemptId === '') {
        send_json(['ok' => true, 'activeAttempt' => null, 'expiredAttempt' => null]);
    }

    $loaded = quizite_load_attempt($pdo, $attemptId);
    if ($loaded === null || ($loaded['status'] ?? '') === 'abandoned') {
        if (($_SESSION['sp301']['activeAttemptId'] ?? null) === $attemptId) {
            $_SESSION['sp301']['activeAttemptId'] = null;
        }
        send_json(['ok' => true, 'activeAttempt' => null, 'expiredAttempt' => null]);
    }

    if (($loaded['status'] ?? '') === 'closed') {
        if (($_SESSION['sp301']['activeAttemptId'] ?? null) === $attemptId) {
            $_SESSION['sp301']['activeAttemptId'] = null;
        }
        send_json([
            'ok'             => true,
            'activeAttempt'  => null,
            'expiredAttempt' => !empty($loaded['expired']) ? $loaded : null,
            'closedAttempt'  => $loaded,
            'run'            => $loaded['run'] ?? null,
        ]);
    }

    $_SESSION['sp301']['activeAttemptId'] = $loaded['attemptId'];
    send_json([
        'ok'             => true,
        'activeAttempt'  => $loaded,
        'expiredAttempt' => null,
    ]);
}

if ($method !== 'POST') {
    send_json(['ok' => false, 'error' => 'Method not allowed. Use GET or POST.'], 405);
}

$input = read_json_body();

// Deliberate "Start Over / Abandon" action after explicit confirmation (S16/T18)
if (($input['action'] ?? '') === 'abandon') {
    $attemptId = trim((string) ($input['attemptId'] ?? ($_SESSION['sp301']['activeAttemptId'] ?? '')));
    if ($attemptId === '') {
        send_json(['ok' => true, 'abandoned' => false]);
    }
    $abandoned = quizite_abandon_attempt($pdo, $attemptId);
    if (($_SESSION['sp301']['activeAttemptId'] ?? null) === $attemptId) {
        $_SESSION['sp301']['activeAttemptId'] = null;
    }
    if (empty($abandoned['ok'])) {
        $status = (int) ($abandoned['httpStatus'] ?? 400);
        unset($abandoned['httpStatus']);
        send_json($abandoned, $status);
    }
    send_json($abandoned);
}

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