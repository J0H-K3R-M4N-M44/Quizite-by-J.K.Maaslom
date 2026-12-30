<?php
declare(strict_types=1);

/**
 * Quizite B15 Versioned Workspace Backup & Safe Isolated Restore Repository.
 *
 * Guarantees (S19 / R16 / T22 / T23 / T19):
 *   - Exports all logical v1 workspace tables in deterministic FK parent->child order with
 *     schemaVersion, restorableBackup=true, explicit containsCredentials=false, and SHA-256 checksum.
 *   - Excludes secrets, credentials, session IDs, tokens, and host filesystem paths.
 *   - Validates and previews incoming backup files without mutating active storage.
 *   - Explicitly rejects damaged JSON, checksum mismatches, unsupported schema versions, and
 *     summary-only CSV/JSON exports (including real B14 outputs) with zero active-store changes.
 *   - Stages SQLite restores into an isolated temp DB with PRAGMA foreign_keys=ON, PRAGMA integrity_check,
 *     PRAGMA foreign_key_check, and exact table-count parity BEFORE switching, and keeps a verified
 *     pre-restore rollback snapshot inside QUIZITE_DATA_DIR/backups/.
 */

const QUIZITE_BACKUP_FORMAT_TYPE = 'quizite-workspace-backup';
const QUIZITE_BACKUP_FORMAT_VERSION = '1';

/**
 * Canonical table order (strict FK parent -> child) and column allowlist for schema v1.
 *
 * @return array<string, array{columns: list<string>, intCols: list<string>, orderBy: string}>
 */
function quizite_backup_table_specs(): array
{
    return [
        'schema_meta' => [
            'columns' => ['meta_key', 'meta_value', 'updated_at'],
            'intCols' => [],
            'orderBy' => 'meta_key ASC',
        ],
        'banks' => [
            'columns' => ['id', 'slug', 'title', 'subject', 'description', 'is_archived', 'created_at', 'updated_at'],
            'intCols' => ['is_archived'],
            'orderBy' => 'id ASC',
        ],
        'questions' => [
            'columns' => ['id', 'bank_id', 'legacy_source_id', 'content_fingerprint', 'current_revision_id', 'status', 'provenance', 'created_at', 'updated_at'],
            'intCols' => ['legacy_source_id'],
            'orderBy' => 'id ASC',
        ],
        'question_revisions' => [
            'columns' => ['id', 'question_id', 'revision_number', 'parent_revision_id', 'state', 'topic', 'q_type', 'prompt', 'correct_answer', 'aliases_json', 'case_sensitive', 'rationale', 'content_hash', 'created_at'],
            'intCols' => ['revision_number', 'case_sensitive'],
            'orderBy' => 'question_id ASC, revision_number ASC, id ASC',
        ],
        'question_choices' => [
            'columns' => ['id', 'revision_id', 'ordinal', 'choice_text', 'is_correct'],
            'intCols' => ['ordinal', 'is_correct'],
            'orderBy' => 'revision_id ASC, ordinal ASC, id ASC',
        ],
        'reconciliation_conflicts' => [
            'columns' => ['id', 'source_a', 'source_a_key', 'source_b', 'source_b_key', 'conflict_type', 'details_json', 'status', 'created_at'],
            'intCols' => [],
            'orderBy' => 'id ASC',
        ],
        'v1_user_preferences' => [
            'columns' => ['profile_key', 'confirm_identification', 'exam_seconds_per_question', 'updated_at'],
            'intCols' => ['confirm_identification', 'exam_seconds_per_question'],
            'orderBy' => 'profile_key ASC',
        ],
        'attempts' => [
            'columns' => ['id', 'bank_id', 'mode', 'topic_filter', 'status', 'started_at', 'deadline_at', 'policy_json', 'source_attempt_id', 'created_at', 'updated_at'],
            'intCols' => [],
            'orderBy' => 'id ASC',
        ],
        'attempt_items' => [
            'columns' => ['id', 'attempt_id', 'ordinal', 'question_id', 'revision_id', 'is_flagged', 'available_points'],
            'intCols' => ['ordinal', 'is_flagged', 'available_points'],
            'orderBy' => 'attempt_id ASC, ordinal ASC, id ASC',
        ],
        'attempt_item_choices' => [
            'columns' => ['attempt_item_id', 'display_ordinal', 'choice_id'],
            'intCols' => ['display_ordinal'],
            'orderBy' => 'attempt_item_id ASC, display_ordinal ASC',
        ],
        'attempt_responses' => [
            'columns' => ['attempt_item_id', 'choice_id', 'typed_text', 'version', 'is_locked', 'saved_at'],
            'intCols' => ['version', 'is_locked'],
            'orderBy' => 'attempt_item_id ASC',
        ],
        'attempt_results' => [
            'columns' => ['attempt_id', 'closed_at', 'close_reason', 'correct_count', 'wrong_count', 'blank_count', 'score_points', 'total_points', 'seconds_elapsed', 'summary_json'],
            'intCols' => ['correct_count', 'wrong_count', 'blank_count', 'score_points', 'total_points', 'seconds_elapsed'],
            'orderBy' => 'attempt_id ASC',
        ],
        'operation_receipts' => [
            'columns' => ['operation_id', 'entity_type', 'entity_id', 'request_hash', 'outcome_json', 'created_at'],
            'intCols' => [],
            'orderBy' => 'operation_id ASC',
        ],
        'legacy_summaries' => [
            'columns' => ['id', 'source_name', 'source_record_key', 'mode', 'topic', 'score', 'total_items', 'seconds_elapsed', 'missed_json', 'recorded_at', 'imported_at'],
            'intCols' => ['score', 'total_items', 'seconds_elapsed'],
            'orderBy' => 'id ASC',
        ],
    ];
}

