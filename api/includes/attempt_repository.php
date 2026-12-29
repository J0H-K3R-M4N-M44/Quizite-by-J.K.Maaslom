<?php
declare(strict_types=1);

/**
 * Quizite B08 & B09 Attempt Repository:
 *   - Eligibility filtering by bank, topic, and type (strictly excluding drafts & archived items)
 *   - Insufficient-item and zero-match responses (no silent reduction) + Quick Review preset
 *   - Frozen attempt plan (pinned revision_id per item + shuffled display order keyed by choice_id)
 *   - Revision-pinned grading by choice identity & alias/case-sensitive identification rules (S05/S06/S08)
 *   - Locked practice feedback after commit (S09) and atomic single-result S13 scoring (S12/S13)
 */

/**
 * Evaluate a typed identification answer against the primary key and accepted aliases (S05/T05).
 *
 * @param list<string> $aliases
 */
function quizite_evaluate_identification_answer(
    string $submitted,
    string $primaryKey,
    array $aliases,
    bool $caseSensitive
): bool {
    $normUser = normalize_identification_answer($submitted, $caseSensitive);
    if ($normUser === '') {
        return false;
    }

    $candidates = array_merge([$primaryKey], $aliases);
    foreach ($candidates as $expected) {
        $normExpected = normalize_identification_answer((string) $expected, $caseSensitive);
        if ($normExpected !== '' && $normUser === $normExpected) {
            return true;
        }
    }

    return false;
}

/**
 * Deterministic Fisher-Yates shuffle when $seed is provided; cryptographically random otherwise.
 *
 * @template T
 * @param list<T> $items
 * @return list<T>
 */
function quizite_shuffle_items(array $items, ?int &$rngState = null): array
{
    $copy = array_values($items);
    $n = count($copy);
    for ($i = $n - 1; $i > 0; $i--) {
        if ($rngState !== null) {
            // Simple portable 31-bit LCG for deterministic test runs
            $rngState = (($rngState * 1103515245) + 12345) & 0x7fffffff;
            $j = $rngState % ($i + 1);
        } else {
            $j = random_int(0, $i);
        }
        $tmp = $copy[$i];
        $copy[$i] = $copy[$j];
        $copy[$j] = $tmp;
    }
    return $copy;
}

/**
 * Place the correct MCQ choice at an explicit display position (0..count-1) for controlled tests (T08).
 *
 * @param list<array<string, mixed>> $choices
 * @return list<array<string, mixed>>
 */
function quizite_place_key_at_position(array $choices, int $targetPos): array
{
    $count = count($choices);
    if ($count < 2) {
        return array_values($choices);
    }
    $pos = max(0, min($count - 1, $targetPos));
    $correct = null;
    $distractors = [];
    foreach ($choices as $c) {
        if ($correct === null && !empty($c['isCorrect'])) {
            $correct = $c;
        } else {
            $distractors[] = $c;
        }
    }
    if ($correct === null) {
        return array_values($choices);
    }

    array_splice($distractors, $pos, 0, [$correct]);
    return array_values($distractors);
}

/**
 * Query eligible published questions matching bank, topic, and type filters.
 * Strictly excludes draft and archived questions.
 *
 * @param array<string, mixed> $filters
 * @return list<array<string, mixed>>
 */
