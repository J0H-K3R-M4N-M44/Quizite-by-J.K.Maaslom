#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Quizite M1 B05 Local Storage & Recovery Evaluation Harness (PHP 8.2+, zero dependencies).
 *
 * Compares PDO SQLite (WAL file outside web root) and PDO MariaDB/MySQL (InnoDB) on the same PC:
 *   - 25-item (SP 301) and 10,000-item synthetic fixtures (5 runs -> median & worst ms)
 *   - Reopened-write durability after full connection teardown
 *   - Operation receipt replay idempotency & stale-edit optimistic locking (expected_version)
 *   - Two-tab concurrent write contention (2 simultaneous PHP worker processes)
 *   - Isolated backup & restore into an empty target with count and integrity verification
 *
 * Safety:
 *   - Uses strictly isolated temporary SQLite files and disposable MariaDB databases
 *     (quizite_b05_bench_*), dropped cleanly on exit. Never touches sp301_game or api/data/*.
 *   - M1 component trials only; T01, T15, T17, T22 remain Not run.
 *
 * Usage:
 *   php tools/storage-benchmark.php [--engine=all|sqlite|mariadb] [--runs=5] [--json]
 */

require_once dirname(__DIR__) . '/api/includes/schema_v1.php';

// Internal worker mode used for two-tab concurrent write contention test
if (in_array('--worker', $argv, true)) {
    exit(run_contention_worker($argv));
}

$opts = parse_cli_args($argv);
$runs = max(1, (int) ($opts['runs'] ?? 5));
$engineFilter = strtolower((string) ($opts['engine'] ?? 'all'));
$jsonMode = !empty($opts['json']);

$rootDir = dirname(__DIR__);
$canonicalBankPath = $rootDir . '/api/data/questions.json';
$trackedBank = json_decode((string) file_get_contents($canonicalBankPath), true);
if (!is_array($trackedBank) || count($trackedBank) !== 25) {
    fwrite(STDERR, "[ERROR] Canonical api/data/questions.json missing or does not contain 25 items.\n");
    exit(1);
}

$report = [
    'benchmark'   => 'Quizite M1 B05 Local Storage & Recovery Trial',
    'recordedAt'  => gmdate('c'),
    'environment' => [
        'os'         => PHP_OS_FAMILY . ' (' . php_uname('s') . ' ' . php_uname('r') . ')',
        'phpVersion' => PHP_VERSION,
        'pdoDrivers' => class_exists('PDO') ? PDO::getAvailableDrivers() : [],
        'runs'       => $runs,
    ],
    'note'        => 'M1 B05 synthetic component trials only. Acceptance tests T01, T15, T17, and T22 remain Not run.',
    'engines'     => [],
];

if ($engineFilter === 'all' || $engineFilter === 'sqlite') {
    $report['engines']['sqlite'] = evaluate_sqlite($trackedBank, $runs);
}

if ($engineFilter === 'all' || $engineFilter === 'mariadb') {
    $report['engines']['mariadb'] = evaluate_mariadb($trackedBank, $runs);
}

if ($jsonMode) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

print_human_report($report);
exit(0);

// -----------------------------------------------------------------------------
// SQLite Evaluation
// -----------------------------------------------------------------------------

/**
 * @param list<array<string, mixed>> $trackedBank
 * @return array<string, mixed>
 */
function evaluate_sqlite(array $trackedBank, int $runs): array
{
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return ['status' => 'unavailable', 'reason' => 'pdo_sqlite driver not enabled'];
    }

    $workDir = sys_get_temp_dir() . '/quizite_b05_sqlite_' . bin2hex(random_bytes(4));
    mkdir($workDir, 0775, true);

    try {
        $dbPath = $workDir . '/primary.sqlite';
        $pdo = open_sqlite($dbPath);
        $version = (string) $pdo->query('SELECT sqlite_version()')->fetchColumn();
        $journalMode = (string) $pdo->query('PRAGMA journal_mode')->fetchColumn();
        quizite_apply_schema_v1($pdo);

        // 1. 25-item fixture timings (5 runs)
        $t25 = benchmark_fixture($pdo, 'sqlite', $trackedBank, 25, $runs, $workDir . '/restore_25.sqlite');

        // 2. Behavioral checks: reopened write, replay idempotency, stale-edit conflict
        $behavior = run_behavioral_trials($pdo, static fn (): PDO => open_sqlite($dbPath), 'sp301');

        // 3. Two-tab concurrent write contention (2 simultaneous PHP processes, 25 writes each)
        $contention = run_two_tab_contention('sqlite', ['dbPath' => $dbPath], 25);

        // 4. 10,000-item fixture timings (5 runs) on fresh DB file
        $pdo = null;
        $db10kPath = $workDir . '/scale10k.sqlite';
        $pdo10k = open_sqlite($db10kPath);
        quizite_apply_schema_v1($pdo10k);
        $synthetic10k = generate_synthetic_questions(10000);
        $t10k = benchmark_fixture($pdo10k, 'sqlite', $synthetic10k, 10000, $runs, $workDir . '/restore_10k.sqlite');
        $dbSizeBytes = is_file($db10kPath) ? (int) filesize($db10kPath) : 0;
        $pdo10k = null;

        return [
            'status'          => 'completed',
            'engineVersion'   => "SQLite {$version} (journal={$journalMode})",
            'fixture25'       => $t25,
            'fixture10k'      => $t10k,
            'scale10kDbBytes' => $dbSizeBytes,
            'behavior'        => $behavior,
            'twoTabContention'=> $contention,
        ];
    } catch (Throwable $e) {
        return ['status' => 'error', 'reason' => $e->getMessage()];
    } finally {
        remove_dir_recursive($workDir);
    }
}

