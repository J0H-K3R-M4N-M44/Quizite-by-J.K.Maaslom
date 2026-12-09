<?php
require_once __DIR__ . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_json(['ok' => false, 'error' => 'Method not allowed. Use POST.'], 405);
}

$input = read_json_body();
$mode = $input['mode'] ?? 'practice';
$topic = $input['topic'] ?? 'all';

if (!in_array($mode, ['exam', 'practice'], true)) {
    $mode = 'practice';
}

$bank = get_question_bank();

if ($topic === 'missed') {
    // Missed-only mode works best as practice
    $mode = 'practice';
    $runs = load_past_runs_records();

    $missedPrompts = [];
    $missedIds = [];

    foreach ($runs as $runItem) {
        if (!empty($runItem['missed']) && is_array($runItem['missed'])) {
            foreach ($runItem['missed'] as $m) {
                if (!empty($m['questionId'])) {
                    $missedIds[(int) $m['questionId']] = true;
                }
                if (!empty($m['prompt'])) {
                    $missedPrompts[trim((string) $m['prompt'])] = true;
                }
            }
        }
    }

    $bank = array_values(array_filter($bank, static function (array $q) use ($missedIds, $missedPrompts): bool {
        $qId = (int) ($q['id'] ?? 0);
        $qPrompt = trim((string) ($q['prompt'] ?? ''));
        return isset($missedIds[$qId]) || isset($missedPrompts[$qPrompt]);
    }));

    if (empty($bank)) {
        send_json([
            'ok'    => false,
            'error' => 'No previously missed questions found yet. Complete a run with missed items first.',
        ], 404);
    }
} elseif ($topic !== 'all') {
    $bank = array_values(array_filter($bank, static function (array $q) use ($topic): bool {
        return $q['topic'] === $topic;
    }));
}

if (empty($bank)) {
    send_json(['ok' => false, 'error' => 'No questions found for the selected topic.'], 404);
}

shuffle($bank);

$answerKeyById = [];
$clientQuestions = [];

foreach ($bank as $question) {
    $qId = (int) $question['id'];
    $answerKeyById[$qId] = $question;
    $clientQuestions[] = sanitize_question_for_client($question);
}

$_SESSION['sp301']['run'] = [
    'mode'      => $mode,
    'topic'     => $topic,
    'score'     => 0,
    'total'     => count($bank),
    'answeredIds' => [],
    'answerKey' => $answerKeyById,
    'startedAt' => time(),
];

send_json([
    'ok'          => true,
    'mode'        => $mode,
    'topic'       => $topic,
    'score'       => 0,
    'total'       => count($bank),
    'preferences' => $_SESSION['sp301']['preferences'],
    'questions'   => $clientQuestions,
]);