function quizite_select_eligible_questions(PDO $pdo, array $filters = []): array
{
    $bankId = isset($filters['bankId']) && trim((string) $filters['bankId']) !== ''
        ? trim((string) $filters['bankId'])
        : 'sp301';
    $topic = isset($filters['topic']) ? trim((string) $filters['topic']) : 'all';
    $type = isset($filters['type']) ? strtolower(trim((string) $filters['type'])) : 'all';

    $sql = "SELECT
                q.id AS question_uid,
                q.bank_id,
                q.legacy_source_id,
                q.current_revision_id AS revision_id,
                r.revision_number,
                r.topic,
                r.q_type,
                r.prompt,
                r.correct_answer,
                r.aliases_json,
                r.case_sensitive,
                r.rationale
            FROM questions q
            JOIN banks b ON b.id = q.bank_id AND b.is_archived = 0
            JOIN question_revisions r ON r.id = q.current_revision_id
            WHERE q.status = 'published' AND r.state = 'published'";
    $params = [];

    if ($bankId !== 'all') {
        $sql .= ' AND q.bank_id = :bank';
        $params[':bank'] = $bankId;
    }

    if ($topic !== '' && $topic !== 'all' && $topic !== 'missed') {
        $sql .= ' AND r.topic = :topic';
        $params[':topic'] = $topic;
    }

    if (in_array($type, ['mcq', 'identification'], true)) {
        $sql .= ' AND r.q_type = :qtype';
        $params[':qtype'] = $type;
    }

    $sql .= ' ORDER BY COALESCE(q.legacy_source_id, 999999) ASC, q.id ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    if ($topic === 'missed') {
        $missedUids = [];
        $missedLegacyIds = [];
        $missedPrompts = [];
        $pastRuns = quizite_list_all_results($pdo);
        foreach ($pastRuns as $run) {
            foreach ((array) ($run['missed'] ?? []) as $m) {
                if (!empty($m['questionUid'])) {
                    $missedUids[(string) $m['questionUid']] = true;
                }
                if (!empty($m['questionId'])) {
                    $missedLegacyIds[(int) $m['questionId']] = true;
                }
                if (!empty($m['prompt'])) {
                    $missedPrompts[trim((string) $m['prompt'])] = true;
                }
            }
        }
        $rows = array_values(array_filter($rows, static function (array $row) use ($missedUids, $missedLegacyIds, $missedPrompts): bool {
            $uid = (string) $row['question_uid'];
            $lid = $row['legacy_source_id'] !== null ? (int) $row['legacy_source_id'] : 0;
            $prompt = trim((string) $row['prompt']);
            return isset($missedUids[$uid]) || ($lid > 0 && isset($missedLegacyIds[$lid])) || isset($missedPrompts[$prompt]);
        }));
    }

    $choiceStmt = $pdo->prepare(
        'SELECT id, ordinal, choice_text, is_correct FROM question_choices WHERE revision_id = :rid ORDER BY ordinal ASC'
    );

    $questions = [];
    foreach ($rows as $idx => $row) {
        $qType = ($row['q_type'] === 'identification') ? 'identification' : 'mcq';
        $item = [
            'id'             => $row['legacy_source_id'] !== null ? (int) $row['legacy_source_id'] : ($idx + 1),
            'questionUid'    => (string) $row['question_uid'],
            'bankId'         => (string) $row['bank_id'],
            'revisionId'     => (string) $row['revision_id'],
            'revisionNumber' => (int) $row['revision_number'],
            'topic'          => (string) $row['topic'],
            'type'           => $qType,
            'prompt'         => (string) $row['prompt'],
            'rationale'      => (string) $row['rationale'],
        ];

        if ($qType === 'mcq') {
            $choiceStmt->execute([':rid' => $row['revision_id']]);
            $choices = [];
            foreach ($choiceStmt->fetchAll() as $c) {
                $choices[] = [
                    'id'        => (string) $c['id'],
                    'ordinal'   => (int) $c['ordinal'],
                    'text'      => (string) $c['choice_text'],
                    'isCorrect' => !empty($c['is_correct']),
                ];
            }
            $item['choices'] = $choices;
        } else {
            $aliases = [];
            if (!empty($row['aliases_json'])) {
                $dec = json_decode((string) $row['aliases_json'], true);
                if (is_array($dec)) {
                    $aliases = array_values(array_map('strval', $dec));
                }
            }
            $item['answer'] = (string) ($row['correct_answer'] ?? '');
            $item['aliases'] = $aliases;
            $item['caseSensitive'] = !empty($row['case_sensitive']);
        }

        $questions[] = $item;
    }

    return $questions;
}

/**
 * Create and persist a frozen attempt with pinned revisions and shuffled choice identities (B08).
 *
 * @param array<string, mixed> $input
 * @param array<string, mixed> $preferences
 * @return array<string, mixed>
 */
