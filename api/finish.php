<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

/**
 * Filter legacy fallback summary records using the same bank, mode, and UTC date filters as v1 results.
 *
 * @param list<array<string, mixed>> $legacyRuns
 * @param array<string, string> $filters
 * @return list<array<string, mixed>>
 */
function quizite_filter_legacy_runs(array $legacyRuns, array $filters): array
{
    $bankId = $filters['bankId'] ?? '';
    $mode = $filters['mode'] ?? '';
    $dateFrom = $filters['dateFrom'] ?? '';
    $dateTo = $filters['dateTo'] ?? '';

    return array_values(array_filter($legacyRuns, static function (array $run) use ($bankId, $mode, $dateFrom, $dateTo): bool {
        if ($bankId !== '' && $bankId !== 'all' && (($run['bankId'] ?? 'sp301') !== $bankId)) {
            return false;
        }
        if (in_array($mode, ['practice', 'exam'], true) && (($run['mode'] ?? 'practice') !== $mode)) {
            return false;
        }
        $rec = (string) ($run['recordedAt'] ?? '');
        if ($dateFrom !== '' && $rec !== '' && $rec < ($dateFrom . 'T00:00:00Z')) {
            return false;
        }
        if ($dateTo !== '' && $rec !== '' && $rec > ($dateTo . 'T23:59:59Z')) {
            return false;
        }
        return true;
    }));
}

/**
 * @param array<string, string> $filters
 * @return list<array<string, mixed>>
 */
function quizite_load_combined_runs(PDO $pdo, array $filters = [], bool $includeItems = false): array
{
    $v1Runs = quizite_list_results($pdo, $filters, $includeItems);
    $legacyRuns = quizite_filter_legacy_runs(array_reverse(load_past_runs_records()), $filters);
    return array_merge($v1Runs, $legacyRuns);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo = quizite_ensure_v1_ready();

if ($method === 'GET') {
    $attemptIdParam = isset($_GET['attemptId']) ? trim((string) $_GET['attemptId']) : '';
    $exportFormat = isset($_GET['export']) ? strtolower(trim((string) $_GET['export'])) : '';
    $filters = [
        'bankId'   => isset($_GET['bankId']) ? trim((string) $_GET['bankId']) : 'all',
        'mode'     => isset($_GET['mode']) ? strtolower(trim((string) $_GET['mode'])) : 'all',
        'dateFrom' => quizite_normalize_date_filter(isset($_GET['dateFrom']) ? (string) $_GET['dateFrom'] : null),
        'dateTo'   => quizite_normalize_date_filter(isset($_GET['dateTo']) ? (string) $_GET['dateTo'] : null),
    ];

    // Summary-only CSV or JSON export (B14 / S20 / T24) — single attempt or filtered history
    if (in_array($exportFormat, ['json', 'csv'], true)) {
        if ($attemptIdParam !== '') {
            $detail = quizite_get_result_detail($pdo, $attemptIdParam);
            if ($detail === null) {
                send_json(['ok' => false, 'error' => 'Result not found for export.'], 404);
            }
            $exportRuns = [$detail];
            $exportFilters = ['attemptId' => $attemptIdParam];
            $slug = preg_replace('/[^a-zA-Z0-9_-]/', '', $attemptIdParam) ?: 'run';
        } else {
            $exportRuns = quizite_load_combined_runs($pdo, $filters, $exportFormat === 'json');
            $exportFilters = $filters;
            $slug = 'history';
        }

        if ($exportFormat === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header("Content-Disposition: attachment; filename=\"quizite-summary-only-{$slug}.csv\"");
            echo quizite_build_summary_export_csv($exportRuns);
            exit;
        }

        header('Content-Type: application/json; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"quizite-summary-only-{$slug}.json\"");
        echo json_encode(
            quizite_build_summary_export_json($exportRuns, $exportFilters),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
        );
        exit;
    }

    // Single pinned result detail view (B13 / S17 / T20)
    if ($attemptIdParam !== '') {
        $detail = quizite_get_result_detail($pdo, $attemptIdParam);
        if ($detail === null) {
            send_json(['ok' => false, 'error' => 'Saved result not found.'], 404);
        }
        send_json([
            'ok'  => true,
            'run' => $detail,
        ]);
    }

    // Filtered history listing (B13 / S17 / T20)
    send_json([
        'ok'      => true,
        'filters' => $filters,
        'runs'    => quizite_load_combined_runs($pdo, $filters, false),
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
$action = strtolower(trim((string) ($input['action'] ?? '')));

if ($action === 'delete_preview') {
    $preview = quizite_preview_history_deletion($pdo, $input);
    send_json($preview);
}

if ($action === 'delete_selected') {
    $deleted = quizite_delete_scoped_history($pdo, $input);
    if (empty($deleted['ok'])) {
        $status = (int) ($deleted['httpStatus'] ?? 500);
        unset($deleted['httpStatus']);
        send_json($deleted, $status);
    }
    $returnFilters = isset($input['returnFilters']) && is_array($input['returnFilters'])
        ? [
            'bankId'   => isset($input['returnFilters']['bankId']) ? trim((string) $input['returnFilters']['bankId']) : 'all',
            'mode'     => isset($input['returnFilters']['mode']) ? strtolower(trim((string) $input['returnFilters']['mode'])) : 'all',
            'dateFrom' => quizite_normalize_date_filter(isset($input['returnFilters']['dateFrom']) ? (string) $input['returnFilters']['dateFrom'] : null),
            'dateTo'   => quizite_normalize_date_filter(isset($input['returnFilters']['dateTo']) ? (string) $input['returnFilters']['dateTo'] : null),
        ]
        : [];
    $deleted['runs'] = quizite_load_combined_runs($pdo, $returnFilters, false);
    send_json($deleted);
}

if ($action === 'clear') {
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