<?php
declare(strict_types=1);

/**
 * Check whether MySQL/MariaDB backup persistence is enabled via environment configuration.
 * Set QUIZITE_DB_ENABLED=0 (or false) for isolated test runs or file-only hosts.
 */
function is_mysql_storage_enabled(): bool
{
    $flag = getenv('QUIZITE_DB_ENABLED');
    if ($flag === false || trim((string) $flag) === '') {
        return true;
    }

    $normalized = strtolower(trim((string) $flag));
    return !in_array($normalized, ['0', 'false', 'off', 'no'], true);
}

/**
 * Return a PDO connection to MySQL/MariaDB, or null if disabled or unavailable.
 */
function get_pdo_connection(): ?PDO
{
    static $pdo = null;
    static $attempted = false;

    if (!is_mysql_storage_enabled()) {
        return null;
    }

    if ($attempted) {
        return $pdo;
    }
    $attempted = true;

    if (!class_exists('PDO')) {
        return null;
    }

    $host = getenv('QUIZITE_DB_HOST') ?: getenv('SP301_DB_HOST') ?: '127.0.0.1';
    $port = getenv('QUIZITE_DB_PORT') ?: getenv('SP301_DB_PORT') ?: '3306';
    $db   = getenv('QUIZITE_DB_NAME') ?: getenv('SP301_DB_NAME') ?: 'sp301_game';
    $user = getenv('QUIZITE_DB_USER') ?: getenv('SP301_DB_USER') ?: 'root';
    $pass = getenv('QUIZITE_DB_PASS');
    if ($pass === false) {
        $pass = getenv('SP301_DB_PASS');
    }
    $pass = $pass === false ? '' : (string) $pass;

    $dsn = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";

    try {
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 2,
        ]);
    } catch (PDOException $e) {
        $pdo = null;
    }

    return $pdo;
}

/**
 * Bundled read-only seed directory containing tracked starter JSON files (api/data).
 */
function get_seed_data_dir(): string
{
    return dirname(__DIR__) . '/data';
}

/**
 * Private writable runtime data directory.
 * Prefer QUIZITE_DATA_DIR (or SP301_DATA_DIR) outside the public web root on hosted setups.
 */
function get_data_dir(): string
{
    $configured = getenv('QUIZITE_DATA_DIR');
    if ($configured === false || trim((string) $configured) === '') {
        $configured = getenv('SP301_DATA_DIR');
    }

    if (is_string($configured) && trim($configured) !== '') {
        return rtrim(trim($configured), "/\\");
    }

    return dirname(__DIR__, 2) . '/data';
}

function get_json_path(string $filename): string
{
    return get_data_dir() . '/' . ltrim($filename, '/');
}

function get_seed_json_path(string $filename): string
{
    return get_seed_data_dir() . '/' . ltrim($filename, '/');
}

/**
 * Read a JSON file from an explicit path safely. Returns null if missing, unreadable, or invalid JSON.
 */
function read_json_file_at(string $path): ?array
{
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }

    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return null;
    }

    $decoded = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        return null;
    }

    return $decoded;
}

/**
 * Read a JSON file from the writable runtime store.
 */
function read_json_store(string $filename): ?array
{
    return read_json_file_at(get_json_path($filename));
}

/**
 * Read a read-only bundled seed JSON file from api/data without modifying it.
 */
function read_seed_json_store(string $filename): ?array
{
    return read_json_file_at(get_seed_json_path($filename));
}

/**
 * Write data to a JSON file in the writable runtime store using an exclusive file lock.
 */
function write_json_store(string $filename, array $data): bool
{
    $dir = get_data_dir();
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }

    $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($encoded === false) {
        return false;
    }

    $path = get_json_path($filename);
    return file_put_contents($path, $encoded . PHP_EOL, LOCK_EX) !== false;
}

/**
 * Normalize question rows from either JSON or MySQL into a consistent PHP array.
 */
