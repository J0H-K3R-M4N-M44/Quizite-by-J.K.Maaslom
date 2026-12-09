<?php
/**
 * Send a JSON response and stop script execution.
 */
function send_json(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Safely decode a JSON POST request body into an associative array.
 */
function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * Normalize identification answers:
 * - Trim leading/trailing spaces and collapse multiple spaces into one.
 * - Keep exact casing when $caseSensitive is true (e.g., "RA 10173").
 * - Lowercase when $caseSensitive is false (e.g., "malinformation").
 */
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

/**
 * Return the starter SP 301 question bank.
 * Replace or expand this array with your full 40 MCQ + 5 identification items.
 */
function get_question_bank(): array
{
    return [
        [
            'id' => 1,
            'topic' => 'Professional Ethics',
            'type' => 'mcq',
            'prompt' => "A lead systems architect independently selects a fault-tolerant storage design for a client's financial ledger while withholding sensitive client details from casual conversation with colleagues. How do these two actions map onto the two senses of 'discretion' in professional ethics?",
            'options' => [
                'Autonomous choice paired with confidential conduct',
                'Strict regulatory compliance paired with public disclosure',
                'Managerial delegation paired with algorithmic transparency',
                'Employer loyalty paired with open-source licensing',
            ],
            'answerIndex' => 0,
            'rationale' => 'Discretion in professional ethics carries two meanings: exercising independent, sound professional judgment in technical choices and maintaining confidentiality regarding sensitive client information.',
        ],
        [
            'id' => 2,
            'topic' => 'The Future of Globalization',
            'type' => 'identification',
            'prompt' => 'Identify the Philippine statute (abbreviated law number) breached when a personal information controller collects excessive biometric data for a simple raffle and retains it indefinitely without a stated purpose.',
            'answer' => 'RA 10173',
            'caseSensitive' => true,
            'rationale' => 'Republic Act No. 10173 (Data Privacy Act of 2012) requires transparency, legitimate purpose, and proportionality—forbidding excessive collection and indefinite retention.',
        ],
        [
            'id' => 3,
            'topic' => 'The Future of Globalization',
            'type' => 'identification',
            'prompt' => 'Identify the information disorder category where genuine, unedited private information (such as a home address or medical record) is leaked specifically to inflict harm or harassment.',
            'answer' => 'Malinformation',
            'caseSensitive' => false,
            'rationale' => 'Malinformation involves sharing genuine information with the intent to cause harm, distinguishing it from misinformation (unintentional falsehood) and disinformation (deliberate fabrication).',
        ],
    ];
}

/**
 * Strip answer keys before sending questions to the browser.
 */
function sanitize_question_for_client(array $question): array
{
    $publicQuestion = [
        'id' => $question['id'],
        'topic' => $question['topic'],
        'type' => $question['type'],
        'prompt' => $question['prompt'],
    ];

    if ($question['type'] === 'mcq') {
        $publicQuestion['options'] = $question['options'];
    } else {
        $publicQuestion['caseSensitive'] = (bool) ($question['caseSensitive'] ?? false);
    }

    return $publicQuestion;
}