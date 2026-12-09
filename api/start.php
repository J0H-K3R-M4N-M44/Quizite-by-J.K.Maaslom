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

if ($topic !== 'all') {
    $bank = array_values(array_filter($bank, static function (array $q) use ($topic): bool {
        return $q['topic'] === $topic;
    }));
}

if (empty($bank)) {
    send_json(['ok' => false, 'error' => 'No questions found for the selected topic.'], 404);
}

// Shuffle order for fresh runs
shuffle($bank);

$answerKeyById = [];
$clientQuestions = [];

foreach ($bank as $question) {
    $qId = (int) $question['id'];
    $answerKeyById[$qId] = $question;
    $clientQuestions[] = sanitize_question_for_client($question);
}

$_SESSION['sp301']['run'] = [
    'mode' => $mode,
    'topic' => $topic,
    'score' => 0,
    'total' => count($bank),
    'answeredIds' => [],
    'answerKey' => $answerKeyById,
    'startedAt' => time(),
];

send_json([
    'ok' => true,
    'mode' => $mode,
    'topic' => $topic,
    'score' => 0,
    'total' => count($bank),
    'preferences' => $_SESSION['sp301']['preferences'],
    'questions' => $clientQuestions,
]);