function normalize_question_record(array $row): array
{
    $type = ($row['type'] ?? $row['q_type'] ?? 'mcq') === 'identification'
        ? 'identification'
        : 'mcq';

    // Support both JSON ("options") and SQL schema ("options_json") column names.
    $options = $row['options'] ?? $row['options_json'] ?? null;
    if (is_string($options) && $options !== '') {
        $decodedOptions = json_decode($options, true);
        $options = is_array($decodedOptions) ? $decodedOptions : [];
    } elseif (!is_array($options)) {
        $options = [];
    }

    $question = [
        'id'        => (int) ($row['id'] ?? 0),
        'topic'     => (string) ($row['topic'] ?? 'Professional Ethics'),
        'type'      => $type,
        'prompt'    => (string) ($row['prompt'] ?? ''),
        'rationale' => (string) ($row['rationale'] ?? ''),
    ];

    if ($type === 'mcq') {
        $question['options'] = array_values($options);
        if (isset($row['answerIndex'])) {
            $question['answerIndex'] = (int) $row['answerIndex'];
        } elseif (isset($row['correct_answer'])) {
            $foundIndex = array_search((string) $row['correct_answer'], $question['options'], true);
            $question['answerIndex'] = $foundIndex !== false ? (int) $foundIndex : 0;
        } else {
            $question['answerIndex'] = 0;
        }
    } else {
        $question['answer'] = (string) ($row['answer'] ?? $row['correct_answer'] ?? '');
        $question['caseSensitive'] = !empty($row['caseSensitive']) || !empty($row['case_sensitive']);
    }

    return $question;
}

/**
 * Sync an array of normalized questions into MySQL as backup.
 */
function backup_questions_to_mysql(array $questions): bool
{
    $pdo = get_pdo_connection();
    if (!$pdo || empty($questions)) {
        return false;
    }

    try {
        $pdo->beginTransaction();
        $sql = 'INSERT INTO questions
                    (id, topic, q_type, prompt, options_json, correct_answer, case_sensitive, rationale)
                VALUES
                    (:id, :topic, :q_type, :prompt, :options_json, :correct_answer, :case_sensitive, :rationale)
                ON DUPLICATE KEY UPDATE
                    topic = VALUES(topic),
                    q_type = VALUES(q_type),
                    prompt = VALUES(prompt),
                    options_json = VALUES(options_json),
                    correct_answer = VALUES(correct_answer),
                    case_sensitive = VALUES(case_sensitive),
                    rationale = VALUES(rationale)';

        $stmt = $pdo->prepare($sql);

        foreach ($questions as $rawQ) {
            $q = normalize_question_record($rawQ);
            $isMcq = $q['type'] === 'mcq';
            $optionsJson = $isMcq ? json_encode($q['options'], JSON_UNESCAPED_UNICODE) : null;
            $correctAnswer = $isMcq
                ? (string) ($q['options'][$q['answerIndex']] ?? '')
                : (string) ($q['answer'] ?? '');
            $caseSensitive = $isMcq ? 0 : (!empty($q['caseSensitive']) ? 1 : 0);

            $stmt->execute([
                ':id'             => $q['id'],
                ':topic'          => $q['topic'],
                ':q_type'         => $q['type'],
                ':prompt'         => $q['prompt'],
                ':options_json'   => $optionsJson,
                ':correct_answer' => $correctAnswer,
                ':case_sensitive' => $caseSensitive,
                ':rationale'      => $q['rationale'],
            ]);
        }

        $pdo->commit();
        return true;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return false;
    }
}

/**
 * Load questions read-only without silently mutating runtime files or databases during reads:
 * existing v1 store (SQLite/MySQL) -> runtime JSON -> legacy MySQL -> bundled api/data/questions.json -> starter seed.
 */
function load_questions_with_fallback(array $seedQuestions): array
{
    if (function_exists('quizite_open_store_pdo') && function_exists('quizite_fetch_published_questions')) {
        try {
            $v1Pdo = quizite_open_store_pdo(false);
            if ($v1Pdo instanceof PDO) {
                $v1Rows = quizite_fetch_published_questions($v1Pdo, 'sp301');
                if (!empty($v1Rows)) {
                    return $v1Rows;
                }
            }
        } catch (Throwable $e) {
            // Fall through cleanly to JSON/legacy stores
        }
    }

    $jsonRows = read_json_store('questions.json');
    if (is_array($jsonRows) && !empty($jsonRows)) {
        return array_map('normalize_question_record', $jsonRows);
    }

    // Runtime JSON absent or invalid: check legacy MySQL backup if enabled and reachable.
    $pdo = get_pdo_connection();
    if ($pdo) {
        try {
            $stmt = $pdo->query('SELECT id, topic, q_type, prompt, options_json, correct_answer, case_sensitive, rationale FROM questions ORDER BY id ASC');
            $dbRows = $stmt ? $stmt->fetchAll() : [];
            if (!empty($dbRows)) {
                return array_map('normalize_question_record', $dbRows);
            }
        } catch (PDOException $e) {
            // Fall through to bundled canonical seed
        }
    }

    // Read-only canonical bundled bank (api/data/questions.json, 25 SP 301 items).
    $bundledRows = read_seed_json_store('questions.json');
    if (is_array($bundledRows) && !empty($bundledRows)) {
        return array_map('normalize_question_record', $bundledRows);
    }

    // Last resort: in-memory starter questions (no disk/DB side effects on read).
    return array_map('normalize_question_record', $seedQuestions);
}

