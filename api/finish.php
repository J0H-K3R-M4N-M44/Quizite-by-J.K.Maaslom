<?php
require_once __DIR__ . '/includes/bootstrap.php';

/**
 * Fetch saved past runs from runs.json first, falling back to MySQL quiz_runs.
 */
function load_past_runs_with_fallback(): array
{
    $jsonRuns = read_json_store('runs.json');
    if (is_array($jsonRuns)) {
        return array_reverse(array_values($jsonRuns));
    }

    $pdo = get_pdo_connection();
    if ($pdo) {
        try {
            $stmt =$pdo->query(
                'SELECT mode, topic, score, total_items, seconds_elapsed, missed_json, created_at
                 FROM quiz_runs
                 ORDER BY id DESC
                 LIMIT 50'
            );
            $rows =$stmt ? $stmt->fetchAll() : [];$runs = [];

            foreach ($rows as $row) {$missed = [];
                if (!empty($row['missed_json'])) {
                    $decodedMissed = json_decode((string)$row['missed_json'], true);
                    if (is_array($decodedMissed)) {
                        $missed =$decodedMissed;
                    }
                }

                $runs[] = [
                    'mode'           => (string) ($row['mode'] ?? 'practice'),
                    'topic'          => (string) ($row['topic'] ?? 'all'),
                    'score'          => (int) ($row['score'] ?? 0), 'total'          => (int) ($row['total_items'] ?? 0),
                    'secondsElapsed' => (int) ($row['seconds_elapsed'] ?? 0), 'missed'         =>$missed,
                    'recordedAt'     => (string) ($row['created_at'] ?? ''),
                ];
            }

            return $runs;
        } catch (PDOException $e) {
            return [];
        }
    }

    return [];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    send_json([
        'ok'   => true,
        'runs' => load_past_runs_with_fallback(),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_json(['ok' => false, 'error' => 'Method not allowed. Use GET or POST.'], 405);
}

$input = read_json_body();
$runSession =$_SESSION['sp301']['run'] ?? null;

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
$missed = isset($input['missed']) && is_array($input['missed']) ?$input['missed'] : [];
$accuracy =$total > 0 ? (int) round(($score / $total) * 100) : 0;

$record = [
    'mode'           => $mode,
    'topic'          => $topic,
    'score'          => $score,
    'total'          => $total,
    'accuracy'       => $accuracy,
    'secondsElapsed' => $secondsElapsed,
    'missed'         => $missed,
    'recordedAt'     => date('c'),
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