/**
 * Normalize a single table row to strict allowlisted columns and scalar types.
 *
 * @param array<string, mixed> $row
 * @param array{columns: list<string>, intCols: list<string>, orderBy: string} $spec
 * @return array<string, mixed>
 */
function quizite_backup_normalize_row(array $row, array $spec): array
{
    $clean = [];
    foreach ($spec['columns'] as $col) {
        if (!array_key_exists($col, $row) || $row[$col] === null) {
            $clean[$col] = null;
        } elseif (in_array($col, $spec['intCols'], true)) {
            $clean[$col] = (int) $row[$col];
        } else {
            $clean[$col] = (string) $row[$col];
        }
    }
    return $clean;
}

/**
 * Compute deterministic SHA-256 integrity hash over schemaVersion + tables payload.
 *
 * @param array<string, mixed> $tables
 */
function quizite_backup_compute_checksum(string $schemaVersion, array $tables): string
{
    $encoded = json_encode(
        [
            'schemaVersion' => $schemaVersion,
            'tables'        => $tables,
        ],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    return hash('sha256', (string) $encoded);
}

/**
 * Build human-readable summary counts from a normalized backup tables map.
 *
 * @param array<string, list<array<string, mixed>>> $tables
 * @return array<string, mixed>
 */
function quizite_backup_summarize_tables(array $tables): array
{
    $activeAttempts = 0;
    $closedAttempts = 0;
    $abandonedAttempts = 0;
    foreach ($tables['attempts'] ?? [] as $att) {
        $st = (string) ($att['status'] ?? '');
        if ($st === 'active') {
            $activeAttempts++;
        } elseif ($st === 'closed') {
            $closedAttempts++;
        } elseif ($st === 'abandoned') {
            $abandonedAttempts++;
        }
    }

    $openConflicts = 0;
    foreach ($tables['reconciliation_conflicts'] ?? [] as $c) {
        if ((string) ($c['status'] ?? 'open') === 'open') {
            $openConflicts++;
        }
    }

    $bankTitles = [];
    foreach ($tables['banks'] ?? [] as $b) {
        $bankTitles[] = (string) ($b['title'] ?? $b['id'] ?? 'Untitled Bank');
    }

    $prefs = null;
    foreach ($tables['v1_user_preferences'] ?? [] as $p) {
        if ((string) ($p['profile_key'] ?? '') === 'default') {
            $prefs = [
                'confirmIdentification'  => !empty($p['confirm_identification']),
                'examSecondsPerQuestion' => normalize_exam_seconds_per_question($p['exam_seconds_per_question'] ?? 60),
            ];
            break;
        }
    }

    return [
        'counts' => [
            'banks'                   => count($tables['banks'] ?? []),
            'questions'               => count($tables['questions'] ?? []),
            'questionRevisions'       => count($tables['question_revisions'] ?? []),
            'questionChoices'         => count($tables['question_choices'] ?? []),
            'attempts'                => count($tables['attempts'] ?? []),
            'activeAttempts'          => $activeAttempts,
            'closedAttempts'          => $closedAttempts,
            'abandonedAttempts'       => $abandonedAttempts,
            'attemptItems'            => count($tables['attempt_items'] ?? []),
            'attemptResponses'        => count($tables['attempt_responses'] ?? []),
            'closedResults'           => count($tables['attempt_results'] ?? []),
            'operationReceipts'       => count($tables['operation_receipts'] ?? []),
            'reconciliationConflicts' => count($tables['reconciliation_conflicts'] ?? []),
            'openConflicts'           => $openConflicts,
            'legacySummaries'         => count($tables['legacy_summaries'] ?? []),
            'preferences'             => count($tables['v1_user_preferences'] ?? []),
        ],
        'bankTitles'  => $bankTitles,
        'preferences' => $prefs,
    ];
}

/**
 * Export a full versioned JSON workspace backup without secrets, tokens, or host paths (B15/S19/T22).
 *
 * @return array<string, mixed>
 */
function quizite_export_workspace_backup(PDO $pdo): array
{
    $specs = quizite_backup_table_specs();
    $allowedMetaKeys = ['schema_version', 'storage_driver', 'backup_format_version', 'migration_version'];
    $tables = [];

    foreach ($specs as $tableName => $spec) {
        $colSql = implode(', ', $spec['columns']);
        $stmt = $pdo->query("SELECT {$colSql} FROM {$tableName} ORDER BY {$spec['orderBy']}");
        $rows = $stmt ? $stmt->fetchAll() : [];
        $normalized = [];

        foreach ($rows as $row) {
            if ($tableName === 'schema_meta' && !in_array((string) ($row['meta_key'] ?? ''), $allowedMetaKeys, true)) {
                continue;
            }
            $normalized[] = quizite_backup_normalize_row($row, $spec);
        }

        $tables[$tableName] = $normalized;
    }

    // Ensure effective workspace preferences are explicitly captured even before first manual toggle
    if (empty($tables['v1_user_preferences'])) {
        $effectivePrefs = load_preferences_with_fallback([
            'confirmIdentification'  => true,
            'examSecondsPerQuestion' => 60,
        ]);
        $tables['v1_user_preferences'][] = [
            'profile_key'               => 'default',
            'confirm_identification'    => !empty($effectivePrefs['confirmIdentification']) ? 1 : 0,
            'exam_seconds_per_question' => normalize_exam_seconds_per_question($effectivePrefs['examSecondsPerQuestion'] ?? 60),
            'updated_at'                => quizite_iso_from_ts(quizite_now_ts()),
        ];
    }

    $schemaVersion = QUIZITE_SCHEMA_VERSION;
    $checksum = quizite_backup_compute_checksum($schemaVersion, $tables);
    $summary = quizite_backup_summarize_tables($tables);

    return [
        'formatType'          => QUIZITE_BACKUP_FORMAT_TYPE,
        'formatVersion'       => QUIZITE_BACKUP_FORMAT_VERSION,
        'schemaVersion'       => $schemaVersion,
        'restorableBackup'    => true,
        'containsCredentials' => false,
        'exportedAt'          => quizite_iso_from_ts(quizite_now_ts()),
        'integrityAlgorithm'  => 'sha256',
        'integritySha256'     => $checksum,
        'counts'              => $summary['counts'],
        'tables'              => $tables,
    ];
}

/**
 * Insert all normalized backup tables into a clean initialized PDO target inside a write transaction.
 *
 * @param array<string, list<array<string, mixed>>> $tables
 * @return array<string, int> Inserted row counts per table
 */
function quizite_backup_populate_pdo(PDO $targetPdo, array $tables): array
{
    $specs = quizite_backup_table_specs();
    $insertedCounts = [];

    quizite_with_write_tx($targetPdo, static function (PDO $tx) use ($specs, $tables, &$insertedCounts): void {
        foreach ($specs as $tableName => $spec) {
            $rows = $tables[$tableName] ?? [];
            $insertedCounts[$tableName] = 0;

            if ($tableName === 'schema_meta') {
                $tx->exec('DELETE FROM schema_meta');
            }

            if (empty($rows)) {
                continue;
            }

            $cols = $spec['columns'];
            $colSql = implode(', ', $cols);
            $placeholders = implode(', ', array_map(static fn (string $c): string => ':' . $c, $cols));
            $stmt = $tx->prepare("INSERT INTO {$tableName} ({$colSql}) VALUES ({$placeholders})");

            foreach ($rows as $rawRow) {
                $norm = quizite_backup_normalize_row($rawRow, $spec);
                $params = [];
                foreach ($cols as $c) {
                    $params[':' . $c] = $norm[$c];
                }
                $stmt->execute($params);
                $insertedCounts[$tableName]++;
            }
        }
    });

    return $insertedCounts;
}

/**
 * Verify a populated SQLite or MySQL target matches expected row counts and passes DB integrity checks.
 *
 * @param array<string, list<array<string, mixed>>> $tables
 * @return array{ok:bool,error?:string,tableCounts:array<string,int>}
 */
function quizite_backup_verify_target(PDO $targetPdo, array $tables): array
{
    $driver = (string) $targetPdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $integrity = (string) $targetPdo->query('PRAGMA integrity_check')->fetchColumn();
        if ($integrity !== 'ok') {
            return ['ok' => false, 'error' => "Staged SQLite integrity check failed ({$integrity}).", 'tableCounts' => []];
        }
        $fkErrors = $targetPdo->query('PRAGMA foreign_key_check')->fetchAll();
        if (!empty($fkErrors)) {
            return ['ok' => false, 'error' => 'Backup failed relational integrity (foreign key) verification.', 'tableCounts' => []];
        }
    }

    $specs = quizite_backup_table_specs();
    $actualCounts = [];
    foreach ($specs as $tableName => $_spec) {
        $expected = count($tables[$tableName] ?? []);
        $actual = (int) $targetPdo->query("SELECT COUNT(*) FROM {$tableName}")->fetchColumn();
        $actualCounts[$tableName] = $actual;
        if ($actual !== $expected) {
            return [
                'ok'          => false,
                'error'       => "Row-count verification mismatch on {$tableName} (expected {$expected}, verified {$actual}).",
                'tableCounts' => $actualCounts,
            ];
        }
    }

    return ['ok' => true, 'tableCounts' => $actualCounts];
}