/**
 * Explicitly initialize the versioned v1 store and idempotently load the canonical SP 301 bank.
 *
 * @return array<string, mixed>
 */
function quizite_initialize_starter_store(): array
{
    if (!function_exists('quizite_open_store_pdo') || !function_exists('quizite_load_starter_bank')) {
        throw new RuntimeException('Versioned storage modules are not loaded.');
    }

    $pdo = quizite_open_store_pdo(true);
    if (!$pdo) {
        throw new RuntimeException('Could not open configured versioned PDO store.');
    }

    $tracked = read_seed_json_store('questions.json');
    if (!is_array($tracked) || empty($tracked)) {
        throw new RuntimeException('Canonical api/data/questions.json seed is missing or invalid.');
    }

    $fallback = function_exists('get_starter_question_seed') ? get_starter_question_seed() : [];
    return quizite_load_starter_bank($pdo, $tracked, $fallback, 'sp301');
}

/**
 * Record a completed run to runs.json first, then mirror to MySQL quiz_runs if available.
 */
function record_run_with_fallback(array $runRecord): bool
{
    $runs = read_json_store('runs.json');
    if (!is_array($runs)) {
        $runs = [];
    }

    $recordWithTime = $runRecord;
    if (empty($recordWithTime['recordedAt'])) {
        $recordWithTime['recordedAt'] = gmdate('c');
    }

    $runs[] = $recordWithTime;
    $jsonOk = write_json_store('runs.json', $runs);

    $dbOk = false;
    $pdo = get_pdo_connection();
    if ($pdo) {
        try {
            $sql = 'INSERT INTO quiz_runs
                        (mode, topic, score, total_items, seconds_elapsed, missed_json)
                    VALUES
                        (:mode, :topic, :score, :total_items, :seconds_elapsed, :missed_json)';
            $stmt = $pdo->prepare($sql);
            $dbOk = $stmt->execute([
                ':mode'            => ($recordWithTime['mode'] ?? 'practice') === 'exam' ? 'exam' : 'practice',
                ':topic'           => (string) ($recordWithTime['topic'] ?? 'all'),
                ':score'           => (int) ($recordWithTime['score'] ?? 0),
                ':total_items'     => (int) ($recordWithTime['total'] ?? 0),
                ':seconds_elapsed' => (int) ($recordWithTime['secondsElapsed'] ?? 0),
                ':missed_json'     => json_encode($recordWithTime['missed'] ?? [], JSON_UNESCAPED_UNICODE),
            ]);
        } catch (PDOException $e) {
            $dbOk = false;
        }
    }

    return $jsonOk || $dbOk;
}

/**
 * Read saved past runs from runtime runs.json first, falling back to MySQL quiz_runs.
 */
function load_past_runs_records(): array
{
    $jsonRuns = read_json_store('runs.json');
    if (is_array($jsonRuns)) {
        return array_values($jsonRuns);
    }

    $pdo = get_pdo_connection();
    if ($pdo) {
        try {
            $stmt = $pdo->query(
                'SELECT mode, topic, score, total_items, seconds_elapsed, missed_json, created_at
                 FROM quiz_runs
                 ORDER BY id ASC'
            );
            $rows = $stmt ? $stmt->fetchAll() : [];
            $runs = [];

            foreach ($rows as $row) {
                $missed = [];
                if (!empty($row['missed_json'])) {
                    $decodedMissed = json_decode((string) $row['missed_json'], true);
                    if (is_array($decodedMissed)) {
                        $missed = $decodedMissed;
                    }
                }

                $runs[] = [
                    'mode'           => (string) ($row['mode'] ?? 'practice'),
                    'topic'          => (string) ($row['topic'] ?? 'all'),
                    'score'          => (int) ($row['score'] ?? 0),
                    'total'          => (int) ($row['total_items'] ?? 0),
                    'secondsElapsed' => (int) ($row['seconds_elapsed'] ?? 0),
                    'missed'         => $missed,
                    'recordedAt'     => (string) ($row['created_at'] ?? ''),
                ];
            }

            return $runs;
        } catch (PDOException $e) {
            return [];
        }
    }

    return [];
}

