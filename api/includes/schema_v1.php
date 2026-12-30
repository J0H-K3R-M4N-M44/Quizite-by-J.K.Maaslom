<?php
declare(strict_types=1);

/**
 * Quizite logical schema v1 (compatible with PDO SQLite 3 and MariaDB 10.4+ / MySQL 8 InnoDB).
 * Preserves stable question identities, immutable revisions, choice identities, optimistic
 * response versions, operation receipts, reconciliation conflicts, and legacy summaries.
 */

const QUIZITE_SCHEMA_VERSION = '1';

/**
 * Return ordered DDL statements for the given PDO driver ('sqlite' or 'mysql').
 *
 * @return list<string>
 */
function quizite_schema_v1_statements(string $driver): array
{
    $isMysql = ($driver === 'mysql');
    $engine = $isMysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    $statements = [
        "CREATE TABLE IF NOT EXISTS schema_meta (
            meta_key VARCHAR(64) NOT NULL PRIMARY KEY,
            meta_value VARCHAR(255) NOT NULL,
            updated_at VARCHAR(32) NOT NULL
        ){$engine}",

        "CREATE TABLE IF NOT EXISTS banks (
            id VARCHAR(64) NOT NULL PRIMARY KEY,
            slug VARCHAR(100) NOT NULL UNIQUE,
            title VARCHAR(191) NOT NULL,
            subject VARCHAR(120) NULL,
            description TEXT NOT NULL,
            is_archived INT NOT NULL DEFAULT 0,
            created_at VARCHAR(32) NOT NULL,
            updated_at VARCHAR(32) NOT NULL
        ){$engine}",

        "CREATE TABLE IF NOT EXISTS questions (
            id VARCHAR(64) NOT NULL PRIMARY KEY,
            bank_id VARCHAR(64) NOT NULL,
            legacy_source_id INT NULL,
            content_fingerprint VARCHAR(64) NOT NULL,
            current_revision_id VARCHAR(80) NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'draft',
            provenance VARCHAR(191) NOT NULL DEFAULT 'manual',
            created_at VARCHAR(32) NOT NULL,
            updated_at VARCHAR(32) NOT NULL,
            UNIQUE (bank_id, content_fingerprint),
            FOREIGN KEY (bank_id) REFERENCES banks(id) ON DELETE CASCADE
        ){$engine}",

        "CREATE TABLE IF NOT EXISTS question_revisions (
            id VARCHAR(80) NOT NULL PRIMARY KEY,
            question_id VARCHAR(64) NOT NULL,
            revision_number INT NOT NULL,
            parent_revision_id VARCHAR(80) NULL,
            state VARCHAR(24) NOT NULL DEFAULT 'draft',
            topic VARCHAR(120) NOT NULL,
            q_type VARCHAR(24) NOT NULL,
            prompt TEXT NOT NULL,
            correct_answer VARCHAR(255) NULL,
            aliases_json TEXT NULL,
            case_sensitive INT NOT NULL DEFAULT 0,
            rationale TEXT NOT NULL,
            content_hash VARCHAR(64) NOT NULL,
            created_at VARCHAR(32) NOT NULL,
            UNIQUE (question_id, revision_number),
            FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE
        ){$engine}",

        "CREATE TABLE IF NOT EXISTS question_choices (
            id VARCHAR(96) NOT NULL PRIMARY KEY,
            revision_id VARCHAR(80) NOT NULL,
            ordinal INT NOT NULL,
            choice_text TEXT NOT NULL,
            is_correct INT NOT NULL DEFAULT 0,
            UNIQUE (revision_id, ordinal),
            FOREIGN KEY (revision_id) REFERENCES question_revisions(id) ON DELETE CASCADE
        ){$engine}",

        "CREATE TABLE IF NOT EXISTS reconciliation_conflicts (
            id VARCHAR(96) NOT NULL PRIMARY KEY,
            source_a VARCHAR(120) NOT NULL,
            source_a_key VARCHAR(64) NOT NULL,
            source_b VARCHAR(120) NOT NULL,
            source_b_key VARCHAR(64) NOT NULL,
            conflict_type VARCHAR(48) NOT NULL,
            details_json TEXT NOT NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'open',
            created_at VARCHAR(32) NOT NULL
        ){$engine}",

        "CREATE TABLE IF NOT EXISTS v1_user_preferences (
            profile_key VARCHAR(64) NOT NULL PRIMARY KEY,
            confirm_identification INT NOT NULL DEFAULT 1,
            exam_seconds_per_question INT NOT NULL DEFAULT 60,
            updated_at VARCHAR(32) NOT NULL
        ){$engine}",

        "CREATE TABLE IF NOT EXISTS attempts (
            id VARCHAR(64) NOT NULL PRIMARY KEY,
            bank_id VARCHAR(64) NOT NULL,
            mode VARCHAR(24) NOT NULL,
            topic_filter VARCHAR(120) NOT NULL DEFAULT 'all',
            status VARCHAR(24) NOT NULL DEFAULT 'active',
            started_at VARCHAR(32) NOT NULL,
            deadline_at VARCHAR(32) NULL,
            policy_json TEXT NOT NULL,
            source_attempt_id VARCHAR(64) NULL,
            created_at VARCHAR(32) NOT NULL,
            updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY (bank_id) REFERENCES banks(id)
        ){$engine}",

        "CREATE TABLE IF NOT EXISTS attempt_items (
            id VARCHAR(80) NOT NULL PRIMARY KEY,
            attempt_id VARCHAR(64) NOT NULL,
            ordinal INT NOT NULL,
            question_id VARCHAR(64) NOT NULL,
            revision_id VARCHAR(80) NOT NULL,
            is_flagged INT NOT NULL DEFAULT 0,
            available_points INT NOT NULL DEFAULT 1,
            UNIQUE (attempt_id, ordinal),
            FOREIGN KEY (attempt_id) REFERENCES attempts(id) ON DELETE CASCADE,
            FOREIGN KEY (question_id) REFERENCES questions(id),
            FOREIGN KEY (revision_id) REFERENCES question_revisions(id)
        ){$engine}",

        "CREATE TABLE IF NOT EXISTS attempt_item_choices (
            attempt_item_id VARCHAR(80) NOT NULL,
            display_ordinal INT NOT NULL,
            choice_id VARCHAR(96) NOT NULL,
            PRIMARY KEY (attempt_item_id, display_ordinal),
            UNIQUE (attempt_item_id, choice_id),
            FOREIGN KEY (attempt_item_id) REFERENCES attempt_items(id) ON DELETE CASCADE,
            FOREIGN KEY (choice_id) REFERENCES question_choices(id)
        ){$engine}",

        "CREATE TABLE IF NOT EXISTS attempt_responses (
            attempt_item_id VARCHAR(80) NOT NULL PRIMARY KEY,
            choice_id VARCHAR(96) NULL,
            typed_text TEXT NULL,
            version INT NOT NULL DEFAULT 1,
            is_locked INT NOT NULL DEFAULT 0,
            saved_at VARCHAR(32) NOT NULL,
            FOREIGN KEY (attempt_item_id) REFERENCES attempt_items(id) ON DELETE CASCADE
        ){$engine}",

        "CREATE TABLE IF NOT EXISTS attempt_results (
            attempt_id VARCHAR(64) NOT NULL PRIMARY KEY,
            closed_at VARCHAR(32) NOT NULL,
            close_reason VARCHAR(32) NOT NULL,
            correct_count INT NOT NULL DEFAULT 0,
            wrong_count INT NOT NULL DEFAULT 0,
            blank_count INT NOT NULL DEFAULT 0,
            score_points INT NOT NULL DEFAULT 0,
            total_points INT NOT NULL DEFAULT 0,
            seconds_elapsed INT NOT NULL DEFAULT 0,
            summary_json TEXT NOT NULL,
            FOREIGN KEY (attempt_id) REFERENCES attempts(id) ON DELETE CASCADE
        ){$engine}",

        "CREATE TABLE IF NOT EXISTS operation_receipts (
            operation_id VARCHAR(96) NOT NULL PRIMARY KEY,
            entity_type VARCHAR(32) NOT NULL,
            entity_id VARCHAR(80) NOT NULL,
            request_hash VARCHAR(64) NOT NULL,
            outcome_json TEXT NOT NULL,
            created_at VARCHAR(32) NOT NULL
        ){$engine}",

        "CREATE TABLE IF NOT EXISTS legacy_summaries (
            id VARCHAR(80) NOT NULL PRIMARY KEY,
            source_name VARCHAR(120) NOT NULL,
            source_record_key VARCHAR(96) NOT NULL,
            mode VARCHAR(24) NOT NULL,
            topic VARCHAR(120) NOT NULL,
            score INT NOT NULL DEFAULT 0,
            total_items INT NOT NULL DEFAULT 0,
            seconds_elapsed INT NOT NULL DEFAULT 0,
            missed_json TEXT NOT NULL,
            recorded_at VARCHAR(32) NULL,
            imported_at VARCHAR(32) NOT NULL,
            UNIQUE (source_name, source_record_key)
        ){$engine}",
    ];

    $indexes = [
        'idx_questions_bank_status'      => ['questions', 'bank_id, status'],
        'idx_questions_legacy_id'        => ['questions', 'bank_id, legacy_source_id'],
        'idx_revisions_question_state'   => ['question_revisions', 'question_id, state'],
        'idx_revisions_topic_type'       => ['question_revisions', 'topic, q_type'],
        'idx_choices_revision'           => ['question_choices', 'revision_id'],
        'idx_attempts_bank_status'       => ['attempts', 'bank_id, status'],
        'idx_attempt_items_attempt'      => ['attempt_items', 'attempt_id, ordinal'],
        'idx_results_closed_at'          => ['attempt_results', 'closed_at'],
        'idx_receipts_entity'            => ['operation_receipts', 'entity_type, entity_id'],
    ];

    foreach ($indexes as $indexName => [$table, $cols]) {
        if ($isMysql) {
            // MariaDB 10.1.4+ supports CREATE INDEX IF NOT EXISTS; MySQL 8 callers ignore duplicate error in applier.
            $statements[] = "CREATE INDEX {$indexName} ON {$table} ({$cols})";
        } else {
            $statements[] = "CREATE INDEX IF NOT EXISTS {$indexName} ON {$table} ({$cols})";
        }
    }

    return $statements;
}

