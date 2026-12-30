<?php
declare(strict_types=1);

/**
 * Quizite M5 B17 Legacy Migration, Repeat Idempotency & Paired Rollback Rehearsal CLI.
 *
 * Operates strictly on disposable temporary copies inside sys_get_temp_dir().
 * Never modifies tracked api/data/* or any live user workspace.
 *
 * Exercises (T26 + T23 with real B14 summary fixtures):
 *   1. Real B14 CSV and JSON summary exports generated from an active run are rejected by B15 restore
 *      without mutating the active workspace.
 *   2. Pre-migration verified B15 backup snapshot is captured before migration.
 *   3. Copied legacy JSON + copied legacy SQL DB (schema.sql mirror) with overlapping IDs,
 *      conflicting answer keys, preference drift, and summary-only runs are migrated (Pass 1).
 *   4. Repeat import (Pass 2) adds 0 duplicate questions, 0 duplicate conflicts, and 0 duplicate summaries.
 *   5. Unknown item-level answers in legacy summary runs remain unknown (0 fabricated attempts/responses).
 *   6. Paired rollback restores the verified pre-migration snapshot and proves 100% row-for-row parity.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This rehearsal tool must be executed via PHP CLI.\n");
    exit(1);
}

$rootDir = dirname(__DIR__);
$keepTemp = in_array('--keep-temp', $argv, true);
$jsonMode = in_array('--json', $argv, true);

$workDir = sys_get_temp_dir() . '/quizite_m5_b17_rehearsal_' . bin2hex(random_bytes(4));
$dataDir = $workDir . '/workspace_data';
$legacyJsonDir = $workDir . '/copied_legacy_json';
$legacyDbPath = $workDir . '/copied_legacy_sp301.sqlite';

@mkdir($dataDir, 0775, true);
@mkdir($legacyJsonDir, 0775, true);

// Isolate runtime environment strictly to disposable temp directory
putenv('QUIZITE_DATA_DIR=' . $dataDir);
putenv('QUIZITE_DB_ENABLED=0');
putenv('QUIZITE_DB_DRIVER=sqlite');
putenv('QUIZITE_SQLITE_PATH=' . $dataDir . '/quizite.sqlite');

require_once $rootDir . '/api/includes/storage.php';
require_once $rootDir . '/api/includes/helper.php';
require_once $rootDir . '/api/includes/schema_v1.php';
require_once $rootDir . '/api/includes/db.php';
require_once $rootDir . '/api/includes/starter_loader.php';
require_once $rootDir . '/api/includes/content_repository.php';
require_once $rootDir . '/api/includes/attempt_repository.php';
require_once $rootDir . '/api/includes/backup_repository.php';
require_once $rootDir . '/api/includes/migration_repository.php';

$cleanup = static function (string $dir): void {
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
};

$assert = static function (bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException($msg);
    }
};

try {
    // 1. Seed a clean baseline workspace with SP 301 + saved preferences + 1 completed 6/10 run
    $pdo = quizite_ensure_v1_ready();
    $savedPrefs = save_preferences_with_fallback([
        'confirmIdentification'  => false,
        'examSecondsPerQuestion' => 45,
    ]);

    $started = quizite_create_attempt($pdo, [
        'mode'   => 'practice',
        'bankId' => 'sp301',
        'topic'  => 'all',
        'type'   => 'all',
        'count'  => 10,
    ], $savedPrefs);
    $assert(!empty($started['ok']) && count($started['questions'] ?? []) === 10, 'Baseline 10-item run failed to start.');
    $attemptId = (string) $started['attemptId'];

    // Answer first 6 items (intentionally mix correct/wrong/blank to yield a real saved result)
    foreach (array_slice($started['questions'], 0, 8) as $i => $q) {
        $payload = ['attemptItemId' => $q['attemptItemId'], 'operationId' => 'b17-op-' . $i];
        if ($q['type'] === 'mcq') {
            $payload['choiceId'] = $q['choices'][0]['id'];
        } else {
            $payload['answerText'] = 'Sample Answer';
        }
        $g = quizite_grade_attempt_item($pdo, $attemptId, $payload);
        $assert(!empty($g['ok']), "Baseline grading failed on item {$i}.");
    }
    $finished = quizite_finish_attempt($pdo, $attemptId, 75, 'manual', 'b17-fin-1');
    $assert(!empty($finished['ok']), 'Baseline run finish failed.');

    // 2. Generate real B14 JSON and CSV summary exports and verify B15 restore rejects BOTH without modifying data (D06/T23)
    $detail = quizite_get_result_detail($pdo, $attemptId);
    $assert($detail !== null, 'Baseline result detail missing.');
    $realSummaryJson = (string) json_encode(quizite_build_summary_export_json([$detail], ['attemptId' => $attemptId]), JSON_PRETTY_PRINT);
    $realSummaryCsv = quizite_build_summary_export_csv([$detail]);

    $sigBeforeReject = quizite_workspace_parity_signature($pdo);

    $rejJson = quizite_restore_workspace_backup($realSummaryJson, 'quizite-summary-only-run.json');
    $assert(empty($rejJson['ok']) && ($rejJson['code'] ?? '') === 'SUMMARY_EXPORT_NOT_RESTORABLE', 'Real B14 JSON summary was not rejected as non-restorable.');

    $rejCsv = quizite_restore_workspace_backup($realSummaryCsv, 'quizite-summary-only-run.csv');
    $assert(empty($rejCsv['ok']) && ($rejCsv['code'] ?? '') === 'SUMMARY_EXPORT_NOT_RESTORABLE', 'Real B14 CSV summary was not rejected as non-restorable.');

    $sigAfterReject = quizite_workspace_parity_signature($pdo);
    $assert($sigBeforeReject['tablesSha256'] === $sigAfterReject['tablesSha256'], 'Workspace changed after rejecting B14 summary fixtures.');

    // 3. Capture verified pre-migration B15 workspace backup & parity signature
    $preMigrationBackup = quizite_export_workspace_backup($pdo);
    $preMigrationBackupJson = (string) json_encode($preMigrationBackup, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $preSig = quizite_workspace_parity_signature($pdo);
    $preAttemptsCount = (int) $pdo->query('SELECT COUNT(*) FROM attempts')->fetchColumn();
    $preResponsesCount = (int) $pdo->query('SELECT COUNT(*) FROM attempt_responses')->fetchColumn();

    // 4. Prepare DISPOSABLE COPIED legacy JSON + legacy DB fixtures (originals untouched!)
    $trackedCanonical = read_seed_json_store('questions.json');
    $assert(is_array($trackedCanonical) && count($trackedCanonical) === 25, 'Canonical api/data/questions.json missing.');

    // Copied legacy JSON questions:
    //   - ID 3: exact duplicate of canonical #3 (should match existing with 0 duplicates)
    //   - ID 1: SAME prompt as canonical #1 but CONFLICTING answer key (should keep canonical key & record conflict!)
    //   - ID 2: DIFFERENT new content reusing numeric ID 2 (overlapping ID -> import under stable UID + record conflict!)
    $conflictQ1 = $trackedCanonical[0];
    $conflictQ1['answerIndex'] = ((int) $conflictQ1['answerIndex'] + 1) % count($conflictQ1['options']);
    $conflictQ1['rationale'] = 'Conflicting legacy JSON rationale claiming a different key.';

    $overlapNewJsonQ = [
        'id'          => 2,
        'topic'       => 'Professional Ethics',
        'type'        => 'mcq',
        'prompt'      => 'Legacy JSON unique question sharing numeric ID 2: which safeguard protects backup files against tampering?',
        'options'     => ['Cryptographic SHA-256 checksum', 'Deleting version numbers', 'Public web indexing', 'Skipping validation'],
        'answerIndex' => 0,
        'rationale'   => 'A cryptographic checksum detects damaged or altered backup payloads.',
    ];

    file_put_contents($legacyJsonDir . '/questions.json', json_encode([$trackedCanonical[2], $conflictQ1, $overlapNewJsonQ], JSON_PRETTY_PRINT));
    file_put_contents($legacyJsonDir . '/preferences.json', json_encode([
        'confirmIdentification'  => true,
        'examSecondsPerQuestion' => 60,
    ], JSON_PRETTY_PRINT));
    file_put_contents($legacyJsonDir . '/runs.json', json_encode([
        [
            'mode'           => 'practice',
            'topic'          => 'Professional Ethics',
            'score'          => 7,
            'total'          => 10,
            'secondsElapsed' => 180,
            'missed'         => [['questionId' => 1, 'prompt' => 'Legacy missed prompt']],
            'recordedAt'     => '2026-12-20T10:15:00Z',
        ],
    ], JSON_PRETTY_PRINT));

    // Copied legacy SQL DB matching api/sql/schema.sql (questions, user_preferences, quiz_runs)
    $legacyDbPdo = new PDO('sqlite:' . $legacyDbPath, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $legacyDbPdo->exec(
        'CREATE TABLE questions (
            id INTEGER PRIMARY KEY,
            topic TEXT NOT NULL,
            q_type TEXT NOT NULL,
            prompt TEXT NOT NULL,
            options_json TEXT NULL,
            correct_answer TEXT NOT NULL,
            case_sensitive INTEGER NOT NULL DEFAULT 0,
            rationale TEXT NOT NULL
        )'
    );
    $legacyDbPdo->exec(
        'CREATE TABLE user_preferences (
            pref_key TEXT PRIMARY KEY,
            confirm_identification INTEGER NOT NULL DEFAULT 1,
            exam_seconds_per_question INTEGER NOT NULL DEFAULT 60
        )'
    );
    $legacyDbPdo->exec(
        'CREATE TABLE quiz_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            mode TEXT NOT NULL,
            topic TEXT NOT NULL,
            score INTEGER NOT NULL,
            total_items INTEGER NOT NULL,
            seconds_elapsed INTEGER NOT NULL,
            missed_json TEXT NULL,
            created_at TEXT NOT NULL
        )'
    );

    // Insert 1 conflicting identification key (canonical #21 RA 10173 -> wrong key 'RA 10175') and 1 distinct item reusing ID 5
    $canon21 = null;
    foreach ($trackedCanonical as $cq) {
        if ((int) ($cq['id'] ?? 0) === 21) {
            $canon21 = $cq;
            break;
        }
    }
    $assert($canon21 !== null, 'Canonical item #21 not found.');

    $qIns = $legacyDbPdo->prepare(
        'INSERT INTO questions (id, topic, q_type, prompt, options_json, correct_answer, case_sensitive, rationale)
         VALUES (:id, :topic, :qt, :prompt, :opts, :ans, :cs, :rat)'
    );
    $qIns->execute([
        ':id'     => 21,
        ':topic'  => $canon21['topic'],
        ':qt'     => 'identification',
        ':prompt' => $canon21['prompt'],
        ':opts'   => null,
        ':ans'    => 'RA 10175',
        ':cs'     => 1,
        ':rat'    => 'Conflicting legacy DB answer key.',
    ]);
    $qIns->execute([
        ':id'     => 5,
        ':topic'  => 'The Future of Globalization',
        ':qt'     => 'identification',
        ':prompt' => 'Legacy DB unique question sharing numeric ID 5: name the rollback principle that reopens a verified original copy.',
        ':opts'   => null,
        ':ans'    => 'Paired Rollback',
        ':cs'     => 0,
        ':rat'    => 'Paired rollback restores a verified pre-migration snapshot.',
    ]);
    $legacyDbPdo->exec("INSERT INTO user_preferences (pref_key, confirm_identification, exam_seconds_per_question) VALUES ('default', 1, 90)");
    $legacyDbPdo->exec(
        "INSERT INTO quiz_runs (mode, topic, score, total_items, seconds_elapsed, missed_json, created_at)
         VALUES ('exam', 'all', 18, 25, 920, '[{\"questionId\":21,\"prompt\":\"Legacy DB missed item\"}]', '2026-12-21T08:00:00Z')"
    );

    $sources = [
        quizite_extract_legacy_json_source($legacyJsonDir, 'copied-legacy-json'),
        quizite_extract_legacy_db_source($legacyDbPdo, 'copied-legacy-db'),
    ];
    $legacyDbPdo = null;

    // 5. Pass 1 Migration
    $pass1 = quizite_import_legacy_sources($pdo, $sources, 'sp301');
    $assert($pass1['questionsInserted'] === 2, 'Pass 1 should insert exactly 2 distinct legacy questions.');
    $assert($pass1['questionsMatchedByContent'] === 1, 'Pass 1 should match 1 exact duplicate by content.');
    $assert($pass1['questionsSkippedKeyConflict'] === 2, 'Pass 1 should preserve canonical keys on 2 conflicting-key items.');
    $assert($pass1['questionsInsertedWithIdOverlap'] === 2, 'Pass 1 should detect 2 numeric ID overlaps.');
    $assert($pass1['legacySummariesInserted'] === 2, 'Pass 1 should import 2 summary-only runs into legacy_summaries.');
    $assert($pass1['conflictsRecordedNew'] >= 5, 'Pass 1 should record conflicts for key collisions, ID overlaps, and preference drift.');

    // Verify canonical SP 301 #21 answer key was NOT overwritten and unknown legacy item answers were NOT fabricated
    $keyCheck = $pdo->query("SELECT r.correct_answer FROM questions q JOIN question_revisions r ON r.id = q.current_revision_id WHERE q.id = 'sp301-q21'")->fetchColumn();
    $assert($keyCheck === 'RA 10173', 'Canonical SP 301 #21 key must remain RA 10173 after conflicting legacy import.');
    $postAttemptsCount = (int) $pdo->query('SELECT COUNT(*) FROM attempts')->fetchColumn();
    $postResponsesCount = (int) $pdo->query('SELECT COUNT(*) FROM attempt_responses')->fetchColumn();
    $assert($postAttemptsCount === $preAttemptsCount && $postResponsesCount === $preResponsesCount, 'Legacy summaries must not fabricate attempts or item responses.');

    $qCountAfterPass1 = (int) $pdo->query('SELECT COUNT(*) FROM questions')->fetchColumn();
    $cCountAfterPass1 = (int) $pdo->query('SELECT COUNT(*) FROM reconciliation_conflicts')->fetchColumn();
    $lCountAfterPass1 = (int) $pdo->query('SELECT COUNT(*) FROM legacy_summaries')->fetchColumn();
    $assert($qCountAfterPass1 === 27, 'Expected 25 canonical + 2 distinct migrated = 27 questions.');
    $assert($lCountAfterPass1 === 2, 'Expected 2 legacy summaries after Pass 1.');

    // 6. Pass 2 Repeat Migration (strict idempotency check)
    $pass2 = quizite_import_legacy_sources($pdo, $sources, 'sp301');
    $assert($pass2['questionsInserted'] === 0, 'Pass 2 repeat import must insert 0 duplicate questions.');
    $assert($pass2['conflictsRecordedNew'] === 0, 'Pass 2 repeat import must insert 0 duplicate conflicts.');
    $assert($pass2['legacySummariesInserted'] === 0, 'Pass 2 repeat import must insert 0 duplicate legacy summaries.');
    $assert($pass2['legacySummariesSkippedDuplicate'] === 2, 'Pass 2 must skip both already-imported legacy summaries.');

    $assert((int) $pdo->query('SELECT COUNT(*) FROM questions')->fetchColumn() === $qCountAfterPass1, 'Question count changed on repeat import.');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM reconciliation_conflicts')->fetchColumn() === $cCountAfterPass1, 'Conflict count changed on repeat import.');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM legacy_summaries')->fetchColumn() === $lCountAfterPass1, 'Legacy summary count changed on repeat import.');

    // 7. Paired Rollback Rehearsal -> restore pre-migration backup & verify 100% parity!
    $pdo = null;
    $rollback = quizite_restore_workspace_backup($preMigrationBackupJson, 'pre-migration-backup.json');
    $assert(!empty($rollback['ok']) && !empty($rollback['restored']), 'Paired rollback restore failed: ' . ($rollback['error'] ?? 'unknown'));

    $reopenedPdo = quizite_open_store_pdo(false);
    $assert($reopenedPdo instanceof PDO, 'Failed to reopen workspace after paired rollback.');
    $postRollbackSig = quizite_workspace_parity_signature($reopenedPdo);
    $assert(
        $postRollbackSig['tablesSha256'] === $preSig['tablesSha256'],
        'Paired rollback parity mismatch: restored tables hash does not match verified pre-migration original.'
    );
    $assert(
        $postRollbackSig['tableCounts'] === $preSig['tableCounts'],
        'Paired rollback table counts do not match pre-migration original.'
    );

    $report = [
        'ok'                       => true,
        'milestone'                => 'M5-B17',
        'note'                     => 'M5 B17 synthetic rehearsal only. Acceptance cases T23 and T26 remain Not run until M6 B19.',
        'realB14SummaryRejection'  => [
            'jsonCode' => $rejJson['code'] ?? '',
            'csvCode'  => $rejCsv['code'] ?? '',
            'activeWorkspaceUnchanged' => ($sigBeforeReject['tablesSha256'] === $sigAfterReject['tablesSha256']),
        ],
        'pass1' => [
            'questionsInserted'              => $pass1['questionsInserted'],
            'questionsMatchedByContent'      => $pass1['questionsMatchedByContent'],
            'questionsSkippedKeyConflict'    => $pass1['questionsSkippedKeyConflict'],
            'questionsInsertedWithIdOverlap' => $pass1['questionsInsertedWithIdOverlap'],
            'conflictsRecordedNew'           => $pass1['conflictsRecordedNew'],
            'legacySummariesInserted'        => $pass1['legacySummariesInserted'],
            'fabricatedResponses'            => $postResponsesCount - $preResponsesCount,
        ],
        'pass2Idempotency' => [
            'questionsInserted'               => $pass2['questionsInserted'],
            'conflictsRecordedNew'            => $pass2['conflictsRecordedNew'],
            'legacySummariesInserted'         => $pass2['legacySummariesInserted'],
            'legacySummariesSkippedDuplicate' => $pass2['legacySummariesSkippedDuplicate'],
        ],
        'pairedRollback' => [
            'preMigrationSha256'   => $preSig['tablesSha256'],
            'postRollbackSha256'   => $postRollbackSig['tablesSha256'],
            'exactParityVerified'  => ($postRollbackSig['tablesSha256'] === $preSig['tablesSha256']),
            'tableCounts'          => $postRollbackSig['tableCounts'],
        ],
    ];

    $reopenedPdo = null;
    if (!$keepTemp) {
        $cleanup($workDir);
    }

    if ($jsonMode) {
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    } else {
        echo "=== Quizite M5 B17 Legacy Migration & Paired Rollback Rehearsal ===\n";
        echo "[OK] Real B14 JSON & CSV summary exports rejected without mutating active workspace ({$report['realB14SummaryRejection']['jsonCode']}, {$report['realB14SummaryRejection']['csvCode']}).\n";
        echo "[OK] Pass 1 reconciled copied JSON + SQL DB sources: +{$pass1['questionsInserted']} distinct items, {$pass1['questionsMatchedByContent']} matched, {$pass1['questionsSkippedKeyConflict']} key conflicts preserved, {$pass1['questionsInsertedWithIdOverlap']} ID overlaps preserved, {$pass1['conflictsRecordedNew']} conflicts logged, {$pass1['legacySummariesInserted']} legacy summaries imported (0 fabricated responses).\n";
        echo "[OK] Pass 2 repeat import verified strict idempotency (0 new questions, 0 new conflicts, 0 new legacy summaries).\n";
        echo "[OK] Paired rollback reopened verified pre-migration workspace with 100% SHA-256 & row-count parity ({$postRollbackSig['tablesSha256']}).\n";
    }
    exit(0);
} catch (Throwable $e) {
    if (!$keepTemp) {
        $cleanup($workDir);
    }
    fwrite(STDERR, "[FAIL] M5 B17 rehearsal failed: " . $e->getMessage() . "\n");
    exit(1);
}