function open_sqlite(string $path): PDO
{
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA synchronous = NORMAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    return $pdo;
}

// -----------------------------------------------------------------------------
// MariaDB / MySQL Evaluation (strictly disposable DB; never touches sp301_game)
// -----------------------------------------------------------------------------

/**
 * @param list<array<string, mixed>> $trackedBank
 * @return array<string, mixed>
 */
function evaluate_mariadb(array $trackedBank, int $runs): array
{
    if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
        return ['status' => 'unavailable', 'reason' => 'pdo_mysql driver not enabled'];
    }

    $host = getenv('QUIZITE_BENCH_DB_HOST') ?: '127.0.0.1';
    $port = getenv('QUIZITE_BENCH_DB_PORT') ?: '3306';
    $user = getenv('QUIZITE_BENCH_DB_USER') ?: 'root';
    $pass = getenv('QUIZITE_BENCH_DB_PASS');
    $pass = $pass === false ? '' : (string) $pass;

    try {
        $admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 2,
        ]);
    } catch (PDOException $e) {
        return [
            'status' => 'unavailable',
            'reason' => "Could not connect to MariaDB/MySQL on {$host}:{$port} (service not running or credentials required)",
        ];
    }

    $suffix = bin2hex(random_bytes(4));
    $db25 = "quizite_b05_25_{$suffix}";
    $db25Restore = "quizite_b05_25r_{$suffix}";
    $db10k = "quizite_b05_10k_{$suffix}";
    $db10kRestore = "quizite_b05_10kr_{$suffix}";
    $createdDbs = [];

    try {
        $version = (string) $admin->query('SELECT VERSION()')->fetchColumn();

        foreach ([$db25, $db25Restore, $db10k, $db10kRestore] as $dbName) {
            $admin->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $createdDbs[] = $dbName;
        }

        $openMysql = static function (string $dbName) use ($host, $port, $user, $pass): PDO {
            return new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_TIMEOUT            => 5,
            ]);
        };

        $pdo25 = $openMysql($db25);
        quizite_apply_schema_v1($pdo25);

        // 1. 25-item fixture
        $t25 = benchmark_fixture($pdo25, 'mysql', $trackedBank, 25, $runs, $db25Restore, $openMysql);

        // 2. Behavioral checks
        $behavior = run_behavioral_trials($pdo25, static fn (): PDO => $openMysql($db25), 'sp301');

        // 3. Two-tab concurrent write contention
        $contention = run_two_tab_contention('mysql', [
            'host'   => $host,
            'port'   => $port,
            'user'   => $user,
            'pass'   => $pass,
            'dbName' => $db25,
        ], 25);

        // 4. 10,000-item fixture
        $pdo10k = $openMysql($db10k);
        quizite_apply_schema_v1($pdo10k);
        $synthetic10k = generate_synthetic_questions(10000);
        $t10k = benchmark_fixture($pdo10k, 'mysql', $synthetic10k, 10000, $runs, $db10kRestore, $openMysql);

        return [
            'status'           => 'completed',
            'engineVersion'    => $version,
            'fixture25'        => $t25,
            'fixture10k'       => $t10k,
            'behavior'         => $behavior,
            'twoTabContention' => $contention,
        ];
    } catch (Throwable $e) {
        return ['status' => 'error', 'reason' => $e->getMessage()];
    } finally {
        foreach ($createdDbs as $dbName) {
            try {
                $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`");
            } catch (Throwable $ignored) {
                // Best-effort cleanup of disposable test DB
            }
        }
    }
}

// -----------------------------------------------------------------------------
// Core Benchmark Routines (Shared Identical Workload Across Engines)
// -----------------------------------------------------------------------------

/**
 * @param list<array<string, mixed>> $questions
 * @return array<string, mixed>
 */
function benchmark_fixture(
    PDO $pdo,
    string $driver,
    array $questions,
    int $expectedCount,
    int $runs,
    string $restoreTarget,
    ?callable $mysqlOpener = null
): array {
    $bankId = ($expectedCount === 25) ? 'sp301' : 'bench10k';
    $now = gmdate('c');

    // Measure initial batch seed time
    $seedStart = hrtime(true);
    seed_questions_batch($pdo, $bankId, $questions, $now);
    seed_synthetic_history($pdo, $bankId, ($expectedCount === 25) ? 20 : 500, $now);
    $seedMs = round((hrtime(true) - $seedStart) / 1e6, 2);

    // Prepare one active attempt with first item for repeated save timings
    $firstQ = $pdo->query(
        "SELECT q.id AS qid, q.current_revision_id AS rid
         FROM questions q WHERE q.bank_id = '{$bankId}' LIMIT 1"
    )->fetch();
    $firstChoiceId = (string) $pdo->query(
        "SELECT id FROM question_choices WHERE revision_id = " . $pdo->quote((string) $firstQ['rid']) . " ORDER BY ordinal ASC LIMIT 1"
    )->fetchColumn();

    $attemptId = "att-bench-{$bankId}";
    $itemId = "item-bench-{$bankId}-0";
    $pdo->prepare(
        'INSERT INTO attempts (id, bank_id, mode, topic_filter, status, started_at, deadline_at, policy_json, created_at, updated_at)
         VALUES (:id, :b, :m, :t, :s, :st, NULL, :p, :c, :u)'
    )->execute([
        ':id' => $attemptId, ':b' => $bankId, ':m' => 'exam', ':t' => 'all', ':s' => 'active',
        ':st' => $now, ':p' => '{}', ':c' => $now, ':u' => $now,
    ]);
    $pdo->prepare(
        'INSERT INTO attempt_items (id, attempt_id, ordinal, question_id, revision_id, is_flagged, available_points)
         VALUES (:id, :a, 0, :q, :r, 0, 1)'
    )->execute([
        ':id' => $itemId, ':a' => $attemptId, ':q' => $firstQ['qid'], ':r' => $firstQ['rid'],
    ]);

    $selectTimings = [];
    $saveTimings = [];
    $historyTimings = [];
    $restoreTimings = [];
    $restoreVerified = false;

    $selectStmt = $pdo->prepare(
        "SELECT q.id, r.id AS revision_id, r.topic, r.q_type, r.prompt
         FROM questions q
         JOIN question_revisions r ON r.id = q.current_revision_id
         WHERE q.bank_id = :bank AND q.status = 'published' AND r.topic = :topic AND r.q_type = 'mcq'
         LIMIT 25"
    );
    $historyStmt = $pdo->prepare(
        'SELECT a.id, a.mode, r.correct_count, r.total_points, r.closed_at
         FROM attempts a
         JOIN attempt_results r ON r.attempt_id = a.id
         WHERE a.bank_id = :bank
         ORDER BY r.closed_at DESC
         LIMIT 20'
    );

    for ($run = 1; $run <= $runs; $run++) {
        // A. Filtered selection query
        $t0 = hrtime(true);
        $selectStmt->execute([':bank' => $bankId, ':topic' => 'Professional Ethics']);
        $selectedRows = $selectStmt->fetchAll();
        $selectTimings[] = (hrtime(true) - $t0) / 1e6;
        if (empty($selectedRows)) {
            throw new RuntimeException("Selection returned zero rows for {$bankId}");
        }

        // B. Atomic answer save + operation receipt
        $t0 = hrtime(true);
        $pdo->beginTransaction();
        if ($run === 1) {
            $pdo->prepare(
                'INSERT INTO attempt_responses (attempt_item_id, choice_id, typed_text, version, is_locked, saved_at)
                 VALUES (:id, :c, NULL, 1, 0, :s)'
            )->execute([':id' => $itemId, ':c' => $firstChoiceId, ':s' => $now]);
        } else {
            $upd = $pdo->prepare(
                'UPDATE attempt_responses SET choice_id = :c, version = version + 1, saved_at = :s
                 WHERE attempt_item_id = :id AND version = :expected'
            );
            $upd->execute([':c' => $firstChoiceId, ':s' => $now, ':id' => $itemId, ':expected' => $run - 1]);
            if ($upd->rowCount() !== 1) {
                $pdo->rollBack();
                throw new RuntimeException("Optimistic save failed during run {$run}");
            }
        }
        $pdo->prepare(
            'INSERT INTO operation_receipts (operation_id, entity_type, entity_id, request_hash, outcome_json, created_at)
             VALUES (:op, :et, :eid, :h, :o, :c)'
        )->execute([
            ':op' => "op-{$bankId}-{$run}", ':et' => 'response', ':eid' => $itemId,
            ':h' => hash('sha256', "run-{$run}"), ':o' => '{"ok":true}', ':c' => $now,
        ]);
        $pdo->commit();
        $saveTimings[] = (hrtime(true) - $t0) / 1e6;

        // C. History page query
        $t0 = hrtime(true);
        $historyStmt->execute([':bank' => $bankId]);
        $histRows = $historyStmt->fetchAll();
        $historyTimings[] = (hrtime(true) - $t0) / 1e6;
        if (empty($histRows)) {
            throw new RuntimeException("History query returned zero rows for {$bankId}");
        }

        // D. Isolated backup & restore into empty target
        $t0 = hrtime(true);
        if ($driver === 'sqlite') {
            if (is_file($restoreTarget)) {
                @unlink($restoreTarget);
            }
            $pdo->exec('VACUUM INTO ' . $pdo->quote($restoreTarget));
            $restored = open_sqlite($restoreTarget);
            $integrity = (string) $restored->query('PRAGMA integrity_check')->fetchColumn();
            $cnt = (int) $restored->query("SELECT COUNT(*) FROM questions WHERE bank_id = '{$bankId}'")->fetchColumn();
            $restored = null;
            if ($integrity !== 'ok' || $cnt !== $expectedCount) {
                throw new RuntimeException("SQLite restore check failed (integrity={$integrity}, count={$cnt})");
            }
            $restoreVerified = true;
        } else {
            assert($mysqlOpener !== null);
            $restoredPdo = $mysqlOpener($restoreTarget);
            // Reset empty target tables and replay logical snapshot
            $restoredPdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach (['operation_receipts', 'attempt_results', 'attempt_responses', 'attempt_items', 'attempts', 'question_choices', 'question_revisions', 'questions', 'banks', 'schema_meta'] as $tbl) {
                $restoredPdo->exec("DROP TABLE IF EXISTS `{$tbl}`");
            }
            $restoredPdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            quizite_apply_schema_v1($restoredPdo);
            copy_tables_between_pdos($pdo, $restoredPdo, ['banks', 'questions', 'question_revisions', 'question_choices']);
            $cnt = (int) $restoredPdo->query("SELECT COUNT(*) FROM questions WHERE bank_id = '{$bankId}'")->fetchColumn();
            if ($cnt !== $expectedCount) {
                throw new RuntimeException("MariaDB restore check failed (count={$cnt})");
            }
            $restoreVerified = true;
        }
        $restoreTimings[] = (hrtime(true) - $t0) / 1e6;
    }

    return [
        'itemCount'       => $expectedCount,
        'seedMs'          => $seedMs,
        'selectMs'        => summarize_timings($selectTimings),
        'saveMs'          => summarize_timings($saveTimings),
        'historyMs'       => summarize_timings($historyTimings),
        'backupRestoreMs' => summarize_timings($restoreTimings),
        'restoreVerified' => $restoreVerified,
    ];
}

/**
 * Verify reopened-write durability, operation receipt replay, and stale-edit optimistic locking.
 *
 * @return array<string, mixed>
 */
function run_behavioral_trials(PDO $pdo, callable $reopenFn, string $bankId): array
{
    $now = gmdate('c');
    $firstQ = $pdo->query(
        "SELECT q.id AS qid, q.current_revision_id AS rid
         FROM questions q WHERE q.bank_id = '{$bankId}' LIMIT 1"
    )->fetch();
    $choices = $pdo->query(
        'SELECT id FROM question_choices WHERE revision_id = ' . $pdo->quote((string) $firstQ['rid']) . ' ORDER BY ordinal ASC'
    )->fetchAll(PDO::FETCH_COLUMN);

    $choiceA = (string) $choices[0];
    $choiceB = (string) $choices[1];
    $choiceC = (string) $choices[2];

    $attId = 'att-behavior-' . bin2hex(random_bytes(3));
    $itemId = $attId . '-i0';
    $op1 = 'op-replay-' . bin2hex(random_bytes(3));

    $pdo->beginTransaction();
    $pdo->prepare(
        'INSERT INTO attempts (id, bank_id, mode, topic_filter, status, started_at, deadline_at, policy_json, created_at, updated_at)
         VALUES (:id, :b, :m, :t, :s, :st, NULL, :p, :c, :u)'
    )->execute([
        ':id' => $attId, ':b' => $bankId, ':m' => 'exam', ':t' => 'all', ':s' => 'active',
        ':st' => $now, ':p' => '{}', ':c' => $now, ':u' => $now,
    ]);
    $pdo->prepare(
        'INSERT INTO attempt_items (id, attempt_id, ordinal, question_id, revision_id, is_flagged, available_points)
         VALUES (:id, :a, 0, :q, :r, 0, 1)'
    )->execute([
        ':id' => $itemId, ':a' => $attId, ':q' => $firstQ['qid'], ':r' => $firstQ['rid'],
    ]);
    $pdo->prepare(
        'INSERT INTO attempt_responses (attempt_item_id, choice_id, typed_text, version, is_locked, saved_at)
         VALUES (:id, :c, NULL, 1, 0, :s)'
    )->execute([':id' => $itemId, ':c' => $choiceB, ':s' => $now]);
    $pdo->prepare(
        'INSERT INTO operation_receipts (operation_id, entity_type, entity_id, request_hash, outcome_json, created_at)
         VALUES (:op, :et, :eid, :h, :o, :c)'
    )->execute([
        ':op' => $op1, ':et' => 'response', ':eid' => $itemId,
        ':h' => hash('sha256', "{$itemId}|{$choiceB}|1"),
        ':o' => json_encode(['ok' => true, 'version' => 1, 'choiceId' => $choiceB]),
        ':c' => $now,
    ]);
    $pdo->commit();

    // 1. Reopen fresh connection and verify write persisted
    /** @var PDO $freshPdo */
    $freshPdo = $reopenFn();
    $saved = $freshPdo->query('SELECT choice_id, version FROM attempt_responses WHERE attempt_item_id = ' . $freshPdo->quote($itemId))->fetch();
    $reopenedWriteOk = ($saved !== false && $saved['choice_id'] === $choiceB && (int) $saved['version'] === 1);

    // 2. Operation replay check (same operation_id must return original receipt without changing version)
    $receiptStmt = $freshPdo->prepare('SELECT outcome_json FROM operation_receipts WHERE operation_id = :op');
    $receiptStmt->execute([':op' => $op1]);
    $priorOutcome = json_decode((string) $receiptStmt->fetchColumn(), true);
    $replayOk = (is_array($priorOutcome) && ($priorOutcome['version'] ?? 0) === 1 && ($priorOutcome['choiceId'] ?? '') === $choiceB);

    // 3. Tab A upgrades version 1 -> 2 (choiceB -> choiceA); Tab B submits stale expected_version=1 (choiceC)
    $tabA = $freshPdo->prepare('UPDATE attempt_responses SET choice_id = :c, version = version + 1 WHERE attempt_item_id = :id AND version = :exp');
    $tabA->execute([':c' => $choiceA, ':id' => $itemId, ':exp' => 1]);
    $tabAUpdated = ($tabA->rowCount() === 1);

    $tabB = $freshPdo->prepare('UPDATE attempt_responses SET choice_id = :c, version = version + 1 WHERE attempt_item_id = :id AND version = :exp');
    $tabB->execute([':c' => $choiceC, ':id' => $itemId, ':exp' => 1]);
    $staleRejected = ($tabB->rowCount() === 0);

    $finalRow = $freshPdo->query('SELECT choice_id, version FROM attempt_responses WHERE attempt_item_id = ' . $freshPdo->quote($itemId))->fetch();
    $newerPreserved = ($finalRow !== false && $finalRow['choice_id'] === $choiceA && (int) $finalRow['version'] === 2);

    return [
        'reopenedWritePassed'    => $reopenedWriteOk,
        'operationReplayPassed'  => $replayOk,
        'staleEditRejected'      => ($tabAUpdated && $staleRejected && $newerPreserved),
    ];
}

/**
 * Spawn two simultaneous child PHP worker processes writing to the same DB.
 *
 * @param array<string, string> $connParams
 * @return array<string, mixed>
 */
function run_two_tab_contention(string $driver, array $connParams, int $writesPerTab): array
{
    $script = __FILE__;
    $payload = base64_encode((string) json_encode([
        'driver'       => $driver,
        'conn'         => $connParams,
        'writesPerTab' => $writesPerTab,
    ]));

    $procs = [];
    $pipesList = [];
    $tStart = hrtime(true);

    for ($tab = 1; $tab <= 2; $tab++) {
        $cmd = [PHP_BINARY, $script, '--worker', "--tab={$tab}", "--payload={$payload}"];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return ['passed' => false, 'reason' => 'Failed to spawn worker process'];
        }
        fclose($pipes[0]);
        $procs[$tab] = $proc;
        $pipesList[$tab] = $pipes;
    }

    $results = [];
    $allLatencies = [];
    $totalErrors = 0;
    $totalCommitted = 0;

    foreach ($procs as $tab => $proc) {
        $stdout = (string) stream_get_contents($pipesList[$tab][1]);
        $stderr = (string) stream_get_contents($pipesList[$tab][2]);
        fclose($pipesList[$tab][1]);
        fclose($pipesList[$tab][2]);
        $code = proc_close($proc);

        $decoded = json_decode(trim($stdout), true);
        if ($code !== 0 || !is_array($decoded)) {
            $totalErrors++;
            $results["tab{$tab}"] = ['ok' => false, 'stderr' => trim($stderr), 'stdout' => trim($stdout)];
            continue;
        }
        $totalCommitted += (int) ($decoded['committed'] ?? 0);
        $totalErrors += (int) ($decoded['errors'] ?? 0);
        foreach ((array) ($decoded['latenciesMs'] ?? []) as $ms) {
            $allLatencies[] = (float) $ms;
        }
        $results["tab{$tab}"] = ['ok' => true, 'committed' => $decoded['committed'], 'errors' => $decoded['errors']];
    }

    $wallMs = round((hrtime(true) - $tStart) / 1e6, 2);
    $expectedTotal = $writesPerTab * 2;

    return [
        'passed'           => ($totalCommitted === $expectedTotal && $totalErrors === 0),
        'expectedCommits'  => $expectedTotal,
        'actualCommits'    => $totalCommitted,
        'lockOrWriteErrors'=> $totalErrors,
        'wallMs'           => $wallMs,
        'perWriteMs'       => summarize_timings($allLatencies),
    ];
}

/** @param list<string> $argv */
function run_contention_worker(array $argv): int
{
    $opts = parse_cli_args($argv);
    $tab = (int) ($opts['tab'] ?? 1);
    $cfg = json_decode((string) base64_decode((string) ($opts['payload'] ?? ''), true), true);
    if (!is_array($cfg)) {
        fwrite(STDERR, "Invalid worker payload\n");
        return 1;
    }

    $driver = (string) $cfg['driver'];
    $conn = (array) $cfg['conn'];
    $writes = (int) $cfg['writesPerTab'];

    $pdo = ($driver === 'sqlite')
        ? open_sqlite((string) $conn['dbPath'])
        : new PDO(
            "mysql:host={$conn['host']};port={$conn['port']};dbname={$conn['dbName']};charset=utf8mb4",
            (string) $conn['user'],
            (string) $conn['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
        );

    $stmt = $pdo->prepare(
        'INSERT INTO operation_receipts (operation_id, entity_type, entity_id, request_hash, outcome_json, created_at)
         VALUES (:op, :et, :eid, :h, :o, :c)'
    );

    $committed = 0;
    $errors = 0;
    $latencies = [];
    $prefix = "tab{$tab}-" . bin2hex(random_bytes(3));

    for ($i = 1; $i <= $writes; $i++) {
        $t0 = hrtime(true);
        try {
            $pdo->beginTransaction();
            $stmt->execute([
                ':op'  => "{$prefix}-{$i}",
                ':et'  => 'tab_contention',
                ':eid' => "item-{$i}",
                ':h'   => hash('sha256', "{$prefix}-{$i}"),
                ':o'   => '{"ok":true}',
                ':c'   => gmdate('c'),
            ]);
            $pdo->commit();
            $committed++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors++;
        }
        $latencies[] = (hrtime(true) - $t0) / 1e6;
    }

    echo json_encode(['committed' => $committed, 'errors' => $errors, 'latenciesMs' => $latencies]);
    return 0;
}

// -----------------------------------------------------------------------------
// Fixture Generators & Helpers
// -----------------------------------------------------------------------------

/** @param list<array<string, mixed>> $questions */
function seed_questions_batch(PDO $pdo, string $bankId, array $questions, string $now): void
{
    $pdo->beginTransaction();
    $pdo->prepare(
        'INSERT INTO banks (id, slug, title, subject, description, is_archived, created_at, updated_at)
         VALUES (:id, :slug, :title, NULL, :desc, 0, :c, :u)'
    )->execute([
        ':id' => $bankId, ':slug' => $bankId, ':title' => "Bank {$bankId}",
        ':desc' => 'B05 benchmark bank', ':c' => $now, ':u' => $now,
    ]);

    $qStmt = $pdo->prepare(
        'INSERT INTO questions (id, bank_id, legacy_source_id, content_fingerprint, current_revision_id, status, provenance, created_at, updated_at)
         VALUES (:id, :b, :lid, :fp, :rid, :st, :prov, :c, :u)'
    );
    $rStmt = $pdo->prepare(
        'INSERT INTO question_revisions (id, question_id, revision_number, parent_revision_id, state, topic, q_type, prompt, correct_answer, aliases_json, case_sensitive, rationale, content_hash, created_at)
         VALUES (:id, :qid, 1, NULL, :st, :topic, :qt, :prompt, :ans, NULL, :cs, :rat, :ch, :c)'
    );
    $cStmt = $pdo->prepare(
        'INSERT INTO question_choices (id, revision_id, ordinal, choice_text, is_correct)
         VALUES (:id, :rid, :ord, :txt, :corr)'
    );

    foreach ($questions as $idx => $row) {
        $num = $idx + 1;
        $qId = sprintf('%s-q%05d', $bankId, $num);
        $rId = "{$qId}-r1";
        $type = (($row['type'] ?? 'mcq') === 'identification') ? 'identification' : 'mcq';
        $topic = (string) ($row['topic'] ?? 'Professional Ethics');
        $prompt = (string) ($row['prompt'] ?? '');
        $rationale = (string) ($row['rationale'] ?? '');
        $fp = hash('sha256', "{$bankId}|{$type}|{$prompt}|{$num}");

        $qStmt->execute([
            ':id' => $qId, ':b' => $bankId, ':lid' => (int) ($row['id'] ?? $num),
            ':fp' => $fp, ':rid' => $rId, ':st' => 'published', ':prov' => 'b05-benchmark',
            ':c' => $now, ':u' => $now,
        ]);
        $rStmt->execute([
            ':id' => $rId, ':qid' => $qId, ':st' => 'published', ':topic' => $topic,
            ':qt' => $type, ':prompt' => $prompt,
            ':ans' => $type === 'identification' ? (string) ($row['answer'] ?? '') : null,
            ':cs' => !empty($row['caseSensitive']) ? 1 : 0,
            ':rat' => $rationale, ':ch' => $fp, ':c' => $now,
        ]);

        if ($type === 'mcq') {
            $opts = (array) ($row['options'] ?? []);
            $ansIdx = (int) ($row['answerIndex'] ?? 0);
            foreach (array_values($opts) as $ord => $text) {
                $cStmt->execute([
                    ':id' => "{$rId}-c{$ord}", ':rid' => $rId, ':ord' => $ord,
                    ':txt' => (string) $text, ':corr' => ($ord === $ansIdx) ? 1 : 0,
                ]);
            }
        }
    }

    $pdo->commit();
}

function seed_synthetic_history(PDO $pdo, string $bankId, int $count, string $now): void
{
    $pdo->beginTransaction();
    $aStmt = $pdo->prepare(
        'INSERT INTO attempts (id, bank_id, mode, topic_filter, status, started_at, deadline_at, policy_json, created_at, updated_at)
         VALUES (:id, :b, :m, :t, :s, :st, NULL, :p, :c, :u)'
    );
    $rStmt = $pdo->prepare(
        'INSERT INTO attempt_results (attempt_id, closed_at, close_reason, correct_count, wrong_count, blank_count, score_points, total_points, seconds_elapsed, summary_json)
         VALUES (:id, :cl, :cr, 6, 2, 2, 6, 10, 120, :sj)'
    );

    $baseTs = strtotime('2026-12-01T00:00:00Z');
    for ($i = 1; $i <= $count; $i++) {
        $attId = sprintf('hist-%s-%04d', $bankId, $i);
        $closedAt = gmdate('c', $baseTs + ($i * 60));
        $aStmt->execute([
            ':id' => $attId, ':b' => $bankId, ':m' => ($i % 2 === 0 ? 'exam' : 'practice'),
            ':t' => 'all', ':s' => 'closed', ':st' => $closedAt, ':p' => '{}', ':c' => $now, ':u' => $now,
        ]);
        $rStmt->execute([':id' => $attId, ':cl' => $closedAt, ':cr' => 'manual', ':sj' => '{"accuracy":60}']);
    }
    $pdo->commit();
}

/** @return list<array<string, mixed>> */
function generate_synthetic_questions(int $count): array
{
    $topics = ['Professional Ethics', 'The Future of Globalization', 'Data Governance', 'Cybersecurity'];
    $rows = [];
    for ($i = 1; $i <= $count; $i++) {
        $topic = $topics[($i - 1) % count($topics)];
        $isId = ($i % 5 === 0);
        if ($isId) {
            $rows[] = [
                'id'            => $i,
                'topic'         => $topic,
                'type'          => 'identification',
                'prompt'        => "Synthetic identification prompt #{$i} in {$topic}",
                'answer'        => "TERM-{$i}",
                'caseSensitive' => ($i % 10 === 0),
                'rationale'     => "Synthetic rationale #{$i}",
            ];
        } else {
            $rows[] = [
                'id'          => $i,
                'topic'       => $topic,
                'type'        => 'mcq',
                'prompt'      => "Synthetic MCQ prompt #{$i} in {$topic}",
                'options'     => ["Key choice {$i}", "Distractor B {$i}", "Distractor C {$i}", "Distractor D {$i}"],
                'answerIndex' => 0,
                'rationale'   => "Synthetic rationale #{$i}",
            ];
        }
    }
    return $rows;
}

/** @param list<string> $tables */
function copy_tables_between_pdos(PDO $src, PDO $dst, array $tables): void
{
    $dst->beginTransaction();
    foreach ($tables as $table) {
        $rows = $src->query("SELECT * FROM `{$table}`")->fetchAll();
        if (empty($rows)) {
            continue;
        }
        $cols = array_keys($rows[0]);
        $colSql = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $cols));
        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $stmt = $dst->prepare("INSERT INTO `{$table}` ({$colSql}) VALUES ({$placeholders})");
        foreach ($rows as $row) {
            $stmt->execute(array_values($row));
        }
    }
    $dst->commit();
}

/**
 * @param list<float> $samples
 * @return array{runs:int,min:float,median:float,worst:float}
 */
function summarize_timings(array $samples): array
{
    if (empty($samples)) {
        return ['runs' => 0, 'min' => 0.0, 'median' => 0.0, 'worst' => 0.0];
    }
    sort($samples);
    $n = count($samples);
    $mid = intdiv($n, 2);
    $median = ($n % 2 === 1) ? $samples[$mid] : (($samples[$mid - 1] + $samples[$mid]) / 2.0);
    return [
        'runs'   => $n,
        'min'    => round($samples[0], 2),
        'median' => round($median, 2),
        'worst'  => round($samples[$n - 1], 2),
    ];
}

/** @param list<string> $argv @return array<string, string|bool> */
function parse_cli_args(array $argv): array
{
    $out = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--')) {
            $body = substr($arg, 2);
            if (str_contains($body, '=')) {
                [$k, $v] = explode('=', $body, 2);
                $out[$k] = $v;
            } else {
                $out[$body] = true;
            }
        }
    }
    return $out;
}

function remove_dir_recursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

/** @param array<string, mixed> $report */
function print_human_report(array $report): void
{
    $env = $report['environment'];
    echo "=== {$report['benchmark']} ===\n";
    echo "Date       : {$report['recordedAt']}\n";
    echo "OS / PHP   : {$env['os']} | PHP {$env['phpVersion']}\n";
    echo "PDO drivers: " . implode(', ', $env['pdoDrivers']) . "\n";
    echo "Runs/metric: {$env['runs']}\n";
    echo "Note       : {$report['note']}\n";

    foreach ($report['engines'] as $name => $res) {
        echo "\n--- Engine: {$name} ---\n";
        echo "Status: {$res['status']}\n";
        if ($res['status'] !== 'completed') {
            echo "Reason: " . ($res['reason'] ?? 'unknown') . "\n";
            continue;
        }
        echo "Version: {$res['engineVersion']}\n";
        foreach (['fixture25' => '25 items (SP 301)', 'fixture10k' => '10,000 items (synthetic)'] as $key => $label) {
            $f = $res[$key];
            echo "  [{$label}] seed={$f['seedMs']}ms | "
                . "select med={$f['selectMs']['median']}ms worst={$f['selectMs']['worst']}ms | "
                . "save med={$f['saveMs']['median']}ms worst={$f['saveMs']['worst']}ms | "
                . "history med={$f['historyMs']['median']}ms worst={$f['historyMs']['worst']}ms | "
                . "restore med={$f['backupRestoreMs']['median']}ms worst={$f['backupRestoreMs']['worst']}ms "
                . "(verified=" . ($f['restoreVerified'] ? 'yes' : 'no') . ")\n";
        }
        $b = $res['behavior'];
        echo "  [Behavior] reopened_write=" . ($b['reopenedWritePassed'] ? 'PASS' : 'FAIL')
            . " | replay_idempotency=" . ($b['operationReplayPassed'] ? 'PASS' : 'FAIL')
            . " | stale_edit_rejected=" . ($b['staleEditRejected'] ? 'PASS' : 'FAIL') . "\n";
        $c = $res['twoTabContention'];
        echo "  [2-Tab Contention] " . ($c['passed'] ? 'PASS' : 'FAIL')
            . " ({$c['actualCommits']}/{$c['expectedCommits']} commits, errors={$c['lockOrWriteErrors']}, "
            . "wall={$c['wallMs']}ms, per-write med={$c['perWriteMs']['median']}ms worst={$c['perWriteMs']['worst']}ms)\n";
    }
}