/**
 * Apply schema v1 idempotently onto an existing PDO connection.
 */
function quizite_apply_schema_v1(PDO $pdo): void
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $pdo->exec('PRAGMA foreign_keys = ON');
    }

    foreach (quizite_schema_v1_statements($driver) as $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            // Ignore duplicate index errors on MySQL/MariaDB when re-applying idempotently (SQLSTATE 42000 / code 1061)
            $errCode = (string) ($e->errorInfo[1] ?? '');
            if ($driver === 'mysql' && str_starts_with($sql, 'CREATE INDEX') && $errCode === '1061') {
                continue;
            }
            throw $e;
        }
    }

    $existingMeta = [];
    $metaStmt = $pdo->query('SELECT meta_key, meta_value FROM schema_meta');
    if ($metaStmt) {
        foreach ($metaStmt->fetchAll() as $mRow) {
            $existingMeta[(string) $mRow['meta_key']] = (string) $mRow['meta_value'];
        }
    }

    $desiredMeta = [
        'schema_version' => QUIZITE_SCHEMA_VERSION,
        'storage_driver' => $driver,
    ];

    $needsUpdate = false;
    foreach ($desiredMeta as $k => $v) {
        if (($existingMeta[$k] ?? null) !== $v) {
            $needsUpdate = true;
            break;
        }
    }

    if (!$needsUpdate) {
        return;
    }

    $now = gmdate('c');
    if ($driver === 'mysql') {
        $stmt = $pdo->prepare(
            'INSERT INTO schema_meta (meta_key, meta_value, updated_at)
             VALUES (:k, :v, :u)
             ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value), updated_at = VALUES(updated_at)'
        );
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO schema_meta (meta_key, meta_value, updated_at)
             VALUES (:k, :v, :u)
             ON CONFLICT(meta_key) DO UPDATE SET meta_value = excluded.meta_value, updated_at = excluded.updated_at'
        );
    }

    foreach ($desiredMeta as $k => $v) {
        if (($existingMeta[$k] ?? null) !== $v) {
            $stmt->execute([':k' => $k, ':v' => $v, ':u' => $now]);
        }
    }
}