/**
 * Validate and preview a raw backup payload WITHOUT mutating any file or database on disk (B15/T22/T23).
 *
 * @return array<string, mixed>
 */
function quizite_validate_and_preview_backup(string $rawInput, string $filename = ''): array
{
    $trimmed = ltrim($rawInput, "\xEF\xBB\xBF");
    $trimmed = trim($trimmed);

    if ($trimmed === '') {
        return [
            'ok'         => false,
            'httpStatus' => 422,
            'code'       => 'EMPTY_BACKUP',
            'error'      => 'No backup file content was provided. Active workspace data was not modified.',
        ];
    }

    // Detect CSV summary exports (real B14 outputs or synthetic CSV summaries)
    $firstLine = strtok($trimmed, "\r\n");
    $looksLikeCsvSummary = is_string($firstLine) && (
        stripos($firstLine, 'exportType,restorableBackup') === 0
        || (stripos($trimmed, '"quizite-summary"') !== false && str_starts_with(strtolower($firstLine), 'exporttype'))
        || (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'csv' && str_contains($firstLine, ','))
    );

    if ($looksLikeCsvSummary) {
        return [
            'ok'         => false,
            'httpStatus' => 422,
            'code'       => 'SUMMARY_EXPORT_NOT_RESTORABLE',
            'error'      => 'This file is a CSV summary export, not a restorable workspace backup. Summary exports are read-only reports and cannot restore Quizite data. Active workspace data was not modified.',
        ];
    }

    $decoded = json_decode($trimmed, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        return [
            'ok'         => false,
            'httpStatus' => 422,
            'code'       => 'DAMAGED_BACKUP',
            'error'      => 'Backup file is damaged or not valid JSON (' . json_last_error_msg() . '). Active workspace data was not modified.',
        ];
    }

    // Explicitly reject summary-only JSON exports (real B14 outputs or synthetic summary exports)
    if (
        (($decoded['exportType'] ?? '') === 'quizite-summary')
        || (($decoded['schemaType'] ?? '') === 'summary-only')
        || (array_key_exists('restorableBackup', $decoded) && $decoded['restorableBackup'] === false)
    ) {
        return [
            'ok'         => false,
            'httpStatus' => 422,
            'code'       => 'SUMMARY_EXPORT_NOT_RESTORABLE',
            'error'      => 'This file is a labeled summary-only export (restorableBackup: false), not a workspace backup. Summary exports cannot be restored; active workspace data was not modified.',
        ];
    }

    if (($decoded['formatType'] ?? '') !== QUIZITE_BACKUP_FORMAT_TYPE || empty($decoded['restorableBackup'])) {
        return [
            'ok'         => false,
            'httpStatus' => 422,
            'code'       => 'INVALID_BACKUP_FORMAT',
            'error'      => 'Unrecognized file format. Expected a versioned Quizite workspace backup (quizite-workspace-backup). Active workspace data was not modified.',
        ];
    }

    $schemaVersion = (string) ($decoded['schemaVersion'] ?? '');
    $formatVersion = (string) ($decoded['formatVersion'] ?? '');
    if ($schemaVersion !== QUIZITE_SCHEMA_VERSION || $formatVersion !== QUIZITE_BACKUP_FORMAT_VERSION) {
        $label = $schemaVersion !== '' ? $schemaVersion : 'missing';
        return [
            'ok'         => false,
            'httpStatus' => 422,
            'code'       => 'UNSUPPORTED_SCHEMA_VERSION',
            'error'      => "Unsupported backup schema version '{$label}' (format '{$formatVersion}'). This version of Quizite supports schema version " . QUIZITE_SCHEMA_VERSION . " only. Active workspace data was not modified.",
        ];
    }

    if (!isset($decoded['tables']) || !is_array($decoded['tables'])) {
        return [
            'ok'         => false,
            'httpStatus' => 422,
            'code'       => 'DAMAGED_BACKUP',
            'error'      => 'Backup payload is missing required workspace tables. Active workspace data was not modified.',
        ];
    }

    // Verify integrity checksum BEFORE trusting row contents
    $expectedHash = is_string($decoded['integritySha256'] ?? null) ? trim($decoded['integritySha256']) : '';
    $computedHash = quizite_backup_compute_checksum($schemaVersion, $decoded['tables']);
    if ($expectedHash === '' || !hash_equals($computedHash, $expectedHash)) {
        return [
            'ok'         => false,
            'httpStatus' => 422,
            'code'       => 'INTEGRITY_MISMATCH',
            'error'      => 'Backup integrity checksum verification failed (file appears damaged or altered). Active workspace data was not modified.',
        ];
    }

    // Validate all required tables exist as arrays and contain row objects
    $specs = quizite_backup_table_specs();
    $normalizedTables = [];
    foreach ($specs as $tableName => $spec) {
        if (!array_key_exists($tableName, $decoded['tables']) || !is_array($decoded['tables'][$tableName])) {
            return [
                'ok'         => false,
                'httpStatus' => 422,
                'code'       => 'DAMAGED_BACKUP',
                'error'      => "Backup payload is missing table '{$tableName}'. Active workspace data was not modified.",
            ];
        }
        $cleanRows = [];
        foreach ($decoded['tables'][$tableName] as $row) {
            if (!is_array($row)) {
                return [
                    'ok'         => false,
                    'httpStatus' => 422,
                    'code'       => 'DAMAGED_BACKUP',
                    'error'      => "Backup table '{$tableName}' contains a malformed row entry. Active workspace data was not modified.",
                ];
            }
            $cleanRows[] = quizite_backup_normalize_row($row, $spec);
        }
        $normalizedTables[$tableName] = $cleanRows;
    }

    // Dry-run relational & constraint verification inside an in-memory SQLite DB (0 disk touches!)
    if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        try {
            $memPdo = new PDO('sqlite::memory:', null, null, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            quizite_apply_schema_v1($memPdo);
            quizite_backup_populate_pdo($memPdo, $normalizedTables);
            $check = quizite_backup_verify_target($memPdo, $normalizedTables);
            $memPdo = null;

            if (empty($check['ok'])) {
                return [
                    'ok'         => false,
                    'httpStatus' => 422,
                    'code'       => 'DAMAGED_BACKUP',
                    'error'      => ($check['error'] ?? 'Backup failed integrity validation.') . ' Active workspace data was not modified.',
                ];
            }
        } catch (Throwable $e) {
            return [
                'ok'         => false,
                'httpStatus' => 422,
                'code'       => 'DAMAGED_BACKUP',
                'error'      => 'Backup data failed schema/constraint verification and cannot be restored. Active workspace data was not modified.',
            ];
        }
    }

    $summary = quizite_backup_summarize_tables($normalizedTables);

    return [
        'ok'      => true,
        'valid'   => true,
        'preview' => [
            'formatType'          => QUIZITE_BACKUP_FORMAT_TYPE,
            'formatVersion'       => $formatVersion,
            'schemaVersion'       => $schemaVersion,
            'restorableBackup'    => true,
            'containsCredentials' => false,
            'exportedAt'          => (string) ($decoded['exportedAt'] ?? ''),
            'integritySha256'     => $expectedHash,
            'counts'              => $summary['counts'],
            'bankTitles'          => $summary['bankTitles'],
            'preferences'         => $summary['preferences'],
        ],
        '_tables' => $normalizedTables,
    ];
}

