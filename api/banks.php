<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo = quizite_ensure_v1_ready();

if ($method === 'GET') {
    $data = quizite_list_banks($pdo, [
        'subject'         => $_GET['subject'] ?? '',
        'search'          => $_GET['search'] ?? '',
        'includeArchived' => !empty($_GET['includeArchived']),
    ]);

    send_json([
        'ok'       => true,
        'banks'    => $data['banks'],
        'subjects' => $data['subjects'],
    ]);
}

if ($method === 'POST') {
    $input = read_json_body();
    $res = quizite_create_bank($pdo, $input);
    if (empty($res['ok'])) {
        send_json($res, 422);
    }

    send_json($res, 201);
}

send_json(['ok' => false, 'error' => 'Method not allowed. Use GET or POST.'], 405);
