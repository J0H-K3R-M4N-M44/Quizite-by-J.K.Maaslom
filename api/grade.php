<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    send_json(['ok' => false, 'error' => 'Method not allowed. Use POST.'], 405);
}

$input = read_json_body();
$attemptId = trim((string) ($input['attemptId'] ?? ($_SESSION['sp301']['activeAttemptId'] ?? '')));

if ($attemptId === '') {
    send_json(['ok' => false, 'error' => 'No active run found. Start a session first.'], 400);
}

$pdo = quizite_ensure_v1_ready();
$result = quizite_grade_attempt_item($pdo, $attemptId, $input);

if (empty($result['ok'])) {
    $status = (int) ($result['httpStatus'] ?? 400);
    unset($result['httpStatus']);
    send_json($result, $status);
}

send_json($result);