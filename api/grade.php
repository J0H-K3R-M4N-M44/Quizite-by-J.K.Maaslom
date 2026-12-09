<?php
require_once __DIR__ . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_json(['ok' => false, 'error' => 'Method not allowed. Use POST.'], 405);
}

$run = $_SESSION['sp301']['run'] ?? null;
if (!is_array($run) || empty($run['answerKey'])) {
    send_json(['ok' => false, 'error' => 'No active run found. Start a game first.'], 400);
}

$input = read_json_body();
$questionId = isset($input['questionId']) ? (int) $input['questionId'] : 0;

if (!isset($run['answerKey'][$questionId])) {
    send_json(['ok' => false, 'error' => 'Invalid question ID for current run.'], 404);
}

$question = $run['answerKey'][$questionId];
$alreadyAnswered = in_array($questionId, $run['answeredIds'], true);

$isCorrect = false;
$userAnswerLabel = '';
$correctAnswerLabel = '';

if ($question['type'] === 'mcq') {
    $selectedIndex = isset($input['selectedIndex']) ? (int) $input['selectedIndex'] : -1;
    $correctIndex = (int) $question['answerIndex'];
    $options = $question['options'] ?? [];

    if (!isset($options[$selectedIndex])) {
        send_json(['ok' => false, 'error' => 'Please select a valid option.'], 422);
    }

    $isCorrect = ($selectedIndex === $correctIndex);
    $userAnswerLabel = (string) $options[$selectedIndex];
    $correctAnswerLabel = (string) ($options[$correctIndex] ?? '');
} else {
    $rawAnswer = isset($input['answerText']) ? (string) $input['answerText'] : '';
    $trimmedAnswer = trim($rawAnswer);

    if ($trimmedAnswer === '') {
        send_json(['ok' => false, 'error' => 'Please enter an identification answer.'], 422);
    }

    $caseSensitive = (bool) ($question['caseSensitive'] ?? false);
    $expectedAnswer = (string) $question['answer'];

    $normalizedUser = normalize_identification_answer($trimmedAnswer, $caseSensitive);
    $normalizedExpected = normalize_identification_answer($expectedAnswer, $caseSensitive);

    $isCorrect = ($normalizedUser === $normalizedExpected);
    $userAnswerLabel = $trimmedAnswer;
    $correctAnswerLabel = $expectedAnswer;
}

if (!$alreadyAnswered) {
    $_SESSION['sp301']['run']['answeredIds'][] = $questionId;
    if ($isCorrect) {
        $_SESSION['sp301']['run']['score'] = (int) $run['score'] + 1;
    }
}

send_json([
    'ok' => true,
    'questionId' => $questionId,
    'isCorrect' => $isCorrect,
    'userAnswer' => $userAnswerLabel,
    'correctAnswer' => $correctAnswerLabel,
    'rationale' => (string) ($question['rationale'] ?? ''),
    'score' => (int) $_SESSION['sp301']['run']['score'],
    'total' => (int) $_SESSION['sp301']['run']['total'],
]);