function quizite_create_attempt(PDO $pdo, array $input, array $preferences): array
{
    $quickReview = !empty($input['quickReview']);
    $mode = $quickReview ? 'practice' : (($input['mode'] ?? 'practice') === 'exam' ? 'exam' : 'practice');
    $bankId = isset($input['bankId']) && trim((string) $input['bankId']) !== ''
        ? trim((string) $input['bankId'])
        : 'sp301';
    $topic = isset($input['topic']) && trim((string) $input['topic']) !== ''
        ? trim((string) $input['topic'])
        : 'all';
    $type = isset($input['type']) && trim((string) $input['type']) !== ''
        ? strtolower(trim((string) $input['type']))
        : 'all';

    if ($topic === 'missed') {
        $mode = 'practice';
    }

    $eligible = quizite_select_eligible_questions($pdo, [
        'bankId' => $bankId,
        'topic'  => $topic,
        'type'   => $type,
    ]);
    $eligibleCount = count($eligible);

    $requestedCount = null;
    if ($quickReview) {
        $requestedCount = min(5, max(1, $eligibleCount));
    } elseif (isset($input['count']) && $input['count'] !== '' && $input['count'] !== 'all' && is_numeric($input['count'])) {
        $parsedCount = (int) $input['count'];
        if ($parsedCount > 0) {
            $requestedCount = $parsedCount;
        }
    }

    if ($eligibleCount === 0) {
        $msg = ($topic === 'missed')
            ? 'No previously missed questions found yet. Complete a run with missed items first.'
            : 'No published questions match your current filters. Reset filters to see available items.';
        return [
            'ok'             => false,
            'httpStatus'     => ($topic === 'missed') ? 404 : 200,
            'code'           => 'ZERO_MATCHES',
            'eligibleCount'  => 0,
            'requestedCount' => $requestedCount,
            'error'          => $msg,
        ];
    }

    $confirmInsufficient = !empty($input['confirmInsufficient']);
    if ($requestedCount !== null && $requestedCount > $eligibleCount && !$confirmInsufficient) {
        return [
            'ok'             => false,
            'httpStatus'     => 200,
            'code'           => 'INSUFFICIENT_ITEMS',
            'eligibleCount'  => $eligibleCount,
            'requestedCount' => $requestedCount,
            'error'          => "You requested {$requestedCount} items, but only {$eligibleCount} eligible published item(s) match. Choose 'Use {$eligibleCount}' or change filters.",
        ];
    }

    $rngState = (isset($input['seed']) && is_numeric($input['seed'])) ? abs((int) $input['seed']) : null;
    $forceKeyPosition = (isset($input['forceKeyPosition']) && is_numeric($input['forceKeyPosition']))
        ? (int) $input['forceKeyPosition']
        : null;

    $shuffled = quizite_shuffle_items($eligible, $rngState);
    if ($requestedCount !== null) {
        $shuffled = array_slice($shuffled, 0, min($requestedCount, $eligibleCount));
    }

    $attemptId = 'att-' . bin2hex(random_bytes(8));
    $now = gmdate('c');
    $frozenPolicy = [
        'mode'                   => $mode,
        'bankId'                 => $bankId,
        'topic'                  => $topic,
        'type'                   => $type,
        'quickReview'            => $quickReview,
        'confirmIdentification'  => !empty($preferences['confirmIdentification']),
        'examSecondsPerQuestion' => normalize_exam_seconds_per_question($preferences['examSecondsPerQuestion'] ?? 60),
    ];

    $pdo->beginTransaction();
    try {
        // Ensure bank exists for FK (when bankId==='all', anchor to first selected item's bank)
        $anchorBankId = ($bankId === 'all') ? (string) $shuffled[0]['bankId'] : $bankId;

        $pdo->prepare(
            'INSERT INTO attempts (id, bank_id, mode, topic_filter, status, started_at, deadline_at, policy_json, source_attempt_id, created_at, updated_at)
             VALUES (:id, :b, :m, :tf, :st, :sa, NULL, :pol, NULL, :c, :u)'
        )->execute([
            ':id'  => $attemptId,
            ':b'   => $anchorBankId,
            ':m'   => $mode,
            ':tf'  => $topic,
            ':st'  => 'active',
            ':sa'  => $now,
            ':pol' => json_encode($frozenPolicy, JSON_UNESCAPED_UNICODE),
            ':c'   => $now,
            ':u'   => $now,
        ]);

        $itemStmt = $pdo->prepare(
            'INSERT INTO attempt_items (id, attempt_id, ordinal, question_id, revision_id, is_flagged, available_points)
             VALUES (:id, :a, :ord, :qid, :rid, 0, 1)'
        );
        $choiceStmt = $pdo->prepare(
            'INSERT INTO attempt_item_choices (attempt_item_id, display_ordinal, choice_id)
             VALUES (:ai, :dord, :cid)'
        );

        foreach ($shuffled as $ordinal => $q) {
            $attemptItemId = "{$attemptId}-i{$ordinal}";
            $itemStmt->execute([
                ':id'  => $attemptItemId,
                ':a'   => $attemptId,
                ':ord' => $ordinal,
                ':qid' => $q['questionUid'],
                ':rid' => $q['revisionId'],
            ]);

            if ($q['type'] === 'mcq') {
                $displayChoices = ($forceKeyPosition !== null)
                    ? quizite_place_key_at_position($q['choices'], $forceKeyPosition)
                    : quizite_shuffle_items($q['choices'], $rngState);

                foreach ($displayChoices as $dOrd => $choice) {
                    $choiceStmt->execute([
                        ':ai'   => $attemptItemId,
                        ':dord' => $dOrd,
                        ':cid'  => $choice['id'],
                    ]);
                }
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $loaded = quizite_load_attempt($pdo, $attemptId);
    if ($loaded === null) {
        throw new RuntimeException('Failed to reload newly created attempt.');
    }

    return $loaded;
}

/**
 * Reload an existing attempt with its frozen question order, pinned revisions,
 * frozen shuffled choices, frozen policy, and any confirmed/locked responses.
 *
 * @return array<string, mixed>|null
 */
function quizite_load_attempt(PDO $pdo, string $attemptId): ?array
{
    $aStmt = $pdo->prepare('SELECT * FROM attempts WHERE id = :id LIMIT 1');
    $aStmt->execute([':id' => $attemptId]);
    $attempt = $aStmt->fetch();
    if ($attempt === false) {
        return null;
    }

    $policy = json_decode((string) $attempt['policy_json'], true);
    if (!is_array($policy)) {
        $policy = [];
    }

    $itemsStmt = $pdo->prepare(
        'SELECT
            ai.id AS attempt_item_id,
            ai.ordinal,
            ai.question_id AS question_uid,
            ai.revision_id,
            ai.is_flagged,
            q.legacy_source_id,
            r.revision_number,
            r.topic,
            r.q_type,
            r.prompt,
            r.correct_answer,
            r.aliases_json,
            r.case_sensitive,
            r.rationale,
            resp.choice_id AS saved_choice_id,
            resp.typed_text AS saved_typed_text,
            resp.version AS response_version,
            resp.is_locked AS response_locked,
            resp.saved_at AS response_saved_at
         FROM attempt_items ai
         JOIN questions q ON q.id = ai.question_id
         JOIN question_revisions r ON r.id = ai.revision_id
         LEFT JOIN attempt_responses resp ON resp.attempt_item_id = ai.id
         WHERE ai.attempt_id = :aid
         ORDER BY ai.ordinal ASC'
    );
    $itemsStmt->execute([':aid' => $attemptId]);
    $rows = $itemsStmt->fetchAll();

    $choiceStmt = $pdo->prepare(
        'SELECT aic.display_ordinal, qc.id AS choice_id, qc.choice_text, qc.is_correct
         FROM attempt_item_choices aic
         JOIN question_choices qc ON qc.id = aic.choice_id
         WHERE aic.attempt_item_id = :ai
         ORDER BY aic.display_ordinal ASC'
    );

    $questions = [];
    $score = 0;
    $answeredCount = 0;
    $isPractice = ($attempt['mode'] !== 'exam');

    foreach ($rows as $row) {
        $qType = ($row['q_type'] === 'identification') ? 'identification' : 'mcq';
        $ordinal = (int) $row['ordinal'];
        $legacyId = $row['legacy_source_id'] !== null ? (int) $row['legacy_source_id'] : ($ordinal + 1);
        $hasSaved = ($row['response_saved_at'] !== null);
        $isLocked = !empty($row['response_locked']);

        $clientQ = [
            'id'             => $legacyId,
            'attemptItemId'  => (string) $row['attempt_item_id'],
            'ordinal'        => $ordinal,
            'questionUid'    => (string) $row['question_uid'],
            'revisionId'     => (string) $row['revision_id'],
            'revisionNumber' => (int) $row['revision_number'],
            'topic'          => (string) $row['topic'],
            'type'           => $qType,
            'prompt'         => (string) $row['prompt'],
            'isFlagged'      => !empty($row['is_flagged']),
            'isAnswered'     => $hasSaved,
            'isLocked'       => $isLocked,
        ];

        $correctChoiceId = null;
        $correctAnswerText = '';
        $userAnswerText = '';
        $isCorrect = false;
        $aliases = [];

        if ($qType === 'mcq') {
            $choiceStmt->execute([':ai' => $row['attempt_item_id']]);
            $choiceRows = $choiceStmt->fetchAll();
            $publicChoices = [];
            $publicOptions = [];
            $selectedIndex = null;

            foreach ($choiceRows as $dPos => $c) {
                $cid = (string) $c['choice_id'];
                $ctext = (string) $c['choice_text'];
                $publicChoices[] = ['id' => $cid, 'text' => $ctext];
                $publicOptions[] = $ctext;

                if (!empty($c['is_correct'])) {
                    $correctChoiceId = $cid;
                    $correctAnswerText = $ctext;
                }
                if ($hasSaved && $row['saved_choice_id'] === $cid) {
                    $selectedIndex = $dPos;
                    $userAnswerText = $ctext;
                    $isCorrect = !empty($c['is_correct']);
                }
            }

            $clientQ['choices'] = $publicChoices;
            $clientQ['options'] = $publicOptions;
            if ($hasSaved) {
                $clientQ['selectedChoiceId'] = (string) $row['saved_choice_id'];
                $clientQ['selectedIndex'] = $selectedIndex;
            }
        } else {
            if (!empty($row['aliases_json'])) {
                $dec = json_decode((string) $row['aliases_json'], true);
                if (is_array($dec)) {
                    $aliases = array_values(array_map('strval', $dec));
                }
            }
            $clientQ['caseSensitive'] = !empty($row['case_sensitive']);
            $correctAnswerText = (string) ($row['correct_answer'] ?? '');
            if ($hasSaved) {
                $userAnswerText = (string) ($row['saved_typed_text'] ?? '');
                $clientQ['answerText'] = $userAnswerText;
                $isCorrect = quizite_evaluate_identification_answer(
                    $userAnswerText,
                    $correctAnswerText,
                    $aliases,
                    !empty($row['case_sensitive'])
                );
            }
        }

        if ($hasSaved) {
            $answeredCount++;
            if ($isCorrect) {
                $score++;
            }
            // In Practice mode, return committed feedback for locked items so refresh restores checked state (S09)
            if ($isPractice && $isLocked) {
                $clientQ['feedback'] = [
                    'isCorrect'       => $isCorrect,
                    'userAnswer'      => $userAnswerText,
                    'correctAnswer'   => $correctAnswerText,
                    'acceptedAliases' => $aliases,
                    'correctChoiceId' => $correctChoiceId,
                    'rationale'       => (string) $row['rationale'],
                ];
            }
        }

        $questions[] = $clientQ;
    }

    $total = count($questions);
    $frozenPrefs = [
        'confirmIdentification'  => (bool) ($policy['confirmIdentification'] ?? true),
        'examSecondsPerQuestion' => normalize_exam_seconds_per_question($policy['examSecondsPerQuestion'] ?? 60),
    ];

    return [
        'ok'            => true,
        'attemptId'     => (string) $attempt['id'],
        'status'        => (string) $attempt['status'],
        'mode'          => (string) $attempt['mode'],
        'bankId'        => (string) ($policy['bankId'] ?? $attempt['bank_id']),
        'topic'         => (string) ($policy['topic'] ?? $attempt['topic_filter']),
        'type'          => (string) ($policy['type'] ?? 'all'),
        'quickReview'   => !empty($policy['quickReview']),
        'startedAt'     => (string) $attempt['started_at'],
        'score'         => $score,
        'total'         => $total,
        'answeredCount' => $answeredCount,
        'blankCount'    => max(0, $total - $answeredCount),
        'preferences'   => $frozenPrefs,
        'questions'     => $questions,
    ];
}

/**
 * Evaluate and persist an answer against the attempt item's pinned revision & choice identity (B08/B09).
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function quizite_grade_attempt_item(PDO $pdo, string $attemptId, array $input): array
{
    $aStmt = $pdo->prepare('SELECT id, mode, status FROM attempts WHERE id = :id LIMIT 1');
    $aStmt->execute([':id' => $attemptId]);
    $attempt = $aStmt->fetch();
    if ($attempt === false) {
        return ['ok' => false, 'httpStatus' => 404, 'error' => 'Active attempt not found.'];
    }
    if ($attempt['status'] !== 'active') {
        return ['ok' => false, 'httpStatus' => 409, 'code' => 'ATTEMPT_CLOSED', 'error' => 'This attempt is already closed.'];
    }

    $attemptItemId = trim((string) ($input['attemptItemId'] ?? ''));
    $questionId = isset($input['questionId']) ? (int) $input['questionId'] : 0;

    if ($attemptItemId !== '') {
        $itemStmt = $pdo->prepare(
            'SELECT ai.id AS attempt_item_id, ai.ordinal, ai.question_id AS question_uid, ai.revision_id,
                    q.legacy_source_id, r.q_type, r.prompt, r.correct_answer, r.aliases_json, r.case_sensitive, r.rationale
             FROM attempt_items ai
             JOIN questions q ON q.id = ai.question_id
             JOIN question_revisions r ON r.id = ai.revision_id
             WHERE ai.attempt_id = :aid AND ai.id = :aiid
             LIMIT 1'
        );
        $itemStmt->execute([':aid' => $attemptId, ':aiid' => $attemptItemId]);
    } else {
        $itemStmt = $pdo->prepare(
            'SELECT ai.id AS attempt_item_id, ai.ordinal, ai.question_id AS question_uid, ai.revision_id,
                    q.legacy_source_id, r.q_type, r.prompt, r.correct_answer, r.aliases_json, r.case_sensitive, r.rationale
             FROM attempt_items ai
             JOIN questions q ON q.id = ai.question_id
             JOIN question_revisions r ON r.id = ai.revision_id
             WHERE ai.attempt_id = :aid AND (q.legacy_source_id = :qid OR (q.legacy_source_id IS NULL AND ai.ordinal + 1 = :qid2))
             LIMIT 1'
        );
        $itemStmt->execute([':aid' => $attemptId, ':qid' => $questionId, ':qid2' => $questionId]);
    }

    $item = $itemStmt->fetch();
    if ($item === false) {
        return ['ok' => false, 'httpStatus' => 404, 'error' => 'Invalid question for current attempt.'];
    }

    $resolvedItemId = (string) $item['attempt_item_id'];
    $resolvedLegacyId = $item['legacy_source_id'] !== null ? (int) $item['legacy_source_id'] : ((int) $item['ordinal'] + 1);
    $isPractice = ($attempt['mode'] !== 'exam');

    // Check existing response & Practice lock (S09)
    $existingStmt = $pdo->prepare('SELECT * FROM attempt_responses WHERE attempt_item_id = :ai LIMIT 1');
    $existingStmt->execute([':ai' => $resolvedItemId]);
    $existingResp = $existingStmt->fetch();

    if ($existingResp !== false && !empty($existingResp['is_locked'])) {
        return [
            'ok'         => false,
            'httpStatus' => 409,
            'code'       => 'RESPONSE_LOCKED',
            'error'      => 'This practice answer is already checked and locked.',
        ];
    }

    $qType = ($item['q_type'] === 'identification') ? 'identification' : 'mcq';
    $isCorrect = false;
    $userAnswerLabel = '';
    $correctAnswerLabel = '';
    $selectedChoiceId = null;
    $correctChoiceId = null;
    $typedTextToSave = null;
    $aliases = [];

    if ($qType === 'mcq') {
        $choiceStmt = $pdo->prepare(
            'SELECT aic.display_ordinal, qc.id AS choice_id, qc.choice_text, qc.is_correct
             FROM attempt_item_choices aic
             JOIN question_choices qc ON qc.id = aic.choice_id
             WHERE aic.attempt_item_id = :ai
             ORDER BY aic.display_ordinal ASC'
        );
        $choiceStmt->execute([':ai' => $resolvedItemId]);
        $choices = $choiceStmt->fetchAll();

        $byChoiceId = [];
        $byDisplayOrd = [];
        foreach ($choices as $c) {
            $cid = (string) $c['choice_id'];
            $byChoiceId[$cid] = $c;
            $byDisplayOrd[(int) $c['display_ordinal']] = $c;
            if (!empty($c['is_correct'])) {
                $correctChoiceId = $cid;
                $correctAnswerLabel = (string) $c['choice_text'];
            }
        }

        $chosenRow = null;
        $submittedChoiceId = trim((string) ($input['choiceId'] ?? ''));
        if ($submittedChoiceId !== '' && isset($byChoiceId[$submittedChoiceId])) {
            $chosenRow = $byChoiceId[$submittedChoiceId];
        } elseif (isset($input['selectedIndex']) && is_numeric($input['selectedIndex'])) {
            $idx = (int) $input['selectedIndex'];
            if (isset($byDisplayOrd[$idx])) {
                $chosenRow = $byDisplayOrd[$idx];
            }
        }

        if ($chosenRow === null) {
            return ['ok' => false, 'httpStatus' => 422, 'error' => 'Please select a valid option.'];
        }

        $selectedChoiceId = (string) $chosenRow['choice_id'];
        $userAnswerLabel = (string) $chosenRow['choice_text'];
        $isCorrect = !empty($chosenRow['is_correct']);
    } else {
        $rawAnswer = isset($input['answerText']) ? (string) $input['answerText'] : '';
        $trimmed = trim($rawAnswer);
        if ($trimmed === '') {
            return ['ok' => false, 'httpStatus' => 422, 'error' => 'Please enter an identification answer.'];
        }

        $aliases = [];
        if (!empty($item['aliases_json'])) {
            $dec = json_decode((string) $item['aliases_json'], true);
            if (is_array($dec)) {
                $aliases = array_values(array_map('strval', $dec));
            }
        }

        $correctAnswerLabel = (string) ($item['correct_answer'] ?? '');
        $isCorrect = quizite_evaluate_identification_answer(
            $trimmed,
            $correctAnswerLabel,
            $aliases,
            !empty($item['case_sensitive'])
        );
        $userAnswerLabel = $trimmed;
        $typedTextToSave = $trimmed;
    }

    // Commit answer before returning feedback (S09)
    $now = gmdate('c');
    $lockFlag = $isPractice ? 1 : 0;

    $pdo->beginTransaction();
    try {
        if ($existingResp === false) {
            $pdo->prepare(
                'INSERT INTO attempt_responses (attempt_item_id, choice_id, typed_text, version, is_locked, saved_at)
                 VALUES (:ai, :cid, :txt, 1, :lk, :sa)'
            )->execute([
                ':ai'  => $resolvedItemId,
                ':cid' => $selectedChoiceId,
                ':txt' => $typedTextToSave,
                ':lk'  => $lockFlag,
                ':sa'  => $now,
            ]);
        } else {
            $pdo->prepare(
                'UPDATE attempt_responses
                 SET choice_id = :cid, typed_text = :txt, version = version + 1, is_locked = :lk, saved_at = :sa
                 WHERE attempt_item_id = :ai'
            )->execute([
                ':cid' => $selectedChoiceId,
                ':txt' => $typedTextToSave,
                ':lk'  => $lockFlag,
                ':sa'  => $now,
                ':ai'  => $resolvedItemId,
            ]);
        }

        $pdo->prepare('UPDATE attempts SET updated_at = :u WHERE id = :id')
            ->execute([':u' => $now, ':id' => $attemptId]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // Recompute authoritative counts from persisted responses
    $snapshot = quizite_load_attempt($pdo, $attemptId);
    $score = (int) ($snapshot['score'] ?? 0);
    $total = (int) ($snapshot['total'] ?? 0);
    $answeredCount = (int) ($snapshot['answeredCount'] ?? 0);

    return [
        'ok'               => true,
        'attemptId'        => $attemptId,
        'attemptItemId'    => $resolvedItemId,
        'questionId'       => $resolvedLegacyId,
        'questionUid'      => (string) $item['question_uid'],
        'isCorrect'        => $isCorrect,
        'isLocked'         => ($lockFlag === 1),
        'selectedChoiceId' => $selectedChoiceId,
        'correctChoiceId'  => $correctChoiceId,
        'userAnswer'       => $userAnswerLabel,
        'correctAnswer'    => $correctAnswerLabel,
        'acceptedAliases'  => $aliases,
        'rationale'        => (string) $item['rationale'],
        'score'            => $score,
        'total'            => $total,
        'answeredCount'    => $answeredCount,
        'blankCount'       => max(0, $total - $answeredCount),
    ];
}

/**
 * Atomically compute and store one durable result per attempt (S12 / S13).
 * Reopening or finishing a closed attempt returns its existing stored result without duplication.
 *
 * @return array<string, mixed>
 */
function quizite_finish_attempt(
    PDO $pdo,
    string $attemptId,
    int $secondsElapsed,
    string $closeReason = 'manual'
): array {
    $pdo->beginTransaction();
    try {
        $aStmt = $pdo->prepare('SELECT * FROM attempts WHERE id = :id LIMIT 1');
        $aStmt->execute([':id' => $attemptId]);
        $attempt = $aStmt->fetch();
        if ($attempt === false) {
            $pdo->rollBack();
            return ['ok' => false, 'httpStatus' => 404, 'error' => 'Attempt not found.'];
        }

        // Idempotent: if result already stored, return it unchanged
        $resStmt = $pdo->prepare('SELECT * FROM attempt_results WHERE attempt_id = :id LIMIT 1');
        $resStmt->execute([':id' => $attemptId]);
        $existingResult = $resStmt->fetch();
        if ($existingResult !== false) {
            $pdo->commit();
            return [
                'ok'   => true,
                'run'  => quizite_format_result_record($attempt, $existingResult),
                'runs' => quizite_list_all_results($pdo),
            ];
        }

        $itemsStmt = $pdo->prepare(
            'SELECT
                ai.id AS attempt_item_id,
                ai.ordinal,
                ai.question_id AS question_uid,
                ai.revision_id,
                q.legacy_source_id,
                r.revision_number,
                r.topic,
                r.q_type,
                r.prompt,
                r.correct_answer,
                r.aliases_json,
                r.case_sensitive,
                r.rationale,
                resp.choice_id AS saved_choice_id,
                resp.typed_text AS saved_typed_text,
                resp.saved_at AS response_saved_at
             FROM attempt_items ai
             JOIN questions q ON q.id = ai.question_id
             JOIN question_revisions r ON r.id = ai.revision_id
             LEFT JOIN attempt_responses resp ON resp.attempt_item_id = ai.id
             WHERE ai.attempt_id = :aid
             ORDER BY ai.ordinal ASC'
        );
        $itemsStmt->execute([':aid' => $attemptId]);
        $items = $itemsStmt->fetchAll();

        $choiceStmt = $pdo->prepare(
            'SELECT id, choice_text, is_correct FROM question_choices WHERE revision_id = :rid ORDER BY ordinal ASC'
        );

        $correctCount = 0;
        $wrongCount = 0;
        $blankCount = 0;
        $missed = [];
        $itemBreakdown = [];

        foreach ($items as $row) {
            $qType = ($row['q_type'] === 'identification') ? 'identification' : 'mcq';
            $legacyId = $row['legacy_source_id'] !== null ? (int) $row['legacy_source_id'] : ((int) $row['ordinal'] + 1);
            $hasSaved = ($row['response_saved_at'] !== null);
            $correctText = '';
            $userText = '';
            $status = 'blank';

            if ($qType === 'mcq') {
                $choiceStmt->execute([':rid' => $row['revision_id']]);
                $choices = $choiceStmt->fetchAll();
                foreach ($choices as $c) {
                    if (!empty($c['is_correct'])) {
                        $correctText = (string) $c['choice_text'];
                    }
                    if ($hasSaved && $row['saved_choice_id'] === $c['id']) {
                        $userText = (string) $c['choice_text'];
                        $status = !empty($c['is_correct']) ? 'correct' : 'wrong';
                    }
                }
            } else {
                $aliases = [];
                if (!empty($row['aliases_json'])) {
                    $dec = json_decode((string) $row['aliases_json'], true);
                    if (is_array($dec)) {
                        $aliases = array_values(array_map('strval', $dec));
                    }
                }
                $correctText = (string) ($row['correct_answer'] ?? '');
                if ($hasSaved) {
                    $userText = (string) ($row['saved_typed_text'] ?? '');
                    $isRight = quizite_evaluate_identification_answer(
                        $userText,
                        $correctText,
                        $aliases,
                        !empty($row['case_sensitive'])
                    );
                    $status = $isRight ? 'correct' : 'wrong';
                }
            }

            if ($status === 'correct') {
                $correctCount++;
            } elseif ($status === 'wrong') {
                $wrongCount++;
            } else {
                $blankCount++;
            }

            $detail = [
                'questionId'     => $legacyId,
                'questionUid'    => (string) $row['question_uid'],
                'revisionId'     => (string) $row['revision_id'],
                'revisionNumber' => (int) $row['revision_number'],
                'topic'          => (string) $row['topic'],
                'prompt'         => (string) $row['prompt'],
                'status'         => $status,
                'userAnswer'     => $status === 'blank' ? '(Blank)' : $userText,
                'correctAnswer'  => $correctText,
                'rationale'      => (string) $row['rationale'],
            ];
            $itemBreakdown[] = $detail;

            if ($status !== 'correct') {
                $missed[] = $detail;
            }
        }

        $total = count($items);
        $accuracy = $total > 0 ? (int) round(($correctCount / $total) * 100) : 0;
        $cleanSweep = ($total > 0 && $correctCount === $total);
        $closedAt = gmdate('c');
        $elapsed = max(0, $secondsElapsed);

        $policy = json_decode((string) $attempt['policy_json'], true);
        if (!is_array($policy)) {
            $policy = [];
        }

        $summaryPayload = [
            'bankId'     => (string) ($policy['bankId'] ?? $attempt['bank_id']),
            'topic'      => (string) ($policy['topic'] ?? $attempt['topic_filter']),
            'accuracy'   => $accuracy,
            'cleanSweep' => $cleanSweep,
            'missed'     => $missed,
            'items'      => $itemBreakdown,
        ];

        $pdo->prepare(
            'INSERT INTO attempt_results
                (attempt_id, closed_at, close_reason, correct_count, wrong_count, blank_count, score_points, total_points, seconds_elapsed, summary_json)
             VALUES
                (:aid, :cl, :cr, :cc, :wc, :bc, :sp, :tp, :se, :sj)'
        )->execute([
            ':aid' => $attemptId,
            ':cl'  => $closedAt,
            ':cr'  => $closeReason,
            ':cc'  => $correctCount,
            ':wc'  => $wrongCount,
            ':bc'  => $blankCount,
            ':sp'  => $correctCount,
            ':tp'  => $total,
            ':se'  => $elapsed,
            ':sj'  => json_encode($summaryPayload, JSON_UNESCAPED_UNICODE),
        ]);

        $pdo->prepare("UPDATE attempts SET status = 'closed', updated_at = :u WHERE id = :id")
            ->execute([':u' => $closedAt, ':id' => $attemptId]);

        $resStmt->execute([':id' => $attemptId]);
        $storedResult = $resStmt->fetch();

        $pdo->commit();

        return [
            'ok'   => true,
            'run'  => quizite_format_result_record($attempt, $storedResult),
            'runs' => quizite_list_all_results($pdo),
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Format a persisted attempt + attempt_results row into the unified Quizite run shape.
 *
 * @param array<string, mixed> $attempt
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function quizite_format_result_record(array $attempt, array $result): array
{
    $summary = json_decode((string) ($result['summary_json'] ?? '{}'), true);
    if (!is_array($summary)) {
        $summary = [];
    }
    $total = (int) ($result['total_points'] ?? 0);
    $score = (int) ($result['score_points'] ?? 0);
    $accuracy = isset($summary['accuracy'])
        ? (int) $summary['accuracy']
        : ($total > 0 ? (int) round(($score / $total) * 100) : 0);

    return [
        'attemptId'      => (string) $attempt['id'],
        'bankId'         => (string) ($summary['bankId'] ?? $attempt['bank_id']),
        'mode'           => (string) $attempt['mode'],
        'topic'          => (string) ($summary['topic'] ?? $attempt['topic_filter']),
        'score'          => $score,
        'total'          => $total,
        'correctCount'   => (int) ($result['correct_count'] ?? $score),
        'wrongCount'     => (int) ($result['wrong_count'] ?? 0),
        'blankCount'     => (int) ($result['blank_count'] ?? 0),
        'accuracy'       => $accuracy,
        'cleanSweep'     => (bool) ($summary['cleanSweep'] ?? ($total > 0 && $score === $total)),
        'secondsElapsed' => (int) ($result['seconds_elapsed'] ?? 0),
        'closeReason'    => (string) ($result['close_reason'] ?? 'manual'),
        'missed'         => isset($summary['missed']) && is_array($summary['missed']) ? $summary['missed'] : [],
        'recordedAt'     => (string) ($result['closed_at'] ?? ''),
    ];
}

/**
 * List all saved durable v1 results newest-first.
 *
 * @return list<array<string, mixed>>
 */
function quizite_list_all_results(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT a.id, a.bank_id, a.mode, a.topic_filter,
                r.closed_at, r.close_reason, r.correct_count, r.wrong_count, r.blank_count,
                r.score_points, r.total_points, r.seconds_elapsed, r.summary_json
         FROM attempts a
         JOIN attempt_results r ON r.attempt_id = a.id
         ORDER BY r.closed_at DESC'
    )->fetchAll();

    $out = [];
    foreach ($rows as $row) {
        $out[] = quizite_format_result_record($row, $row);
    }
    return $out;
}

/**
 * Clear stored closed attempts/results from the v1 database without touching banks or questions.
 */
function quizite_clear_v1_results(PDO $pdo): bool
{
    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM attempt_results');
        $pdo->exec("DELETE FROM attempts WHERE status = 'closed'");
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return false;
    }
}
