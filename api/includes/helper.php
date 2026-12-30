<?php
function send_json(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function normalize_identification_answer(string $value, bool $caseSensitive = false): string
{
    $cleaned = trim($value);
    $cleaned = preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned;

    if ($caseSensitive) {
        return $cleaned;
    }

    if (function_exists('mb_strtolower')) {
        return mb_strtolower($cleaned, 'UTF-8');
    }

    return strtolower($cleaned);
}

function get_starter_question_seed(): array
{
    return [
        [
            'id'          => 1,
            'topic'       => 'Professional Ethics',
            'type'        => 'mcq',
            'prompt'      => "A lead systems architect independently selects a fault-tolerant storage design for a client's financial ledger while withholding sensitive client details from casual conversation with colleagues. How do these two actions map onto the two senses of 'discretion' in professional ethics?",
            'options'     => [
                'Autonomous choice paired with confidential conduct',
                'Strict regulatory compliance paired with public disclosure',
                'Managerial delegation paired with algorithmic transparency',
                'Employer loyalty paired with open-source licensing',
            ],
            'answerIndex' => 0,
            'rationale'   => 'Discretion in professional ethics carries two meanings: exercising independent, sound professional judgment in technical choices and maintaining confidentiality regarding sensitive client information.',
        ],
        [
            'id'            => 2,
            'topic'         => 'The Future of Globalization',
            'type'          => 'identification',
            'prompt'        => 'Identify the Philippine statute (abbreviated law number) breached when a personal information controller collects excessive biometric data for a simple raffle and retains it indefinitely without a stated purpose.',
            'answer'        => 'RA 10173',
            'caseSensitive' => true,
            'rationale'     => 'Republic Act No. 10173 (Data Privacy Act of 2012) requires transparency, legitimate purpose, and proportionality—forbidding excessive collection and indefinite retention.',
        ],
        [
            'id'            => 3,
            'topic'         => 'The Future of Globalization',
            'type'          => 'identification',
            'prompt'        => 'Identify the information disorder category where genuine, unedited private information (such as a home address or medical record) is leaked specifically to inflict harm or harassment.',
            'answer'        => 'Malinformation',
            'caseSensitive' => false,
            'rationale'     => 'Malinformation involves sharing genuine information with the intent to cause harm, distinguishing it from misinformation (unintentional falsehood) and disinformation (deliberate fabrication).',
        ],
    ];
}

function get_question_bank(): array
{
    return load_questions_with_fallback(get_starter_question_seed());
}

function sanitize_question_for_client(array $question): array
{
    $publicQuestion = [
        'id'     => $question['id'],
        'topic'  => $question['topic'],
        'type'   => $question['type'],
        'prompt' => $question['prompt'],
    ];

    if ($question['type'] === 'mcq') {
        $publicQuestion['options'] = $question['options'];
    } else {
        $publicQuestion['caseSensitive'] = (bool) ($question['caseSensitive'] ?? false);
    }

    return $publicQuestion;
}

/**
 * Authoritative server UTC Unix timestamp (S11/S14/R12).
 * Production always reads server time(). Only when QUIZITE_ALLOW_TEST_CLOCK=1 is set
 * in an isolated verification harness may a deterministic UTC test timestamp be supplied.
 */
function quizite_now_ts(): int
{
    if (getenv('QUIZITE_ALLOW_TEST_CLOCK') === '1') {
        $override = $_SERVER['HTTP_X_QUIZITE_TEST_NOW'] ?? getenv('QUIZITE_TEST_NOW');
        if (is_string($override) && trim($override) !== '') {
            $raw = trim($override);
            if (ctype_digit($raw)) {
                return (int) $raw;
            }
            $parsed = strtotime($raw);
            if ($parsed !== false) {
                return $parsed;
            }
        }
    }

    return time();
}

/**
 * Format a Unix timestamp as a canonical UTC ISO-8601 string (YYYY-MM-DDTHH:MM:SSZ).
 */
function quizite_iso_from_ts(int $ts): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $ts);
}

/**
 * Parse a stored UTC ISO-8601 timestamp into Unix epoch seconds, or null if blank/invalid.
 */
function quizite_parse_utc_ts(?string $iso): ?int
{
    if ($iso === null || trim($iso) === '') {
        return null;
    }
    $ts = strtotime($iso);
    return ($ts === false) ? null : $ts;
}

/**
 * Execute a callback inside an immediate write transaction compatible with both SQLite and MySQL/MariaDB.
 * Uses BEGIN IMMEDIATE on SQLite so concurrent save/expiry/finish races serialize cleanly without lock upgrade deadlocks.
 *
 * @template T
 * @param callable(PDO): T $callback
 * @return T
 */
function quizite_with_write_tx(PDO $pdo, callable $callback)
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $callback($pdo);
            $pdo->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable $_) {
                // Ignore if SQLite already auto-rolled back the transaction.
            }
            throw $e;
        }
    }

    $pdo->beginTransaction();
    try {
        $result = $callback($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Isolated test-only fault-injection gate (for M5 B15 pre-switch restore failure and B16 deletion failure trials).
 * Always returns false unless QUIZITE_ALLOW_TEST_HOOKS=1 is explicitly enabled in the verification environment.
 */
function quizite_is_test_hook_enabled(string $hookName): bool
{
    if (getenv('QUIZITE_ALLOW_TEST_HOOKS') !== '1') {
        return false;
    }

    $candidates = [
        $_SERVER['HTTP_X_QUIZITE_TEST_HOOK'] ?? null,
        getenv('QUIZITE_TEST_HOOK') !== false ? getenv('QUIZITE_TEST_HOOK') : null,
    ];

    foreach ($candidates as $candidate) {
        if (is_string($candidate) && trim($candidate) === $hookName) {
            return true;
        }
    }

    return false;
}