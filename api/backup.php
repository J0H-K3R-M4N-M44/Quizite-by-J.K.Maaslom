<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $action = strtolower(trim((string) ($_GET['action'] ?? 'status')));
    $pdo = quizite_ensure_v1_ready();

    if ($action === 'export') {
        $backup = quizite_export_workspace_backup($pdo);
        $stamp = gmdate('Ymd-His');
        header('Content-Type: application/json; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"quizite-workspace-backup-v" . QUIZITE_SCHEMA_VERSION . "-{$stamp}.json\"");
        echo json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    send_json(quizite_get_workspace_data_status($pdo));
}

if ($method !== 'POST') {
    send_json(['ok' => false, 'error' => 'Method not allowed. Use GET or POST.'], 405);
}

$input = read_json_body();
$action = strtolower(trim((string) ($input['action'] ?? 'preview')));
$filename = isset($input['filename']) ? trim((string) $input['filename']) : '';

if (isset($input['rawContent']) && is_string($input['rawContent'])) {
    $rawContent = $input['rawContent'];
} elseif (isset($input['backup']) && is_array($input['backup'])) {
    $rawContent = (string) json_encode($input['backup'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} else {
    $rawContent = '';
}

if ($action === 'preview') {
    $result = quizite_validate_and_preview_backup($rawContent, $filename);
    unset($result['_tables']);
    $status = !empty($result['ok']) ? 200 : (int) ($result['httpStatus'] ?? 422);
    unset($result['httpStatus']);
    send_json($result, $status);
}

if ($action === 'restore') {
    $result = quizite_restore_workspace_backup($rawContent, $filename);
    $status = !empty($result['ok']) ? 200 : (int) ($result['httpStatus'] ?? 422);
    unset($result['httpStatus']);
    send_json($result, $status);
}

send_json(['ok' => false, 'error' => 'Unknown backup action. Use preview or restore.'], 400);
