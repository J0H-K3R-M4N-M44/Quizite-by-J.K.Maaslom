<?php
require_once __DIR__ . '/includes/bootstrap.php';

function load_past_runs_with_fallback(): array
{
    return array_reverse(load_past_runs_records());
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    send_json([
        'ok'   => true,
        'runs' => load_past_runs_with_fallback(),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $cleared = clear_past_runs_with_fallback();
    if (!$cleared) {
        send_json(['ok' => false, 'error' => 'Unable to clear run history.'], 500);
    }

    send_json([
        'ok'   => true,
        'runs' => [],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_json(['ok' => false, 'error' => 'Method not allowed. Use GET, POST, or DELETE.'], 405);
}

$input = read_json_body();

if (($input['action'] ?? '') === 'clear') {
    $cleared = clear_past_runs_with_fallback();
    if (!$cleared) {
        send_json(['ok' => false, 'error' => 'Unable to clear run history.'], 500);
    }

    send_json([
        'ok'   => true,
        'runs' => [],
    ]);
}

$runSession = $_SESSION['sp301']['run'] ?? null;

$mode = is_array($runSession) && !empty($runSession['mode'])
    ? (string) $runSession['mode']
    : (($input['mode'] ?? 'practice') === 'exam' ? 'exam' : 'practice');

$topic = is_array($runSession) && !empty($runSession['topic'])
    ? (string) $runSession['topic']
    : (string) ($input['topic'] ?? 'all');

$score = is_array($runSession) && isset($runSession['score'])
    ? (int) $runSession['score']
    : max(0, (int) ($input['score'] ?? 0));

$total = is_array($runSession) && isset($runSession['total'])
    ? (int) $runSession['total']
    : max(0, (int) ($input['total'] ?? 0));

$secondsElapsed = max(0, (int) ($input['secondsElapsed'] ?? 0));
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
    'recordedAt'     => gmdate('c'),
];

$saved = record_run_with_fallback($record);
if (!$saved) {
    send_json(['ok' => false, 'error' => 'Unable to save completed run.'], 500);
}

send_json([
    'ok'   => true,
    'run'  => $record,
    'runs' => load_past_runs_with_fallback(),
]);