/**
 * Clamp Exam Sim seconds per question to a safe range (15s to 300s).
 */
function normalize_exam_seconds_per_question($value): int
{
    $seconds = (int) $value;
    if ($seconds < 15) {
        return 15;
    }
    if ($seconds > 300) {
        return 300;
    }
    return $seconds;
}

/**
 * Read preferences from v1_user_preferences without creating a new database file on read.
 */
function quizite_load_v1_preferences(PDO $pdo): ?array
{
    try {
        $stmt = $pdo->prepare(
            'SELECT confirm_identification, exam_seconds_per_question
             FROM v1_user_preferences
             WHERE profile_key = :pk
             LIMIT 1'
        );
        $stmt->execute([':pk' => 'default']);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'confirmIdentification'  => !empty($row['confirm_identification']),
            'examSecondsPerQuestion' => normalize_exam_seconds_per_question($row['exam_seconds_per_question'] ?? 60),
        ];
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Upsert preferences into v1_user_preferences (SQLite and MySQL compatible).
 */
function quizite_save_v1_preferences(PDO $pdo, array $preferences): bool
{
    $confirmId = !empty($preferences['confirmIdentification']) ? 1 : 0;
    $secondsPerQuestion = normalize_exam_seconds_per_question($preferences['examSecondsPerQuestion'] ?? 60);
    $now = function_exists('quizite_iso_from_ts') && function_exists('quizite_now_ts')
        ? quizite_iso_from_ts(quizite_now_ts())
        : gmdate('Y-m-d\TH:i:s\Z');

    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $sql = 'INSERT INTO v1_user_preferences (profile_key, confirm_identification, exam_seconds_per_question, updated_at)
                    VALUES (:pk, :ci, :sec, :u)
                    ON DUPLICATE KEY UPDATE
                        confirm_identification = VALUES(confirm_identification),
                        exam_seconds_per_question = VALUES(exam_seconds_per_question),
                        updated_at = VALUES(updated_at)';
        } else {
            $sql = 'INSERT INTO v1_user_preferences (profile_key, confirm_identification, exam_seconds_per_question, updated_at)
                    VALUES (:pk, :ci, :sec, :u)
                    ON CONFLICT(profile_key) DO UPDATE SET
                        confirm_identification = excluded.confirm_identification,
                        exam_seconds_per_question = excluded.exam_seconds_per_question,
                        updated_at = excluded.updated_at';
        }
        $stmt = $pdo->prepare($sql);
        return $stmt->execute([
            ':pk'  => 'default',
            ':ci'  => $confirmId,
            ':sec' => $secondsPerQuestion,
            ':u'   => $now,
        ]);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Load user preferences read-only without hidden writes on read:
 * existing v1 store -> runtime JSON -> legacy MySQL backup -> bundled api/data/preferences.json -> defaults.
 */
function load_preferences_with_fallback(array $defaults): array
{
    $merged = [
        'confirmIdentification'  => !empty($defaults['confirmIdentification']),
        'examSecondsPerQuestion' => normalize_exam_seconds_per_question($defaults['examSecondsPerQuestion'] ?? 60),
    ];

    if (function_exists('quizite_open_store_pdo')) {
        try {
            $v1Pdo = quizite_open_store_pdo(false);
            if ($v1Pdo instanceof PDO) {
                $v1Prefs = quizite_load_v1_preferences($v1Pdo);
                if (is_array($v1Prefs)) {
                    return $v1Prefs;
                }
            }
        } catch (Throwable $e) {
            // Fall through cleanly to JSON/legacy stores
        }
    }

    $applyJsonPrefs = static function (array $source, array $base): array {
        if (array_key_exists('confirmIdentification', $source)) {
            $base['confirmIdentification'] = filter_var(
                $source['confirmIdentification'],
                FILTER_VALIDATE_BOOLEAN
            );
        }
        if (array_key_exists('examSecondsPerQuestion', $source)) {
            $base['examSecondsPerQuestion'] = normalize_exam_seconds_per_question(
                $source['examSecondsPerQuestion']
            );
        }
        return $base;
    };

    $jsonPrefs = read_json_store('preferences.json');
    if (is_array($jsonPrefs)) {
        return $applyJsonPrefs($jsonPrefs, $merged);
    }

    // Runtime JSON absent or corrupted: check MySQL backup if available.
    $pdo = get_pdo_connection();
    if ($pdo) {
        try {
            $stmt = $pdo->prepare(
                'SELECT confirm_identification, exam_seconds_per_question
                 FROM user_preferences
                 WHERE pref_key = :pref_key
                 LIMIT 1'
            );
            $stmt->execute([':pref_key' => 'default']);
            $row = $stmt->fetch();
            if ($row !== false) {
                $merged['confirmIdentification'] = !empty($row['confirm_identification']);
                $merged['examSecondsPerQuestion'] = normalize_exam_seconds_per_question(
                    $row['exam_seconds_per_question'] ?? 60
                );
                return $merged;
            }
        } catch (PDOException $e) {
            // Fall through to bundled defaults
        }
    }

    $bundledPrefs = read_seed_json_store('preferences.json');
    if (is_array($bundledPrefs)) {
        return $applyJsonPrefs($bundledPrefs, $merged);
    }

    return $merged;
}

function save_preferences_to_mysql(array $preferences): bool
{
    $pdo = get_pdo_connection();
    if (!$pdo) {
        return false;
    }

    $confirmId = !empty($preferences['confirmIdentification']) ? 1 : 0;
    $secondsPerQuestion = normalize_exam_seconds_per_question($preferences['examSecondsPerQuestion'] ?? 60);

    try {
        $sql = 'INSERT INTO user_preferences (pref_key, confirm_identification, exam_seconds_per_question)
                VALUES (:pref_key, :confirm_identification, :exam_seconds_per_question)
                ON DUPLICATE KEY UPDATE
                    confirm_identification = VALUES(confirm_identification),
                    exam_seconds_per_question = VALUES(exam_seconds_per_question)';
        $stmt = $pdo->prepare($sql);
        return $stmt->execute([
            ':pref_key'                  => 'default',
            ':confirm_identification'    => $confirmId,
            ':exam_seconds_per_question' => $secondsPerQuestion,
        ]);
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Save preferences to v1 store (SQLite/MySQL) + runtime JSON + legacy MySQL fallback if available.
 */
function save_preferences_with_fallback(array $preferences): array
{
    $clean = [
        'confirmIdentification'  => !empty($preferences['confirmIdentification']),
        'examSecondsPerQuestion' => normalize_exam_seconds_per_question($preferences['examSecondsPerQuestion'] ?? 60),
    ];

    $v1Ok = false;
    if (function_exists('quizite_open_store_pdo')) {
        try {
            $v1Pdo = quizite_open_store_pdo(true);
            if ($v1Pdo instanceof PDO) {
                $v1Ok = quizite_save_v1_preferences($v1Pdo, $clean);
            }
        } catch (Throwable $e) {
            $v1Ok = false;
        }
    }

    $jsonOk = write_json_store('preferences.json', $clean);
    $dbOk   = save_preferences_to_mysql($clean);

    if (!$v1Ok && !$jsonOk && !$dbOk) {
        throw new RuntimeException('Failed to save preferences to local storage.');
    }

    return $clean;
}

/**
 * Clear saved runs from runtime runs.json and MySQL quiz_runs if available.
 */
function clear_past_runs_with_fallback(): bool
{
    $jsonOk = write_json_store('runs.json', []);

    $dbOk = false;
    $pdo = get_pdo_connection();
    if ($pdo) {
        try {
            $pdo->exec('DELETE FROM quiz_runs');
            $dbOk = true;
        } catch (PDOException $e) {
            $dbOk = false;
        }
    }

    return $jsonOk || $dbOk;
}