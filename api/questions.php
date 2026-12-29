<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo = quizite_ensure_v1_ready();

if ($method === 'GET') {
    $bankId = trim((string) ($_GET['bankId'] ?? 'sp301'));
    $questions = quizite_list_bank_questions($pdo, $bankId, [
        'status' => $_GET['status'] ?? 'all',
        'type'   => $_GET['type'] ?? 'all',
        'search' => $_GET['search'] ?? '',
    ]);

    send_json([
        'ok'        => true,
        'bankId'    => $bankId,
        'questions' => $questions,
    ]);
}

if ($method === 'POST') {
    $input = read_json_body();
    $action = strtolower(trim((string) ($input['action'] ?? 'publish')));

    if ($action === 'preview') {
        send_json(quizite_build_question_preview($input));
    }

    if ($action === 'save_draft') {
        $res = quizite_save_question_draft($pdo, $input);
        send_json($res, !empty($res['ok']) ? 200 : 422);
    }

    if ($action === 'publish') {
        $res = quizite_publish_question($pdo, $input);
        send_json($res, !empty($res['ok']) ? 200 : 422);
    }

    if ($action === 'archive' || $action === 'unarchive') {
        $bankId = trim((string) ($input['bankId'] ?? ''));
        $questionUid = trim((string) ($input['questionUid'] ?? ''));
        if ($bankId === '' || $questionUid === '') {
            send_json(['ok' => false, 'error' => 'bankId and questionUid are required.'], 422);
        }
        $res = quizite_set_question_archive_state($pdo, $bankId, $questionUid, $action === 'archive');
        send_json($res, !empty($res['ok']) ? 200 : 404);
    }

    send_json(['ok' => false, 'error' => 'Unsupported question action.'], 400);
}

send_json(['ok' => false, 'error' => 'Method not allowed. Use GET or POST.'], 405);
