<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

function quizite_load_combined_runs(PDO $pdo): array
{
    $v1Runs = quizite_list_all_results($pdo);
    $legacyRuns = array_reverse(load_past_runs_records());
    return array_merge($v1Runs, $legacyRuns);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo = quizite_ensure_v1_ready();

if ($method === 'GET') {
    send_json([
        'ok'   => true,
        'runs' => quizite_load_combined_runs($pdo),
    ]);
}

if ($method === 'DELETE') {
    $v1Cleared = quizite_clear_v1_results($pdo);
    $legacyCleared = clear_past_runs_with_fallback();
    if (!$v1Cleared && !$legacyCleared) {
        send_json(['ok' => false, 'error' => 'Unable to clear run history.'], 500);
    }
    send_json(['ok' => true, 'runs' => []]);
}

if ($method !== 'POST') {
    send_json(['ok' => false, 'error' => 'Method not allowed. Use GET, POST, or DELETE.'], 405);
}

$input = read_json_body();

if (($input['action'] ?? '') === 'clear') {
    $v1Cleared = quizite_clear_v1_results($pdo);
    $legacyCleared = clear_past_runs_with_fallback();
    if (!$v1Cleared && !$legacyCleared) {
        send_json(['ok' => false, 'error' => 'Unable to clear run history.'], 500);
    }
    send_json(['ok' => true, 'runs' => []]);
}

$attemptId = trim((string) ($input['attemptId'] ?? ($_SESSION['sp301']['activeAttemptId'] ?? '')));
if ($attemptId === '') {
    $attemptId = quizite_find_resumable_attempt_id($pdo, null) ?? '';
}
$secondsElapsed = max(0, (int) ($input['secondsElapsed'] ?? 0));
$closeReason = ($input['closeReason'] ?? '') === 'expired' ? 'expired' : 'manual';
$operationId = trim((string) ($input['operationId'] ?? ''));

if ($attemptId !== '') {
    $finished = quizite_finish_attempt($pdo, $attemptId, $secondsElapsed, $closeReason, $operationId);
    if (empty($finished['ok'])) {
        $status = (int) ($finished['httpStatus'] ?? 400);
        unset($finished['httpStatus']);
        send_json($finished, $status);
    }
    if (($_SESSION['sp301']['activeAttemptId'] ?? null) === $attemptId) {
        $_SESSION['sp301']['activeAttemptId'] = null;
    }
    $finished['runs'] = quizite_load_combined_runs($pdo);
    send_json($finished);
}

// Legacy fallback path when no v1 attemptId exists
$mode = (($input['mode'] ?? 'practice') === 'exam') ? 'exam' : 'practice';
$topic = (string) ($input['topic'] ?? 'all');
$score = max(0, (int) ($input['score'] ?? 0));
$total = max(0, (int) ($input['total'] ?? 0));
$missed = isset($input['missed']) && is_array($input['missed']) ? $input['missed'] : [];
$accuracy = $total > 0 ? (int) round(($score / $total) * 100) : 0;

$record = [
    'mode'           => $mode,
    'topic'          => $topic,
    'score'          => $score,
    'total'          => $total,
    'accuracy'       => $accuracy,
    'secondsElapsed' => $secondsElapsed,
    'missed'         => $missed,
    'recordedAt'     => quizite_iso_from_ts(quizite_now_ts()),
];

if (!record_run_with_fallback($record)) {
    send_json(['ok' => false, 'error' => 'Unable to save completed run.'], 500);
}

send_json([
    'ok'   => true,
    'run'  => $record,
    'runs' => quizite_load_combined_runs($pdo),
]);