/**
 * Safely restore a validated versioned workspace backup using staged verification before switch (B15/T22/T23/T19).
 *
 * @return array<string, mixed>
 */
function quizite_restore_workspace_backup(string $rawInput, string $filename = ''): array
{
    $validation = quizite_validate_and_preview_backup($rawInput, $filename);
    if (empty($validation['ok'])) {
        return $validation;
    }

    $normalizedTables = $validation['_tables'];
    $preview = $validation['preview'];
    $driver = quizite_get_storage_driver();

    if ($driver === 'none') {
        return [
            'ok'         => false,
            'httpStatus' => 500,
            'code'       => 'STORAGE_UNAVAILABLE',
            'error'      => 'Versioned local storage driver is disabled or unavailable.',
        ];
    }

    if ($driver === 'sqlite') {
        $targetPath = quizite_get_sqlite_path();
        $dataDir = dirname($targetPath);
        if (!is_dir($dataDir) && !mkdir($dataDir, 0775, true) && !is_dir($dataDir)) {
            return [
                'ok'         => false,
                'httpStatus' => 500,
                'code'       => 'DATA_DIR_UNWRITABLE',
                'error'      => 'Unable to access private workspace data directory for restore.',
            ];
        }

        $stagingDir = $dataDir . '/.restore_staging';
        if (!is_dir($stagingDir) && !mkdir($stagingDir, 0775, true) && !is_dir($stagingDir)) {
            return [
                'ok'         => false,
                'httpStatus' => 500,
                'code'       => 'STAGING_DIR_FAILED',
                'error'      => 'Unable to create isolated restore staging directory.',
            ];
        }

        $stagingPath = $stagingDir . '/stage-' . bin2hex(random_bytes(6)) . '.sqlite';
        $cleanupStaging = static function (string $path): void {
            foreach ([$path, $path . '-wal', $path . '-shm'] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
        };

        // 1. Stage into a brand-new isolated SQLite file and verify integrity BEFORE touching active DB
        try {
            $stagePdo = new PDO('sqlite:' . $stagingPath, null, null, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            $stagePdo->exec('PRAGMA journal_mode = WAL');
            $stagePdo->exec('PRAGMA synchronous = NORMAL');
            $stagePdo->exec('PRAGMA foreign_keys = ON');
            quizite_apply_schema_v1($stagePdo);
            quizite_backup_populate_pdo($stagePdo, $normalizedTables);

            $verify = quizite_backup_verify_target($stagePdo, $normalizedTables);
            if (empty($verify['ok'])) {
                $stagePdo = null;
                $cleanupStaging($stagingPath);
                return [
                    'ok'         => false,
                    'httpStatus' => 500,
                    'code'       => 'STAGED_VERIFICATION_FAILED',
                    'error'      => ($verify['error'] ?? 'Staged restore verification failed.') . ' Active workspace was not modified.',
                ];
            }

            // Flush WAL into main file cleanly before closing so the staged file is self-contained
            $stagePdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            $stagePdo->exec('PRAGMA journal_mode = DELETE');
            $stagePdo = null;
        } catch (Throwable $e) {
            $stagePdo = null;
            $cleanupStaging($stagingPath);
            return [
                'ok'         => false,
                'httpStatus' => 500,
                'code'       => 'STAGING_FAILED',
                'error'      => 'Failed while staging backup into isolated storage. Active workspace was not modified.',
            ];
        }

        // 2. Test-only simulated failure strictly BEFORE switching (proves T23 zero active-data mutation)
        if (quizite_is_test_hook_enabled('restore_pre_switch_fail')) {
            $cleanupStaging($stagingPath);
            return [
                'ok'         => false,
                'httpStatus' => 500,
                'code'       => 'RESTORE_PRE_SWITCH_FAILED',
                'error'      => 'Restore interrupted before switching to staged copy. Active workspace data remains untouched.',
            ];
        }

        // 3. Create verified pre-restore safety snapshot if an existing active DB is present
        $preRestoreBackupName = null;
        if (is_file($targetPath)) {
            try {
                $existingPdo = quizite_open_store_pdo(false);
                if ($existingPdo instanceof PDO) {
                    $snapName = 'pre-restore-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sqlite';
                    $snapPath = $dataDir . '/backups/' . $snapName;
                    $snapRes = quizite_create_sqlite_backup($existingPdo, $snapPath);
                    $existingPdo = null;
                    if (!empty($snapRes['ok'])) {
                        $preRestoreBackupName = $snapName;
                    }
                }
            } catch (Throwable $e) {
                $existingPdo = null;
                $cleanupStaging($stagingPath);
                return [
                    'ok'         => false,
                    'httpStatus' => 500,
                    'code'       => 'PRE_RESTORE_SNAPSHOT_FAILED',
                    'error'      => 'Could not create safety snapshot of existing workspace before restore. Active workspace was not modified.',
                ];
            }
        }

        // Release any lingering SQLite file locks (important on Windows XAMPP)
        gc_collect_cycles();

        // 4. Atomic switch with rollback if rename fails
        $prevPath = $targetPath . '.prev-' . bin2hex(random_bytes(4));
        $hadExisting = is_file($targetPath);
        if ($hadExisting) {
            if (!@rename($targetPath, $prevPath)) {
                $cleanupStaging($stagingPath);
                return [
                    'ok'         => false,
                    'httpStatus' => 500,
                    'code'       => 'SWAP_FAILED',
                    'error'      => 'Could not replace active database file (file may be locked). Active workspace was not modified.',
                ];
            }
            foreach ([$targetPath . '-wal', $targetPath . '-shm'] as $sidecar) {
                if (is_file($sidecar)) {
                    @unlink($sidecar);
                }
            }
        }

        if (!@rename($stagingPath, $targetPath)) {
            if ($hadExisting && is_file($prevPath)) {
                @rename($prevPath, $targetPath);
            }
            $cleanupStaging($stagingPath);
            return [
                'ok'         => false,
                'httpStatus' => 500,
                'code'       => 'SWAP_FAILED',
                'error'      => 'Failed to promote staged restore file. Previous workspace was preserved.',
            ];
        }

        if ($hadExisting && is_file($prevPath)) {
            @unlink($prevPath);
        }
        $cleanupStaging($stagingPath);

        // 5. Reopen active store, verify integrity, and sync session + preference mirror
        $newPdo = quizite_open_store_pdo(true);
        if (!$newPdo) {
            return [
                'ok'         => false,
                'httpStatus' => 500,
                'code'       => 'REOPEN_FAILED',
                'error'      => 'Restored workspace could not be reopened cleanly.',
            ];
        }

        $postCheck = quizite_backup_verify_target($newPdo, $normalizedTables);
        if (empty($postCheck['ok'])) {
            return [
                'ok'         => false,
                'httpStatus' => 500,
                'code'       => 'POST_RESTORE_VERIFY_FAILED',
                'error'      => $postCheck['error'] ?? 'Post-restore verification failed.',
            ];
        }

        $restoredPrefs = quizite_load_v1_preferences($newPdo);
        if (is_array($restoredPrefs)) {
            $_SESSION['sp301']['preferences'] = $restoredPrefs;
            write_json_store('preferences.json', $restoredPrefs);
        }
        $_SESSION['sp301']['activeAttemptId'] = null;
        $resumableId = function_exists('quizite_find_resumable_attempt_id')
            ? quizite_find_resumable_attempt_id($newPdo, null)
            : null;

        return [
            'ok'                      => true,
            'restored'                => true,
            'driver'                  => 'sqlite',
            'preRestoreBackupCreated' => ($preRestoreBackupName !== null),
            'preRestoreBackupFile'    => $preRestoreBackupName,
            'activeAttemptId'         => $resumableId,
            'preview'                 => $preview,
        ];
    }

    // MySQL / MariaDB atomic transactional restore (dual-driver compatibility)
    $pdo = quizite_open_store_pdo(true);
    if (!$pdo) {
        return [
            'ok'         => false,
            'httpStatus' => 500,
            'code'       => 'STORAGE_UNAVAILABLE',
            'error'      => 'Unable to connect to MySQL/MariaDB store for restore.',
        ];
    }

    $specs = quizite_backup_table_specs();
    $reverseTables = array_reverse(array_keys($specs));

    $pdo->beginTransaction();
    try {
        foreach ($reverseTables as $tableName) {
            $pdo->exec("DELETE FROM {$tableName}");
        }

        foreach ($specs as $tableName => $spec) {
            $rows = $normalizedTables[$tableName] ?? [];
            if (empty($rows)) {
                continue;
            }
            $cols = $spec['columns'];
            $colSql = implode(', ', $cols);
            $placeholders = implode(', ', array_map(static fn (string $c): string => ':' . $c, $cols));
            $stmt = $pdo->prepare("INSERT INTO {$tableName} ({$colSql}) VALUES ({$placeholders})");
            foreach ($rows as $rawRow) {
                $norm = quizite_backup_normalize_row($rawRow, $spec);
                $params = [];
                foreach ($cols as $c) {
                    $params[':' . $c] = $norm[$c];
                }
                $stmt->execute($params);
            }
        }

        $verify = quizite_backup_verify_target($pdo, $normalizedTables);
        if (empty($verify['ok'])) {
            throw new RuntimeException($verify['error'] ?? 'MySQL restore verification failed.');
        }

        if (quizite_is_test_hook_enabled('restore_pre_switch_fail')) {
            throw new RuntimeException('Restore interrupted before committing staged changes. Active workspace data remains untouched.');
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return [
            'ok'         => false,
            'httpStatus' => 500,
            'code'       => 'RESTORE_PRE_SWITCH_FAILED',
            'error'      => $e->getMessage(),
        ];
    }

    $restoredPrefs = quizite_load_v1_preferences($pdo);
    if (is_array($restoredPrefs)) {
        $_SESSION['sp301']['preferences'] = $restoredPrefs;
    }
    $_SESSION['sp301']['activeAttemptId'] = null;
    $resumableId = function_exists('quizite_find_resumable_attempt_id')
        ? quizite_find_resumable_attempt_id($pdo, null)
        : null;

    return [
        'ok'                      => true,
        'restored'                => true,
        'driver'                  => 'mysql',
        'preRestoreBackupCreated' => false,
        'preRestoreBackupFile'    => null,
        'activeAttemptId'         => $resumableId,
        'preview'                 => $preview,
    ];
}

/**
 * Return safe read-only workspace status, reconciliation conflicts, and imported legacy summaries (B15/B17).
 *
 * @return array<string, mixed>
 */
function quizite_get_workspace_data_status(PDO $pdo): array
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $counts = [
        'banks'                   => (int) $pdo->query('SELECT COUNT(*) FROM banks')->fetchColumn(),
        'questions'               => (int) $pdo->query('SELECT COUNT(*) FROM questions')->fetchColumn(),
        'questionRevisions'       => (int) $pdo->query('SELECT COUNT(*) FROM question_revisions')->fetchColumn(),
        'activeAttempts'          => (int) $pdo->query("SELECT COUNT(*) FROM attempts WHERE status = 'active'")->fetchColumn(),
        'closedResults'           => (int) $pdo->query('SELECT COUNT(*) FROM attempt_results')->fetchColumn(),
        'reconciliationConflicts' => (int) $pdo->query('SELECT COUNT(*) FROM reconciliation_conflicts')->fetchColumn(),
        'openConflicts'           => (int) $pdo->query("SELECT COUNT(*) FROM reconciliation_conflicts WHERE status = 'open'")->fetchColumn(),
        'legacySummaries'         => (int) $pdo->query('SELECT COUNT(*) FROM legacy_summaries')->fetchColumn(),
    ];

    $conflicts = [];
    $cStmt = $pdo->query(
        'SELECT id, source_a, source_a_key, source_b, source_b_key, conflict_type, details_json, status, created_at
         FROM reconciliation_conflicts
         ORDER BY created_at DESC, id ASC'
    );
    foreach (($cStmt ? $cStmt->fetchAll() : []) as $row) {
        $details = json_decode((string) ($row['details_json'] ?? '{}'), true);
        $conflicts[] = [
            'id'           => (string) $row['id'],
            'sourceA'      => (string) $row['source_a'],
            'sourceAKey'   => (string) $row['source_a_key'],
            'sourceB'      => (string) $row['source_b'],
            'sourceBKey'   => (string) $row['source_b_key'],
            'conflictType' => (string) $row['conflict_type'],
            'status'       => (string) $row['status'],
            'details'      => is_array($details) ? $details : [],
            'createdAt'    => (string) $row['created_at'],
        ];
    }

    $legacySummaries = [];
    $lStmt = $pdo->query(
        'SELECT id, source_name, source_record_key, mode, topic, score, total_items, seconds_elapsed, missed_json, recorded_at, imported_at
         FROM legacy_summaries
         ORDER BY COALESCE(recorded_at, imported_at) DESC, id ASC'
    );
    foreach (($lStmt ? $lStmt->fetchAll() : []) as $row) {
        $missed = json_decode((string) ($row['missed_json'] ?? '[]'), true);
        $total = (int) $row['total_items'];
        $score = (int) $row['score'];
        $legacySummaries[] = [
            'id'                   => (string) $row['id'],
            'sourceName'           => (string) $row['source_name'],
            'sourceRecordKey'      => (string) $row['source_record_key'],
            'mode'                 => (string) $row['mode'],
            'topic'                => (string) $row['topic'],
            'score'                => $score,
            'total'                => $total,
            'accuracy'             => $total > 0 ? (int) round(($score / $total) * 100) : 0,
            'secondsElapsed'       => (int) $row['seconds_elapsed'],
            'missedCount'          => is_array($missed) ? count($missed) : 0,
            'recordedAt'           => $row['recorded_at'] !== null ? (string) $row['recorded_at'] : null,
            'importedAt'           => (string) $row['imported_at'],
            'itemAnswersUnknown'   => true,
            'itemAnswersNote'      => 'Imported legacy summary only; individual item responses were not recorded in the source and remain unknown.',
        ];
    }

    return [
        'ok'              => true,
        'schemaVersion'   => QUIZITE_SCHEMA_VERSION,
        'storageDriver'   => $driver,
        'counts'          => $counts,
        'conflicts'       => $conflicts,
        'legacySummaries' => $legacySummaries,
    ];
}
