<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    send_json(['ok' => false, 'error' => 'Method not allowed. Use POST.'], 405);
}

$input = read_json_body();
$attemptId = trim((string) ($input['attemptId'] ?? ($_SESSION['sp301']['activeAttemptId'] ?? '')));

$pdo = quizite_ensure_v1_ready();
if ($attemptId === '') {
    $attemptId = quizite_find_resumable_attempt_id($pdo, null) ?? '';
}

if ($attemptId === '') {
    send_json(['ok' => false, 'error' => 'No active run found. Start a session first.'], 400);
}

$result = quizite_grade_attempt_item($pdo, $attemptId, $input);

if (empty($result['ok'])) {
    $code = (string) ($result['code'] ?? '');
    if (in_array($code, ['ATTEMPT_EXPIRED', 'ATTEMPT_CLOSED'], true) && ($_SESSION['sp301']['activeAttemptId'] ?? null) === $attemptId) {
        $_SESSION['sp301']['activeAttemptId'] = null;
    }
    $status = (int) ($result['httpStatus'] ?? 400);
    unset($result['httpStatus']);
    send_json($result, $status);
}

send_json($result);