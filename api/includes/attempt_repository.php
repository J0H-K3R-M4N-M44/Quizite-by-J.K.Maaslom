<?php
declare(strict_types=1);

/**
 * Quizite B08–B12 Attempt Repository:
 *   - B08: Eligibility filtering (excluding drafts & archived), insufficient/zero-match responses,
 *          Quick Review, frozen attempt plan (pinned revision_id + shuffled choice_id order)
 *   - B09: Revision-pinned grading by choice identity, alias/case-sensitive identification rules,
 *          locked Practice feedback after commit, and S13 scoring
 *   - B10: Operation receipts (prior replay checked before expiry/version), optimistic response
 *          versioning (HTTP 409 STALE_VERSION), and atomic write transactions
 *   - B11: Timed Exam mode (server-authoritative deadline_at, item flagging, unrestricted revisions
 *          before deadline, strict zero-key/zero-score live Exam privacy)
 *   - B12: Atomic single-result closure (idempotent across double-submit, lost-reply replay, and
 *          expiry races), auto-finalization on expired reopen, and durable session resume/abandon
 */

/**
 * Compute a deterministic canonical SHA-256 hash for an idempotent operation payload (B10/T16).
 *
 * @param array<string, mixed> $payload
 */
function quizite_request_hash(array $payload): string
{
    ksort($payload);
    return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE));
}

/**
 * Check operation_receipts BEFORE expiry or version validation so a lost-reply replay
 * recovers the original committed acknowledgement without another write (B10/T16).
 *
 * @return array<string, mixed>|null
 */
function quizite_lookup_receipt(
    PDO $pdo,
    string $operationId,
    string $entityType,
    string $entityId,
    string $requestHash
): ?array {
    if ($operationId === '') {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT entity_type, entity_id, request_hash, outcome_json
         FROM operation_receipts
         WHERE operation_id = :oid
         LIMIT 1'
    );
    $stmt->execute([':oid' => $operationId]);
    $row = $stmt->fetch();
    if ($row === false) {
        return null;
    }

    if (
        (string) $row['entity_type'] !== $entityType
        || (string) $row['entity_id'] !== $entityId
        || (string) $row['request_hash'] !== $requestHash
    ) {
        return [
            'ok'         => false,
            'httpStatus' => 409,
            'code'       => 'OPERATION_CONFLICT',
            'error'      => 'This operation ID was already used for a different request.',
        ];
    }

    $decoded = json_decode((string) $row['outcome_json'], true);
    if (!is_array($decoded)) {
        return null;
    }

    $decoded['replayed'] = true;
    $decoded['operationId'] = $operationId;
    return $decoded;
}

/**
 * Persist an operation receipt inside the caller's active write transaction (B10/T16).
 *
 * @param array<string, mixed> $outcome
 */
function quizite_store_receipt(
    PDO $pdo,
    string $operationId,
    string $entityType,
    string $entityId,
    string $requestHash,
    array $outcome,
    string $createdAt
): void {
    if ($operationId === '') {
        return;
    }

    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $json = (string) json_encode($outcome, JSON_UNESCAPED_UNICODE);

    if ($driver === 'mysql') {
        $sql = 'INSERT IGNORE INTO operation_receipts (operation_id, entity_type, entity_id, request_hash, outcome_json, created_at)
                VALUES (:oid, :et, :eid, :rh, :oj, :ca)';
    } else {
        $sql = 'INSERT OR IGNORE INTO operation_receipts (operation_id, entity_type, entity_id, request_hash, outcome_json, created_at)
                VALUES (:oid, :et, :eid, :rh, :oj, :ca)';
    }

    $pdo->prepare($sql)->execute([
        ':oid' => $operationId,
        ':et'  => $entityType,
        ':eid' => $entityId,
        ':rh'  => $requestHash,
        ':oj'  => $json,
        ':ca'  => $createdAt,
    ]);
}

/**
 * Return true iff an Exam attempt has reached or passed its authoritative server deadline (S11/T11).
 * Strict rule: serverNow >= deadlineAt => expired (e.g., 09:09:59 ok; 09:10:00 and 09:10:01 expired).
 *
 * @param array<string, mixed> $attempt
 */
function quizite_is_attempt_expired(array $attempt, int $nowTs): bool
{
    if (($attempt['mode'] ?? '') !== 'exam') {
        return false;
    }
    $deadlineTs = quizite_parse_utc_ts(isset($attempt['deadline_at']) ? (string) $attempt['deadline_at'] : null);
    if ($deadlineTs === null) {
        return false;
    }
    return $nowTs >= $deadlineTs;
}

/**
 * Compute remaining seconds for an active Exam attempt on the authoritative server clock.
 *
 * @param array<string, mixed> $attempt
 */
function quizite_remaining_seconds(array $attempt, int $nowTs): ?int
{
    if (($attempt['mode'] ?? '') !== 'exam') {
        return null;
    }
    $deadlineTs = quizite_parse_utc_ts(isset($attempt['deadline_at']) ? (string) $attempt['deadline_at'] : null);
    if ($deadlineTs === null) {
        return null;
    }
    return max(0, $deadlineTs - $nowTs);
}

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
 * Find the active attempt ID to resume (session-preferred, then durable DB lookup across restarts, S16/T18/T19).
 */
function quizite_find_resumable_attempt_id(PDO $pdo, ?string $sessionAttemptId = null): ?string
{
    if ($sessionAttemptId !== null && trim($sessionAttemptId) !== '') {
        $stmt = $pdo->prepare('SELECT id, status FROM attempts WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => trim($sessionAttemptId)]);
        $row = $stmt->fetch();
        if ($row !== false && (string) $row['status'] === 'active') {
            return (string) $row['id'];
        }
    }

    $row = $pdo->query(
        "SELECT id FROM attempts WHERE status = 'active' ORDER BY updated_at DESC LIMIT 1"
    )->fetch();

    return ($row !== false && !empty($row['id'])) ? (string) $row['id'] : null;
}

/**
 * Create and persist a frozen attempt with pinned revisions, shuffled choice identities,
 * and (in Exam mode) a server-authoritative deadline_at (B08/B11).
 *
 * @param array<string, mixed> $input
 * @param array<string, mixed> $preferences
 * @return array<string, mixed>
 */
function quizite_create_attempt(PDO $pdo, array $input, array $preferences): array
{
    $quickReview = !empty($input['quickReview']);
    $sourceAttemptId = isset($input['sourceAttemptId']) ? trim((string) $input['sourceAttemptId']) : '';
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

    $isRetry = ($sourceAttemptId !== '' || $topic === 'missed');
    $retryPlan = null;

    if ($isRetry) {
        $mode = 'practice';
        if ($sourceAttemptId !== '') {
            $topic = 'missed';
        }
        $retryPlan = quizite_prepare_retry_plan(
            $pdo,
            $sourceAttemptId !== '' ? $sourceAttemptId : null,
            ['bankId' => $sourceAttemptId !== '' ? 'all' : $bankId, 'type' => $type]
        );
        if (empty($retryPlan['ok'])) {
            return $retryPlan;
        }
        if ($sourceAttemptId !== '' && !empty($retryPlan['sourceBankId'])) {
            $bankId = (string) $retryPlan['sourceBankId'];
        }
        $eligible = $retryPlan['eligibleQuestions'] ?? [];
    } else {
        $eligible = quizite_select_eligible_questions($pdo, [
            'bankId' => $bankId,
            'topic'  => $topic,
            'type'   => $type,
        ]);
    }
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
        if ($isRetry && is_array($retryPlan)) {
            $excludedCount = (int) ($retryPlan['excludedCount'] ?? 0);
            $msg = $excludedCount > 0
                ? "None of the {$excludedCount} missed item(s) are currently eligible (all archived or unpublished). Open Library to review or restore items."
                : 'No previously missed questions found yet. Complete a run with missed items first.';
            return [
                'ok'             => false,
                'httpStatus'     => 200,
                'code'           => 'ZERO_MATCHES',
                'eligibleCount'  => 0,
                'excludedCount'  => $excludedCount,
                'excludedItems'  => $retryPlan['excludedItems'] ?? [],
                'suggestLibrary' => ($excludedCount > 0),
                'requestedCount' => $requestedCount,
                'error'          => $msg,
            ];
        }
        return [
            'ok'             => false,
            'httpStatus'     => 200,
            'code'           => 'ZERO_MATCHES',
            'eligibleCount'  => 0,
            'requestedCount' => $requestedCount,
            'error'          => 'No published questions match your current filters. Reset filters to see available items.',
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
    $startedTs = quizite_now_ts();
    $now = quizite_iso_from_ts($startedTs);
    $examSecPerQ = normalize_exam_seconds_per_question($preferences['examSecondsPerQuestion'] ?? 60);
    $examTotalSeconds = ($mode === 'exam') ? (count($shuffled) * $examSecPerQ) : null;
    $deadlineAt = ($mode === 'exam' && $examTotalSeconds !== null)
        ? quizite_iso_from_ts($startedTs + $examTotalSeconds)
        : null;

    $frozenPolicy = [
        'mode'                   => $mode,
        'bankId'                 => $bankId,
        'topic'                  => $topic,
        'type'                   => $type,
        'quickReview'            => $quickReview,
        'isRetry'                => $isRetry,
        'sourceAttemptId'        => $sourceAttemptId !== '' ? $sourceAttemptId : null,
        'retryRevisionPolicy'    => $isRetry ? 'current_published_with_preview' : null,
        'editedSinceSourceCount' => is_array($retryPlan) ? (int) ($retryPlan['editedCount'] ?? 0) : 0,
        'confirmIdentification'  => !empty($preferences['confirmIdentification']),
        'examSecondsPerQuestion' => $examSecPerQ,
        'examTotalSeconds'       => $examTotalSeconds,
    ];

    // Auto-finalize any already-expired active Exam before superseding prior unfinished attempts (S11/S16)
    $priorActiveRows = $pdo->query("SELECT id, mode, deadline_at FROM attempts WHERE status = 'active'")->fetchAll();
    foreach ($priorActiveRows as $priorRow) {
        if (quizite_is_attempt_expired($priorRow, $startedTs)) {
            quizite_finish_attempt($pdo, (string) $priorRow['id'], 0, 'expired');
        }
    }

    quizite_with_write_tx($pdo, static function (PDO $tx) use (
        $attemptId,
        $bankId,
        $shuffled,
        $mode,
        $topic,
        $now,
        $deadlineAt,
        $frozenPolicy,
        $sourceAttemptId,
        $forceKeyPosition,
        &$rngState
    ): void {
        // Keep at most one active resumable attempt in the local workspace
        $tx->prepare("UPDATE attempts SET status = 'abandoned', updated_at = :u WHERE status = 'active'")
            ->execute([':u' => $now]);

        $anchorBankId = ($bankId === 'all') ? (string) $shuffled[0]['bankId'] : $bankId;

        $tx->prepare(
            'INSERT INTO attempts (id, bank_id, mode, topic_filter, status, started_at, deadline_at, policy_json, source_attempt_id, created_at, updated_at)
             VALUES (:id, :b, :m, :tf, :st, :sa, :dl, :pol, :src, :c, :u)'
        )->execute([
            ':id'  => $attemptId,
            ':b'   => $anchorBankId,
            ':m'   => $mode,
            ':tf'  => $topic,
            ':st'  => 'active',
            ':sa'  => $now,
            ':dl'  => $deadlineAt,
            ':pol' => json_encode($frozenPolicy, JSON_UNESCAPED_UNICODE),
            ':src' => $sourceAttemptId !== '' ? $sourceAttemptId : null,
            ':c'   => $now,
            ':u'   => $now,
        ]);

        $itemStmt = $tx->prepare(
            'INSERT INTO attempt_items (id, attempt_id, ordinal, question_id, revision_id, is_flagged, available_points)
             VALUES (:id, :a, :ord, :qid, :rid, 0, 1)'
        );
        $choiceStmt = $tx->prepare(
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
    });

    $loaded = quizite_load_attempt($pdo, $attemptId);
    if ($loaded === null) {
        throw new RuntimeException('Failed to reload newly created attempt.');
    }

    return $loaded;
}

/**
 * Reload an existing attempt with frozen items, choice order, responses, flags, versions, and deadline.
 * - If an active Exam attempt has passed its server deadline, atomically auto-finalizes once and returns its result (S11/S16/T19).
 * - If already closed, returns the existing stored single result without adding time or creating a new attempt (T19).
 * - In active Exam mode, strictly omits keys, rationales, correctness, and running scores (S10/S24/Q03/T30).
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

    $nowTs = quizite_now_ts();
    $serverNow = quizite_iso_from_ts($nowTs);
    $status = (string) $attempt['status'];

    if ($status === 'abandoned') {
        return [
            'ok'        => true,
            'attemptId' => (string) $attempt['id'],
            'status'    => 'abandoned',
            'serverNow' => $serverNow,
        ];
    }

    // Auto-finalize active Exam attempts that expired while disconnected/closed (S11/S16/T19)
    if ($status === 'active' && quizite_is_attempt_expired($attempt, $nowTs)) {
        $finalized = quizite_finish_attempt($pdo, $attemptId, 0, 'expired');
        return [
            'ok'          => true,
            'attemptId'   => (string) $attempt['id'],
            'status'      => 'closed',
            'expired'     => true,
            'closeReason' => (string) ($finalized['run']['closeReason'] ?? 'expired'),
            'run'         => $finalized['run'] ?? null,
            'serverNow'   => $serverNow,
        ];
    }

    if ($status === 'closed') {
        $resStmt = $pdo->prepare('SELECT * FROM attempt_results WHERE attempt_id = :id LIMIT 1');
        $resStmt->execute([':id' => $attemptId]);
        $existingResult = $resStmt->fetch();
        $formatted = $existingResult !== false ? quizite_format_result_record($attempt, $existingResult) : null;
        return [
            'ok'          => true,
            'attemptId'   => (string) $attempt['id'],
            'status'      => 'closed',
            'expired'     => ($existingResult !== false && (string) $existingResult['close_reason'] === 'expired'),
            'closeReason' => $existingResult !== false ? (string) $existingResult['close_reason'] : 'manual',
            'run'         => $formatted,
            'serverNow'   => $serverNow,
        ];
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
    $flaggedCount = 0;
    $isPractice = ($attempt['mode'] !== 'exam');

    foreach ($rows as $row) {
        $qType = ($row['q_type'] === 'identification') ? 'identification' : 'mcq';
        $ordinal = (int) $row['ordinal'];
        $legacyId = $row['legacy_source_id'] !== null ? (int) $row['legacy_source_id'] : ($ordinal + 1);
        $hasSaved = ($row['response_saved_at'] !== null);
        $isLocked = !empty($row['response_locked']);
        $isFlagged = !empty($row['is_flagged']);
        if ($isFlagged) {
            $flaggedCount++;
        }

        $clientQ = [
            'id'              => $legacyId,
            'attemptItemId'   => (string) $row['attempt_item_id'],
            'ordinal'         => $ordinal,
            'questionUid'     => (string) $row['question_uid'],
            'revisionId'      => (string) $row['revision_id'],
            'revisionNumber'  => (int) $row['revision_number'],
            'topic'           => (string) $row['topic'],
            'type'            => $qType,
            'prompt'          => (string) $row['prompt'],
            'isFlagged'       => $isFlagged,
            'isAnswered'      => $hasSaved,
            'isLocked'        => $isLocked,
            'responseVersion' => $hasSaved ? (int) $row['response_version'] : 0,
            'savedAt'         => $hasSaved ? (string) $row['response_saved_at'] : null,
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

                if ($isPractice && !empty($c['is_correct'])) {
                    $correctChoiceId = $cid;
                    $correctAnswerText = $ctext;
                }
                if ($hasSaved && $row['saved_choice_id'] === $cid) {
                    $selectedIndex = $dPos;
                    $userAnswerText = $ctext;
                    if ($isPractice) {
                        $isCorrect = !empty($c['is_correct']);
                    }
                }
            }

            $clientQ['choices'] = $publicChoices;
            $clientQ['options'] = $publicOptions;
            if ($hasSaved) {
                $clientQ['selectedChoiceId'] = (string) $row['saved_choice_id'];
                $clientQ['selectedIndex'] = $selectedIndex;
            }
        } else {
            $clientQ['caseSensitive'] = !empty($row['case_sensitive']);
            if ($hasSaved) {
                $userAnswerText = (string) ($row['saved_typed_text'] ?? '');
                $clientQ['answerText'] = $userAnswerText;
            }
            if ($isPractice) {
                if (!empty($row['aliases_json'])) {
                    $dec = json_decode((string) $row['aliases_json'], true);
                    if (is_array($dec)) {
                        $aliases = array_values(array_map('strval', $dec));
                    }
                }
                $correctAnswerText = (string) ($row['correct_answer'] ?? '');
                if ($hasSaved) {
                    $isCorrect = quizite_evaluate_identification_answer(
                        $userAnswerText,
                        $correctAnswerText,
                        $aliases,
                        !empty($row['case_sensitive'])
                    );
                }
            }
        }

        if ($hasSaved) {
            $answeredCount++;
            if ($isPractice && $isCorrect) {
                $score++;
            }
            // In Practice mode ONLY, return committed feedback for locked items so refresh restores checked state (S09)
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

    $payload = [
        'ok'               => true,
        'attemptId'        => (string) $attempt['id'],
        'status'           => 'active',
        'mode'             => (string) $attempt['mode'],
        'bankId'           => (string) ($policy['bankId'] ?? $attempt['bank_id']),
        'topic'            => (string) ($policy['topic'] ?? $attempt['topic_filter']),
        'type'             => (string) ($policy['type'] ?? 'all'),
        'quickReview'      => !empty($policy['quickReview']),
        'isRetry'          => !empty($policy['isRetry']) || !empty($attempt['source_attempt_id']),
        'sourceAttemptId'  => !empty($attempt['source_attempt_id'])
            ? (string) $attempt['source_attempt_id']
            : (isset($policy['sourceAttemptId']) && $policy['sourceAttemptId'] !== '' ? (string) $policy['sourceAttemptId'] : null),
        'startedAt'        => (string) $attempt['started_at'],
        'deadlineAt'       => $attempt['deadline_at'] !== null ? (string) $attempt['deadline_at'] : null,
        'serverNow'        => $serverNow,
        'remainingSeconds' => quizite_remaining_seconds($attempt, $nowTs),
        'examTotalSeconds' => isset($policy['examTotalSeconds']) ? (int) $policy['examTotalSeconds'] : null,
        'total'            => $total,
        'answeredCount'    => $answeredCount,
        'blankCount'       => max(0, $total - $answeredCount),
        'flaggedCount'     => $flaggedCount,
        'preferences'      => $frozenPrefs,
        'questions'        => $questions,
    ];

    // Live Exam responses strictly omit running score (S10/S24/Q03/T30)
    if ($isPractice) {
        $payload['score'] = $score;
    }

    return $payload;
}

/**
 * Deliberately abandon an active attempt after explicit user confirmation ("Start over", S16/T18).
 * If an Exam attempt has already expired on the server clock, auto-finalizes instead of discarding.
 *
 * @return array<string, mixed>
 */
function quizite_abandon_attempt(PDO $pdo, string $attemptId): array
{
    $aStmt = $pdo->prepare('SELECT * FROM attempts WHERE id = :id LIMIT 1');
    $aStmt->execute([':id' => $attemptId]);
    $attempt = $aStmt->fetch();
    if ($attempt === false) {
        return ['ok' => false, 'httpStatus' => 404, 'error' => 'Attempt not found.'];
    }

    $nowTs = quizite_now_ts();
    $now = quizite_iso_from_ts($nowTs);

    if ((string) $attempt['status'] === 'active' && quizite_is_attempt_expired($attempt, $nowTs)) {
        $finalized = quizite_finish_attempt($pdo, $attemptId, 0, 'expired');
        return [
            'ok'          => true,
            'abandoned'   => false,
            'expired'     => true,
            'closeReason' => 'expired',
            'run'         => $finalized['run'] ?? null,
        ];
    }

    if ((string) $attempt['status'] !== 'active') {
        return ['ok' => true, 'abandoned' => false, 'status' => (string) $attempt['status']];
    }

    quizite_with_write_tx($pdo, static function (PDO $tx) use ($attemptId, $now): void {
        $tx->prepare("UPDATE attempts SET status = 'abandoned', updated_at = :u WHERE id = :id AND status = 'active'")
            ->execute([':u' => $now, ':id' => $attemptId]);
    });

    return ['ok' => true, 'abandoned' => true, 'attemptId' => $attemptId];
}

/**
 * Resolve an attempt item row by attemptItemId or legacy questionId.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>|false
 */
function quizite_resolve_attempt_item(PDO $pdo, string $attemptId, array $input)
{
    $attemptItemId = trim((string) ($input['attemptItemId'] ?? ''));
    $questionId = isset($input['questionId']) ? (int) $input['questionId'] : 0;

    if ($attemptItemId !== '') {
        $itemStmt = $pdo->prepare(
            'SELECT ai.id AS attempt_item_id, ai.ordinal, ai.question_id AS question_uid, ai.revision_id, ai.is_flagged,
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
            'SELECT ai.id AS attempt_item_id, ai.ordinal, ai.question_id AS question_uid, ai.revision_id, ai.is_flagged,
                    q.legacy_source_id, r.q_type, r.prompt, r.correct_answer, r.aliases_json, r.case_sensitive, r.rationale
             FROM attempt_items ai
             JOIN questions q ON q.id = ai.question_id
             JOIN question_revisions r ON r.id = ai.revision_id
             WHERE ai.attempt_id = :aid AND (q.legacy_source_id = :qid OR (q.legacy_source_id IS NULL AND ai.ordinal + 1 = :qid2))
             LIMIT 1'
        );
        $itemStmt->execute([':aid' => $attemptId, ':qid' => $questionId, ':qid2' => $questionId]);
    }

    return $itemStmt->fetch();
}

/**
 * Evaluate/persist an answer or toggle an item flag (B08–B11):
 *   1. Check operation_receipts FIRST (lost-reply replay succeeds even past deadline, T16).
 *   2. Check authoritative server clock (rejects late Exam edits at/after deadline and auto-finalizes, T11/S14).
 *   3. Check optimistic expectedVersion inside immediate write transaction (rejects stale tab writes with 409 STALE_VERSION, T17).
 *   4. Commit response + receipt atomically; strictly omit keys/scores/rationales in live Exam replies (S10/S24/T30).
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function quizite_grade_attempt_item(PDO $pdo, string $attemptId, array $input): array
{
    $action = strtolower(trim((string) ($input['action'] ?? 'answer')));
    $operationId = trim((string) ($input['operationId'] ?? ''));

    $item = quizite_resolve_attempt_item($pdo, $attemptId, $input);
    if ($item === false) {
        return ['ok' => false, 'httpStatus' => 404, 'error' => 'Invalid question for current attempt.'];
    }

    $resolvedItemId = (string) $item['attempt_item_id'];
    $resolvedLegacyId = $item['legacy_source_id'] !== null ? (int) $item['legacy_source_id'] : ((int) $item['ordinal'] + 1);
    $entityType = ($action === 'flag') ? 'attempt_flag' : 'attempt_response';

    $canonicalPayload = [
        'action'          => $action,
        'attemptId'       => $attemptId,
        'attemptItemId'   => $resolvedItemId,
        'choiceId'        => isset($input['choiceId']) ? trim((string) $input['choiceId']) : null,
        'selectedIndex'   => (isset($input['selectedIndex']) && is_numeric($input['selectedIndex'])) ? (int) $input['selectedIndex'] : null,
        'answerText'      => isset($input['answerText']) ? trim((string) $input['answerText']) : null,
        'isFlagged'       => array_key_exists('isFlagged', $input) ? (bool) $input['isFlagged'] : null,
        'expectedVersion' => (isset($input['expectedVersion']) && $input['expectedVersion'] !== '' && is_numeric($input['expectedVersion']))
            ? (int) $input['expectedVersion']
            : null,
    ];
    $requestHash = quizite_request_hash($canonicalPayload);

    // STEP 1: Check prior successful replay BEFORE expiry or version checks (B10/T16)
    if ($operationId !== '') {
        $replay = quizite_lookup_receipt($pdo, $operationId, $entityType, $resolvedItemId, $requestHash);
        if ($replay !== null) {
            return $replay;
        }
    }

    // STEP 2: Check attempt state & authoritative server clock BEFORE accepting any change (B11/T11/S14)
    $aStmt = $pdo->prepare('SELECT * FROM attempts WHERE id = :id LIMIT 1');
    $aStmt->execute([':id' => $attemptId]);
    $attempt = $aStmt->fetch();
    if ($attempt === false) {
        return ['ok' => false, 'httpStatus' => 404, 'error' => 'Active attempt not found.'];
    }

    $nowTs = quizite_now_ts();
    $now = quizite_iso_from_ts($nowTs);

    if ((string) $attempt['status'] !== 'active') {
        $loadedClosed = quizite_load_attempt($pdo, $attemptId);
        $wasExpired = !empty($loadedClosed['expired']);
        return [
            'ok'         => false,
            'httpStatus' => 409,
            'code'       => $wasExpired ? 'ATTEMPT_EXPIRED' : 'ATTEMPT_CLOSED',
            'expired'    => $wasExpired,
            'run'        => $loadedClosed['run'] ?? null,
            'serverNow'  => $now,
            'error'      => $wasExpired
                ? 'Exam time has already expired. Your confirmed answers were finalized.'
                : 'This attempt is already closed.',
        ];
    }

    if (quizite_is_attempt_expired($attempt, $nowTs)) {
        $finalized = quizite_finish_attempt($pdo, $attemptId, 0, 'expired');
        return [
            'ok'         => false,
            'httpStatus' => 409,
            'code'       => 'ATTEMPT_EXPIRED',
            'expired'    => true,
            'run'        => $finalized['run'] ?? null,
            'serverNow'  => $now,
            'error'      => 'Exam time expired before this change arrived. Your previously confirmed answers have been finalized.',
        ];
    }

    $isPractice = ($attempt['mode'] !== 'exam');

    // STEP 3: Handle persistent item flagging (B11/S10/T10)
    if ($action === 'flag') {
        $newFlag = array_key_exists('isFlagged', $input)
            ? (!empty($input['isFlagged']) ? 1 : 0)
            : (empty($item['is_flagged']) ? 1 : 0);

        $flagOutcome = quizite_with_write_tx($pdo, static function (PDO $tx) use (
            $attemptId,
            $attempt,
            $resolvedItemId,
            $resolvedLegacyId,
            $newFlag,
            $now,
            $nowTs,
            $operationId,
            $entityType,
            $requestHash
        ): array {
            if ($operationId !== '') {
                $innerReplay = quizite_lookup_receipt($tx, $operationId, $entityType, $resolvedItemId, $requestHash);
                if ($innerReplay !== null) {
                    return $innerReplay;
                }
            }

            $chk = $tx->prepare('SELECT status, mode, deadline_at FROM attempts WHERE id = :id LIMIT 1');
            $chk->execute([':id' => $attemptId]);
            $curAtt = $chk->fetch();
            if ($curAtt === false || (string) $curAtt['status'] !== 'active' || quizite_is_attempt_expired($curAtt, $nowTs)) {
                return [
                    'ok'         => false,
                    'httpStatus' => 409,
                    'code'       => 'ATTEMPT_EXPIRED',
                    'expired'    => true,
                    'serverNow'  => $now,
                    'error'      => 'Exam time expired before flag update could be saved.',
                ];
            }

            $tx->prepare('UPDATE attempt_items SET is_flagged = :f WHERE id = :ai')
                ->execute([':f' => $newFlag, ':ai' => $resolvedItemId]);
            $tx->prepare('UPDATE attempts SET updated_at = :u WHERE id = :id')
                ->execute([':u' => $now, ':id' => $attemptId]);

            $fCountStmt = $tx->prepare('SELECT COUNT(*) FROM attempt_items WHERE attempt_id = :aid AND is_flagged = 1');
            $fCountStmt->execute([':aid' => $attemptId]);
            $flaggedCount = (int) $fCountStmt->fetchColumn();

            $resp = [
                'ok'               => true,
                'action'           => 'flag',
                'mode'             => (string) $attempt['mode'],
                'attemptId'        => $attemptId,
                'attemptItemId'    => $resolvedItemId,
                'questionId'       => $resolvedLegacyId,
                'isFlagged'        => ($newFlag === 1),
                'flaggedCount'     => $flaggedCount,
                'operationId'      => $operationId !== '' ? $operationId : null,
                'replayed'         => false,
                'serverNow'        => $now,
                'deadlineAt'       => $attempt['deadline_at'] !== null ? (string) $attempt['deadline_at'] : null,
                'remainingSeconds' => quizite_remaining_seconds($attempt, $nowTs),
            ];

            if ($operationId !== '') {
                quizite_store_receipt($tx, $operationId, $entityType, $resolvedItemId, $requestHash, $resp, $now);
            }

            return $resp;
        });

        return $flagOutcome;
    }

    // STEP 4: Validate & prepare answer payload (by choiceId / typed text)
    $qType = ($item['q_type'] === 'identification') ? 'identification' : 'mcq';
    $isCorrect = false;
    $userAnswerLabel = '';
    $correctAnswerLabel = '';
    $selectedChoiceId = null;
    $correctChoiceId = null;
    $typedTextToSave = null;
    $aliases = [];
    $choicesById = [];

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

        $byDisplayOrd = [];
        foreach ($choices as $c) {
            $cid = (string) $c['choice_id'];
            $choicesById[$cid] = $c;
            $byDisplayOrd[(int) $c['display_ordinal']] = $c;
            if (!empty($c['is_correct'])) {
                $correctChoiceId = $cid;
                $correctAnswerLabel = (string) $c['choice_text'];
            }
        }

        $chosenRow = null;
        $submittedChoiceId = trim((string) ($input['choiceId'] ?? ''));
        if ($submittedChoiceId !== '' && isset($choicesById[$submittedChoiceId])) {
            $chosenRow = $choicesById[$submittedChoiceId];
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

    $hasExpectedVersion = array_key_exists('expectedVersion', $input)
        && $input['expectedVersion'] !== null
        && $input['expectedVersion'] !== ''
        && is_numeric($input['expectedVersion']);
    $expectedVersion = $hasExpectedVersion ? (int) $input['expectedVersion'] : null;

    // STEP 5: Commit answer + version check + operation receipt atomically (B10/S09/S15/T15/T16/T17)
    $lockFlag = $isPractice ? 1 : 0;

    $txResult = quizite_with_write_tx($pdo, static function (PDO $tx) use (
        $attemptId,
        $attempt,
        $resolvedItemId,
        $resolvedLegacyId,
        $item,
        $isPractice,
        $qType,
        $choicesById,
        $selectedChoiceId,
        $typedTextToSave,
        $lockFlag,
        $hasExpectedVersion,
        $expectedVersion,
        $operationId,
        $entityType,
        $requestHash,
        $now,
        $nowTs,
        $isCorrect,
        $correctChoiceId,
        $userAnswerLabel,
        $correctAnswerLabel,
        $aliases
    ): array {
        if ($operationId !== '') {
            $innerReplay = quizite_lookup_receipt($tx, $operationId, $entityType, $resolvedItemId, $requestHash);
            if ($innerReplay !== null) {
                return $innerReplay;
            }
        }

        $chk = $tx->prepare('SELECT status, mode, deadline_at FROM attempts WHERE id = :id LIMIT 1');
        $chk->execute([':id' => $attemptId]);
        $curAtt = $chk->fetch();
        if ($curAtt === false || (string) $curAtt['status'] !== 'active') {
            return [
                'ok'         => false,
                'httpStatus' => 409,
                'code'       => 'ATTEMPT_CLOSED',
                'serverNow'  => $now,
                'error'      => 'This attempt is already closed.',
            ];
        }
        if (quizite_is_attempt_expired($curAtt, $nowTs)) {
            return [
                'ok'         => false,
                'httpStatus' => 409,
                'code'       => 'ATTEMPT_EXPIRED',
                'expired'    => true,
                'needsAutoFinalize' => true,
                'serverNow'  => $now,
                'error'      => 'Exam time expired before this change arrived. Your previously confirmed answers have been finalized.',
            ];
        }

        $existingStmt = $tx->prepare('SELECT * FROM attempt_responses WHERE attempt_item_id = :ai LIMIT 1');
        $existingStmt->execute([':ai' => $resolvedItemId]);
        $existingResp = $existingStmt->fetch();
        $currentVersion = ($existingResp !== false) ? (int) $existingResp['version'] : 0;

        if ($existingResp !== false && !empty($existingResp['is_locked'])) {
            return [
                'ok'         => false,
                'httpStatus' => 409,
                'code'       => 'RESPONSE_LOCKED',
                'error'      => 'This practice answer is already checked and locked.',
            ];
        }

        // Optimistic concurrency check: keep newer confirmed value intact on stale edit (B10/T17)
        if ($hasExpectedVersion && $expectedVersion !== $currentVersion) {
            $confirmedChoiceId = ($existingResp !== false && $existingResp['choice_id'] !== null)
                ? (string) $existingResp['choice_id']
                : null;
            $confirmedChoiceText = ($confirmedChoiceId !== null && isset($choicesById[$confirmedChoiceId]))
                ? (string) $choicesById[$confirmedChoiceId]['choice_text']
                : null;
            $confirmedDisplayOrd = ($confirmedChoiceId !== null && isset($choicesById[$confirmedChoiceId]))
                ? (int) $choicesById[$confirmedChoiceId]['display_ordinal']
                : null;
            $confirmedTyped = ($existingResp !== false && $existingResp['typed_text'] !== null)
                ? (string) $existingResp['typed_text']
                : null;

            return [
                'ok'                => false,
                'httpStatus'        => 409,
                'code'              => 'STALE_VERSION',
                'error'             => 'A newer confirmed answer was already saved in another tab or window. Review and choose which answer to keep.',
                'attemptId'         => $attemptId,
                'attemptItemId'     => $resolvedItemId,
                'expectedVersion'   => $expectedVersion,
                'confirmedVersion'  => $currentVersion,
                'confirmedResponse' => [
                    'type'          => $qType,
                    'choiceId'      => $confirmedChoiceId,
                    'selectedIndex' => $confirmedDisplayOrd,
                    'choiceText'    => $confirmedChoiceText,
                    'answerText'    => $confirmedTyped,
                    'label'         => $qType === 'mcq' ? ($confirmedChoiceText ?? '(Blank)') : ($confirmedTyped ?? '(Blank)'),
                    'savedAt'       => ($existingResp !== false) ? (string) $existingResp['saved_at'] : null,
                ],
                'serverNow'         => $now,
                'deadlineAt'        => $attempt['deadline_at'] !== null ? (string) $attempt['deadline_at'] : null,
                'remainingSeconds'  => quizite_remaining_seconds($attempt, $nowTs),
            ];
        }

        $newVersion = $currentVersion + 1;
        if ($existingResp === false) {
            $tx->prepare(
                'INSERT INTO attempt_responses (attempt_item_id, choice_id, typed_text, version, is_locked, saved_at)
                 VALUES (:ai, :cid, :txt, :ver, :lk, :sa)'
            )->execute([
                ':ai'  => $resolvedItemId,
                ':cid' => $selectedChoiceId,
                ':txt' => $typedTextToSave,
                ':ver' => $newVersion,
                ':lk'  => $lockFlag,
                ':sa'  => $now,
            ]);
        } else {
            $tx->prepare(
                'UPDATE attempt_responses
                 SET choice_id = :cid, typed_text = :txt, version = :ver, is_locked = :lk, saved_at = :sa
                 WHERE attempt_item_id = :ai'
            )->execute([
                ':cid' => $selectedChoiceId,
                ':txt' => $typedTextToSave,
                ':ver' => $newVersion,
                ':lk'  => $lockFlag,
                ':sa'  => $now,
                ':ai'  => $resolvedItemId,
            ]);
        }

        $tx->prepare('UPDATE attempts SET updated_at = :u WHERE id = :id')
            ->execute([':u' => $now, ':id' => $attemptId]);

        $totStmt = $tx->prepare('SELECT COUNT(*) FROM attempt_items WHERE attempt_id = :aid');
        $totStmt->execute([':aid' => $attemptId]);
        $total = (int) $totStmt->fetchColumn();

        $ansStmt = $tx->prepare(
            'SELECT COUNT(*) FROM attempt_responses r
             JOIN attempt_items ai ON ai.id = r.attempt_item_id
             WHERE ai.attempt_id = :aid'
        );
        $ansStmt->execute([':aid' => $attemptId]);
        $answeredCount = (int) $ansStmt->fetchColumn();

        $flagStmt = $tx->prepare('SELECT COUNT(*) FROM attempt_items WHERE attempt_id = :aid AND is_flagged = 1');
        $flagStmt->execute([':aid' => $attemptId]);
        $flaggedCount = (int) $flagStmt->fetchColumn();

        if ($isPractice) {
            // Compute Practice running score inside same transaction for receipt accuracy
            $score = quizite_count_correct_responses($tx, $attemptId);
            $outcome = [
                'ok'               => true,
                'mode'             => 'practice',
                'attemptId'        => $attemptId,
                'attemptItemId'    => $resolvedItemId,
                'questionId'       => $resolvedLegacyId,
                'questionUid'      => (string) $item['question_uid'],
                'saved'            => true,
                'version'          => $newVersion,
                'savedAt'          => $now,
                'operationId'      => $operationId !== '' ? $operationId : null,
                'replayed'         => false,
                'isCorrect'        => $isCorrect,
                'isLocked'         => true,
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
                'flaggedCount'     => $flaggedCount,
                'serverNow'        => $now,
            ];
        } else {
            // STRICT LIVE EXAM PRIVACY: omit isCorrect, correctChoiceId, correctAnswer, acceptedAliases, rationale, score, feedback (S10/S24/Q03/T30)
            $outcome = [
                'ok'               => true,
                'mode'             => 'exam',
                'attemptId'        => $attemptId,
                'attemptItemId'    => $resolvedItemId,
                'questionId'       => $resolvedLegacyId,
                'questionUid'      => (string) $item['question_uid'],
                'saved'            => true,
                'isLocked'         => false,
                'version'          => $newVersion,
                'savedAt'          => $now,
                'operationId'      => $operationId !== '' ? $operationId : null,
                'replayed'         => false,
                'selectedChoiceId' => $selectedChoiceId,
                'userAnswer'       => $userAnswerLabel,
                'total'            => $total,
                'answeredCount'    => $answeredCount,
                'blankCount'       => max(0, $total - $answeredCount),
                'flaggedCount'     => $flaggedCount,
                'serverNow'        => $now,
                'deadlineAt'       => $attempt['deadline_at'] !== null ? (string) $attempt['deadline_at'] : null,
                'remainingSeconds' => quizite_remaining_seconds($attempt, $nowTs),
            ];
        }

        if ($operationId !== '') {
            quizite_store_receipt($tx, $operationId, $entityType, $resolvedItemId, $requestHash, $outcome, $now);
        }

        return $outcome;
    });

    if (!empty($txResult['needsAutoFinalize'])) {
        unset($txResult['needsAutoFinalize']);
        $finalized = quizite_finish_attempt($pdo, $attemptId, 0, 'expired');
        $txResult['run'] = $finalized['run'] ?? null;
    }

    return $txResult;
}

/**
 * Count confirmed correct responses for a Practice attempt inside an open DB connection/transaction.
 */
function quizite_count_correct_responses(PDO $pdo, string $attemptId): int
{
    $stmt = $pdo->prepare(
        'SELECT ai.revision_id, r.q_type, r.correct_answer, r.aliases_json, r.case_sensitive,
                resp.choice_id, resp.typed_text
         FROM attempt_items ai
         JOIN question_revisions r ON r.id = ai.revision_id
         JOIN attempt_responses resp ON resp.attempt_item_id = ai.id
         WHERE ai.attempt_id = :aid'
    );
    $stmt->execute([':aid' => $attemptId]);
    $rows = $stmt->fetchAll();

    $choiceCheck = $pdo->prepare('SELECT is_correct FROM question_choices WHERE id = :cid AND revision_id = :rid LIMIT 1');
    $score = 0;

    foreach ($rows as $row) {
        if ($row['q_type'] === 'mcq') {
            if ($row['choice_id'] === null) {
                continue;
            }
            $choiceCheck->execute([':cid' => $row['choice_id'], ':rid' => $row['revision_id']]);
            if ((int) $choiceCheck->fetchColumn() === 1) {
                $score++;
            }
        } else {
            $aliases = [];
            if (!empty($row['aliases_json'])) {
                $dec = json_decode((string) $row['aliases_json'], true);
                if (is_array($dec)) {
                    $aliases = array_values(array_map('strval', $dec));
                }
            }
            if (quizite_evaluate_identification_answer(
                (string) ($row['typed_text'] ?? ''),
                (string) ($row['correct_answer'] ?? ''),
                $aliases,
                !empty($row['case_sensitive'])
            )) {
                $score++;
            }
        }
    }

    return $score;
}

/**
 * Atomically compute and store one durable result per attempt (S12 / S13 / S14 / T12 / T14 / T19).
 * - Checks operation_receipts first for idempotent replay.
 * - Serializes concurrent manual finish & expiry races inside an immediate write transaction.
 * - Reopening or finishing a closed attempt always returns the exact same stored result (resultId, totals, close time).
 *
 * @return array<string, mixed>
 */
function quizite_finish_attempt(
    PDO $pdo,
    string $attemptId,
    int $secondsElapsed,
    string $closeReason = 'manual',
    string $operationId = ''
): array {
    $operationId = trim($operationId);
    $entityType = 'attempt_finish';
    $requestHash = quizite_request_hash(['attemptId' => $attemptId]);

    if ($operationId !== '') {
        $replay = quizite_lookup_receipt($pdo, $operationId, $entityType, $attemptId, $requestHash);
        if ($replay !== null) {
            return $replay;
        }
    }

    $nowTs = quizite_now_ts();

    return quizite_with_write_tx($pdo, static function (PDO $tx) use (
        $attemptId,
        $secondsElapsed,
        $closeReason,
        $operationId,
        $entityType,
        $requestHash,
        $nowTs
    ): array {
        if ($operationId !== '') {
            $innerReplay = quizite_lookup_receipt($tx, $operationId, $entityType, $attemptId, $requestHash);
            if ($innerReplay !== null) {
                return $innerReplay;
            }
        }

        $driver = (string) $tx->getAttribute(PDO::ATTR_DRIVER_NAME);
        $lockSuffix = ($driver === 'mysql') ? ' FOR UPDATE' : '';
        $aStmt = $tx->prepare("SELECT * FROM attempts WHERE id = :id LIMIT 1{$lockSuffix}");
        $aStmt->execute([':id' => $attemptId]);
        $attempt = $aStmt->fetch();
        if ($attempt === false) {
            return ['ok' => false, 'httpStatus' => 404, 'error' => 'Attempt not found.'];
        }

        // Idempotent single-result guard: if result already exists, return it unchanged (S14/T14/T19)
        $resStmt = $tx->prepare('SELECT * FROM attempt_results WHERE attempt_id = :id LIMIT 1');
        $resStmt->execute([':id' => $attemptId]);
        $existingResult = $resStmt->fetch();
        if ($existingResult !== false) {
            $formatted = quizite_format_result_record($attempt, $existingResult);
            $outcome = [
                'ok'            => true,
                'alreadyClosed' => true,
                'operationId'   => $operationId !== '' ? $operationId : null,
                'replayed'      => false,
                'run'           => $formatted,
            ];
            if ($operationId !== '') {
                quizite_store_receipt($tx, $operationId, $entityType, $attemptId, $requestHash, $outcome, quizite_iso_from_ts($nowTs));
            }
            return $outcome;
        }

        $itemsStmt = $tx->prepare(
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

        $choiceStmt = $tx->prepare(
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
                'isFlagged'      => !empty($row['is_flagged']),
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

        // Determine authoritative closeReason, closedAt, and secondsElapsed (S11/S12/S14)
        $startedTs = quizite_parse_utc_ts((string) $attempt['started_at']) ?? $nowTs;
        $deadlineTs = quizite_parse_utc_ts(isset($attempt['deadline_at']) ? (string) $attempt['deadline_at'] : null);

        if ($attempt['mode'] === 'exam' && $deadlineTs !== null) {
            if ($nowTs >= $deadlineTs || $closeReason === 'expired') {
                $effectiveReason = 'expired';
                $effectiveClosedTs = ($nowTs >= $deadlineTs) ? $deadlineTs : $nowTs;
                $elapsed = max(0, $effectiveClosedTs - $startedTs);
            } else {
                $effectiveReason = 'manual';
                $effectiveClosedTs = $nowTs;
                $elapsed = max(0, min($deadlineTs - $startedTs, $nowTs - $startedTs));
            }
        } else {
            $effectiveReason = 'manual';
            $effectiveClosedTs = $nowTs;
            $elapsed = max(0, $secondsElapsed > 0 ? $secondsElapsed : ($nowTs - $startedTs));
        }

        $closedAt = quizite_iso_from_ts($effectiveClosedTs);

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

        $tx->prepare(
            'INSERT INTO attempt_results
                (attempt_id, closed_at, close_reason, correct_count, wrong_count, blank_count, score_points, total_points, seconds_elapsed, summary_json)
             VALUES
                (:aid, :cl, :cr, :cc, :wc, :bc, :sp, :tp, :se, :sj)'
        )->execute([
            ':aid' => $attemptId,
            ':cl'  => $closedAt,
            ':cr'  => $effectiveReason,
            ':cc'  => $correctCount,
            ':wc'  => $wrongCount,
            ':bc'  => $blankCount,
            ':sp'  => $correctCount,
            ':tp'  => $total,
            ':se'  => $elapsed,
            ':sj'  => json_encode($summaryPayload, JSON_UNESCAPED_UNICODE),
        ]);

        $tx->prepare("UPDATE attempts SET status = 'closed', updated_at = :u WHERE id = :id")
            ->execute([':u' => $closedAt, ':id' => $attemptId]);

        $resStmt->execute([':id' => $attemptId]);
        $storedResult = $resStmt->fetch();
        $formatted = quizite_format_result_record($attempt, $storedResult);

        $outcome = [
            'ok'            => true,
            'alreadyClosed' => false,
            'operationId'   => $operationId !== '' ? $operationId : null,
            'replayed'      => false,
            'run'           => $formatted,
        ];

        if ($operationId !== '') {
            quizite_store_receipt($tx, $operationId, $entityType, $attemptId, $requestHash, $outcome, quizite_iso_from_ts($nowTs));
        }

        return $outcome;
    });
}

/**
 * Format a persisted attempt + attempt_results row into the unified Quizite run shape (B13/S17).
 *
 * @param array<string, mixed> $attempt
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function quizite_format_result_record(array $attempt, array $result, bool $includeItems = false): array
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

    $attemptId = (string) $attempt['id'];
    $sourceAttemptId = isset($attempt['source_attempt_id']) && trim((string) $attempt['source_attempt_id']) !== ''
        ? (string) $attempt['source_attempt_id']
        : null;

    $record = [
        'resultId'        => 'res-' . $attemptId,
        'attemptId'       => $attemptId,
        'bankId'          => (string) ($summary['bankId'] ?? $attempt['bank_id']),
        'bankTitle'       => isset($attempt['bank_title']) && trim((string) $attempt['bank_title']) !== ''
            ? (string) $attempt['bank_title']
            : null,
        'mode'            => (string) $attempt['mode'],
        'topic'           => (string) ($summary['topic'] ?? $attempt['topic_filter']),
        'isRetry'         => ($sourceAttemptId !== null) || (($summary['topic'] ?? $attempt['topic_filter']) === 'missed'),
        'sourceAttemptId' => $sourceAttemptId,
        'score'           => $score,
        'total'           => $total,
        'correctCount'    => (int) ($result['correct_count'] ?? $score),
        'wrongCount'      => (int) ($result['wrong_count'] ?? 0),
        'blankCount'      => (int) ($result['blank_count'] ?? 0),
        'accuracy'        => $accuracy,
        'cleanSweep'      => (bool) ($summary['cleanSweep'] ?? ($total > 0 && $score === $total)),
        'secondsElapsed'  => (int) ($result['seconds_elapsed'] ?? 0),
        'closeReason'     => (string) ($result['close_reason'] ?? 'manual'),
        'missed'          => isset($summary['missed']) && is_array($summary['missed']) ? $summary['missed'] : [],
        'recordedAt'      => (string) ($result['closed_at'] ?? ''),
    ];

    if ($includeItems) {
        $record['items'] = isset($summary['items']) && is_array($summary['items']) ? $summary['items'] : [];
    }

    return $record;
}

/**
 * Normalize a YYYY-MM-DD date string for UTC history filtering.
 */
function quizite_normalize_date_filter(?string $raw): string
{
    if ($raw === null) {
        return '';
    }
    $clean = trim($raw);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean) === 1 ? $clean : '';
}

/**
 * List saved durable v1 results newest-first with optional bank, mode, and UTC date filters (B13/S17/T20).
 *
 * @param array<string, mixed> $filters
 * @return list<array<string, mixed>>
 */
function quizite_list_results(PDO $pdo, array $filters = [], bool $includeItems = false): array
{
    $bankId = isset($filters['bankId']) ? trim((string) $filters['bankId']) : '';
    $mode = isset($filters['mode']) ? strtolower(trim((string) $filters['mode'])) : '';
    $dateFrom = quizite_normalize_date_filter(isset($filters['dateFrom']) ? (string) $filters['dateFrom'] : null);
    $dateTo = quizite_normalize_date_filter(isset($filters['dateTo']) ? (string) $filters['dateTo'] : null);

    $sql = 'SELECT a.id, a.bank_id, a.mode, a.topic_filter, a.source_attempt_id, a.created_at,
                   b.title AS bank_title,
                   r.closed_at, r.close_reason, r.correct_count, r.wrong_count, r.blank_count,
                   r.score_points, r.total_points, r.seconds_elapsed, r.summary_json
            FROM attempts a
            JOIN attempt_results r ON r.attempt_id = a.id
            LEFT JOIN banks b ON b.id = a.bank_id
            WHERE 1=1';
    $params = [];

    if ($bankId !== '' && $bankId !== 'all') {
        $sql .= ' AND a.bank_id = :bank';
        $params[':bank'] = $bankId;
    }
    if (in_array($mode, ['practice', 'exam'], true)) {
        $sql .= ' AND a.mode = :mode';
        $params[':mode'] = $mode;
    }
    if ($dateFrom !== '') {
        $sql .= ' AND r.closed_at >= :df';
        $params[':df'] = $dateFrom . 'T00:00:00Z';
    }
    if ($dateTo !== '') {
        $sql .= ' AND r.closed_at <= :dt';
        $params[':dt'] = $dateTo . 'T23:59:59Z';
    }

    $sql .= ' ORDER BY r.closed_at DESC, a.created_at DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $out = [];
    foreach ($rows as $row) {
        $out[] = quizite_format_result_record($row, $row, $includeItems);
    }
    return $out;
}

/**
 * List all saved durable v1 results newest-first (backward-compatible wrapper).
 *
 * @return list<array<string, mixed>>
 */
function quizite_list_all_results(PDO $pdo): array
{
    return quizite_list_results($pdo, [], false);
}

/**
 * Load a single persisted attempt result with full revision-pinned item breakdown and linked retry summaries (B13/S17/T20).
 *
 * @return array<string, mixed>|null
 */
function quizite_get_result_detail(PDO $pdo, string $attemptId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT a.id, a.bank_id, a.mode, a.topic_filter, a.source_attempt_id, a.created_at,
                b.title AS bank_title,
                r.closed_at, r.close_reason, r.correct_count, r.wrong_count, r.blank_count,
                r.score_points, r.total_points, r.seconds_elapsed, r.summary_json
         FROM attempts a
         JOIN attempt_results r ON r.attempt_id = a.id
         LEFT JOIN banks b ON b.id = a.bank_id
         WHERE a.id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => $attemptId]);
    $row = $stmt->fetch();
    if ($row === false) {
        return null;
    }

    $detail = quizite_format_result_record($row, $row, true);

    // Attach lightweight links to separate retry attempts created from this source run
    $childStmt = $pdo->prepare(
        'SELECT a.id, r.closed_at, r.score_points, r.total_points, r.correct_count, r.wrong_count, r.blank_count
         FROM attempts a
         JOIN attempt_results r ON r.attempt_id = a.id
         WHERE a.source_attempt_id = :sid
         ORDER BY r.closed_at DESC'
    );
    $childStmt->execute([':sid' => $attemptId]);
    $retries = [];
    foreach ($childStmt->fetchAll() as $cRow) {
        $cTotal = (int) $cRow['total_points'];
        $cScore = (int) $cRow['score_points'];
        $retries[] = [
            'attemptId'    => (string) $cRow['id'],
            'resultId'     => 'res-' . (string) $cRow['id'],
            'score'        => $cScore,
            'total'        => $cTotal,
            'accuracy'     => $cTotal > 0 ? (int) round(($cScore / $cTotal) * 100) : 0,
            'recordedAt'   => (string) $cRow['closed_at'],
        ];
    }
    $detail['retryAttempts'] = $retries;

    return $detail;
}

/**
 * Prepare a missed-item retry plan for a specific source attempt OR overlapping history runs (B13/S18/T21/D05).
 * Policy (D05):
 *   - History always keeps original pinned revisions untouched.
 *   - Retries deduplicate strictly by stable question_uid, exclude archived/draft items with explicit reasons,
 *     and use current published revisions while disclosing any edited items (r1 -> r2) upfront in the preview.
 *
 * @param array<string, mixed> $filters
 * @return array<string, mixed>
 */
function quizite_prepare_retry_plan(PDO $pdo, ?string $sourceAttemptId = null, array $filters = []): array
{
    $sourceBankId = null;
    $uniqueMissed = []; // keyed by question_uid (or fallback prompt key)

    if ($sourceAttemptId !== null && trim($sourceAttemptId) !== '') {
        $srcId = trim($sourceAttemptId);
        $detail = quizite_get_result_detail($pdo, $srcId);
        if ($detail === null) {
            return ['ok' => false, 'httpStatus' => 404, 'error' => 'Source result not found for retry.'];
        }
        $sourceBankId = (string) ($detail['bankId'] ?? 'sp301');
        foreach ((array) ($detail['missed'] ?? []) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $uid = trim((string) ($m['questionUid'] ?? ''));
            $key = $uid !== '' ? $uid : ('legacy:' . (int) ($m['questionId'] ?? 0) . ':' . trim((string) ($m['prompt'] ?? '')));
            if (!isset($uniqueMissed[$key])) {
                $uniqueMissed[$key] = $m;
            }
        }
    } else {
        $runs = quizite_list_results($pdo, [
            'bankId' => $filters['bankId'] ?? 'all',
            'mode'   => $filters['mode'] ?? '',
        ], false);
        foreach ($runs as $run) {
            foreach ((array) ($run['missed'] ?? []) as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $uid = trim((string) ($m['questionUid'] ?? ''));
                $key = $uid !== '' ? $uid : ('legacy:' . (int) ($m['questionId'] ?? 0) . ':' . trim((string) ($m['prompt'] ?? '')));
                // Newest-first ordering keeps most recent source revision metadata per question_uid without duplicates
                if (!isset($uniqueMissed[$key])) {
                    $uniqueMissed[$key] = $m;
                }
            }
        }
    }

    $typeFilter = isset($filters['type']) ? strtolower(trim((string) $filters['type'])) : 'all';

    $qByUidStmt = $pdo->prepare(
        'SELECT q.id AS question_uid, q.bank_id, q.legacy_source_id, q.status AS q_status, q.current_revision_id,
                b.is_archived AS bank_archived,
                r.id AS rev_id, r.revision_number, r.state AS rev_state, r.topic, r.q_type,
                r.prompt, r.correct_answer, r.aliases_json, r.case_sensitive, r.rationale
         FROM questions q
         JOIN banks b ON b.id = q.bank_id
         LEFT JOIN question_revisions r ON r.id = q.current_revision_id
         WHERE q.id = :uid
         LIMIT 1'
    );
    $qByLegacyStmt = $pdo->prepare(
        'SELECT q.id AS question_uid, q.bank_id, q.legacy_source_id, q.status AS q_status, q.current_revision_id,
                b.is_archived AS bank_archived,
                r.id AS rev_id, r.revision_number, r.state AS rev_state, r.topic, r.q_type,
                r.prompt, r.correct_answer, r.aliases_json, r.case_sensitive, r.rationale
         FROM questions q
         JOIN banks b ON b.id = q.bank_id
         LEFT JOIN question_revisions r ON r.id = q.current_revision_id
         WHERE q.legacy_source_id = :lid
         LIMIT 1'
    );
    $choiceStmt = $pdo->prepare(
        'SELECT id, ordinal, choice_text, is_correct FROM question_choices WHERE revision_id = :rid ORDER BY ordinal ASC'
    );

    $eligibleQuestions = [];
    $excludedItems = [];
    $editedItems = [];
    $seenResolvedUids = [];

    foreach ($uniqueMissed as $idx => $m) {
        $uid = trim((string) ($m['questionUid'] ?? ''));
        $lid = isset($m['questionId']) ? (int) $m['questionId'] : 0;
        $srcPrompt = (string) ($m['prompt'] ?? '(Untitled question)');
        $srcRevId = isset($m['revisionId']) ? (string) $m['revisionId'] : '';
        $srcRevNum = isset($m['revisionNumber']) ? (int) $m['revisionNumber'] : 0;

        $row = false;
        if ($uid !== '') {
            $qByUidStmt->execute([':uid' => $uid]);
            $row = $qByUidStmt->fetch();
        } elseif ($lid > 0) {
            $qByLegacyStmt->execute([':lid' => $lid]);
            $row = $qByLegacyStmt->fetch();
        }

        if ($row === false) {
            $excludedItems[] = [
                'questionUid' => $uid,
                'prompt'      => $srcPrompt,
                'reason'      => 'removed',
                'reasonLabel' => 'Question is no longer in the library',
            ];
            continue;
        }

        $resolvedUid = (string) $row['question_uid'];
        if (isset($seenResolvedUids[$resolvedUid])) {
            continue;
        }
        $seenResolvedUids[$resolvedUid] = true;

        if (!empty($row['bank_archived'])) {
            $excludedItems[] = [
                'questionUid' => $resolvedUid,
                'prompt'      => (string) ($row['prompt'] ?: $srcPrompt),
                'reason'      => 'bank_archived',
                'reasonLabel' => 'Parent bank is archived',
            ];
            continue;
        }

        if ((string) $row['q_status'] !== 'published' || (string) ($row['rev_state'] ?? '') !== 'published') {
            $statusWord = (string) $row['q_status'];
            $excludedItems[] = [
                'questionUid' => $resolvedUid,
                'prompt'      => (string) ($row['prompt'] ?: $srcPrompt),
                'reason'      => $statusWord === 'archived' ? 'archived' : 'draft',
                'reasonLabel' => $statusWord === 'archived'
                    ? 'Archived (excluded from future study)'
                    : 'Draft (unpublished)',
            ];
            continue;
        }

        $qType = ($row['q_type'] === 'identification') ? 'identification' : 'mcq';
        if (in_array($typeFilter, ['mcq', 'identification'], true) && $qType !== $typeFilter) {
            continue;
        }

        // D05 edited-question detection: compare source pinned revision against current published revision
        $curRevId = (string) $row['rev_id'];
        $curRevNum = (int) $row['revision_number'];
        if (($srcRevId !== '' && $srcRevId !== $curRevId) || ($srcRevNum > 0 && $curRevNum > $srcRevNum)) {
            $editedItems[] = [
                'questionUid'           => $resolvedUid,
                'prompt'                => (string) $row['prompt'],
                'sourceRevisionNumber'  => $srcRevNum > 0 ? $srcRevNum : 1,
                'currentRevisionNumber' => $curRevNum,
                'policyNote'            => 'Retry uses the current published revision while History preserves your original revision.',
            ];
        }

        $item = [
            'id'             => $row['legacy_source_id'] !== null ? (int) $row['legacy_source_id'] : ($idx + 1),
            'questionUid'    => $resolvedUid,
            'bankId'         => (string) $row['bank_id'],
            'revisionId'     => $curRevId,
            'revisionNumber' => $curRevNum,
            'topic'          => (string) $row['topic'],
            'type'           => $qType,
            'prompt'         => (string) $row['prompt'],
            'rationale'      => (string) $row['rationale'],
        ];

        if ($qType === 'mcq') {
            $choiceStmt->execute([':rid' => $curRevId]);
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

        $eligibleQuestions[] = $item;
    }

    return [
        'ok'                        => true,
        'sourceAttemptId'           => $sourceAttemptId !== null && trim($sourceAttemptId) !== '' ? trim($sourceAttemptId) : null,
        'sourceBankId'              => $sourceBankId,
        'sourceMissedCount'         => count($uniqueMissed),
        'eligibleCount'             => count($eligibleQuestions),
        'excludedCount'             => count($excludedItems),
        'excludedItems'             => $excludedItems,
        'editedCount'               => count($editedItems),
        'editedItems'               => $editedItems,
        'suggestLibrary'            => (count($eligibleQuestions) === 0 && count($excludedItems) > 0),
        'revisionPolicy'            => 'current_published_with_preview',
        'revisionPolicyDescription' => 'History keeps original pinned revisions; missed-item retries use current published revisions and disclose edited items upfront (D05).',
        'eligibleQuestionUids'      => array_values(array_map(static fn (array $q): string => (string) $q['questionUid'], $eligibleQuestions)),
        'eligibleQuestions'         => $eligibleQuestions,
    ];
}

/**
 * RFC-4180 CSV cell escaping with spreadsheet formula neutralization on free-text fields (B14).
 */
function quizite_escape_csv_cell(string $value, bool $neutralizeFormula = false): string
{
    $safe = $value;
    if ($neutralizeFormula && $safe !== '' && in_array($safe[0], ['=', '+', '-', '@'], true)) {
        $safe = "'" . $safe;
    }
    return '"' . str_replace('"', '""', $safe) . '"';
}

/**
 * Build a clearly labeled summary-only JSON export payload (B14/S20/T24).
 * Explicitly marked restorableBackup=false so M5 restore rejects summary exports cleanly.
 *
 * @param list<array<string, mixed>> $runs
 * @param array<string, mixed> $filters
 * @return array<string, mixed>
 */
function quizite_build_summary_export_json(array $runs, array $filters = []): array
{
    return [
        'exportType'       => 'quizite-summary',
        'schemaType'       => 'summary-only',
        'formatVersion'    => '1',
        'restorableBackup' => false,
        'warning'          => 'Summary export only. Not a workspace backup and cannot be used to restore Quizite data.',
        'exportedAt'       => quizite_iso_from_ts(quizite_now_ts()),
        'filters'          => $filters,
        'runCount'         => count($runs),
        'runs'             => $runs,
    ];
}

/**
 * Build a clearly labeled summary-only RFC-4180 CSV export matching JSON dates and totals (B14/S20/T24).
 *
 * @param list<array<string, mixed>> $runs
 */
function quizite_build_summary_export_csv(array $runs): string
{
    $headers = [
        'exportType',
        'restorableBackup',
        'resultId',
        'attemptId',
        'recordedAt',
        'mode',
        'bankId',
        'topic',
        'score',
        'total',
        'correctCount',
        'wrongCount',
        'blankCount',
        'accuracyPct',
        'closeReason',
        'secondsElapsed',
        'isRetry',
        'sourceAttemptId',
    ];

    $lines = [implode(',', $headers)];

    foreach ($runs as $run) {
        $total = (int) ($run['total'] ?? 0);
        $score = (int) ($run['score'] ?? 0);
        $correct = (int) ($run['correctCount'] ?? $score);
        $wrong = (int) ($run['wrongCount'] ?? 0);
        $blank = (int) ($run['blankCount'] ?? max(0, $total - $correct - $wrong));
        $accuracy = isset($run['accuracy'])
            ? (int) $run['accuracy']
            : ($total > 0 ? (int) round(($correct / $total) * 100) : 0);

        $row = [
            quizite_escape_csv_cell('quizite-summary'),
            quizite_escape_csv_cell('false'),
            quizite_escape_csv_cell((string) ($run['resultId'] ?? '')),
            quizite_escape_csv_cell((string) ($run['attemptId'] ?? '')),
            quizite_escape_csv_cell((string) ($run['recordedAt'] ?? '')),
            quizite_escape_csv_cell((string) ($run['mode'] ?? 'practice')),
            quizite_escape_csv_cell((string) ($run['bankId'] ?? 'sp301')),
            quizite_escape_csv_cell((string) ($run['topic'] ?? 'all'), true),
            quizite_escape_csv_cell((string) $score),
            quizite_escape_csv_cell((string) $total),
            quizite_escape_csv_cell((string) $correct),
            quizite_escape_csv_cell((string) $wrong),
            quizite_escape_csv_cell((string) $blank),
            quizite_escape_csv_cell((string) $accuracy),
            quizite_escape_csv_cell((string) ($run['closeReason'] ?? 'manual')),
            quizite_escape_csv_cell((string) ((int) ($run['secondsElapsed'] ?? 0))),
            quizite_escape_csv_cell(!empty($run['isRetry']) ? 'true' : 'false'),
            quizite_escape_csv_cell((string) ($run['sourceAttemptId'] ?? '')),
        ];
        $lines[] = implode(',', $row);
    }

    return implode("\n", $lines) . "\n";
}

/**
 * Preview the exact scope and affected runs for a confirmed history deletion without mutating storage (B16/S21/T25).
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function quizite_preview_history_deletion(PDO $pdo, array $input): array
{
    $scope = strtolower(trim((string) ($input['scope'] ?? 'selected')));
    if (!in_array($scope, ['selected', 'filtered', 'all'], true)) {
        $scope = 'selected';
    }

    $allRuns = quizite_list_results($pdo, [], false);
    $totalSavedCount = count($allRuns);
    $byAttemptId = [];
    foreach ($allRuns as $run) {
        $aid = (string) ($run['attemptId'] ?? '');
        if ($aid !== '') {
            $byAttemptId[$aid] = $run;
        }
    }

    $matchedRuns = [];
    $scopeLabel = '';

    if ($scope === 'selected') {
        $rawIds = isset($input['attemptIds']) && is_array($input['attemptIds']) ? $input['attemptIds'] : [];
        $seen = [];
        foreach ($rawIds as $rawId) {
            $aid = trim((string) $rawId);
            if ($aid !== '' && isset($byAttemptId[$aid]) && !isset($seen[$aid])) {
                $seen[$aid] = true;
                $matchedRuns[] = $byAttemptId[$aid];
            }
        }
        $scopeLabel = count($matchedRuns) === 1
            ? '1 selected saved result'
            : (count($matchedRuns) . ' selected saved results');
    } elseif ($scope === 'filtered') {
        $filters = isset($input['filters']) && is_array($input['filters']) ? $input['filters'] : [];
        $cleanFilters = [
            'bankId'   => isset($filters['bankId']) ? trim((string) $filters['bankId']) : 'all',
            'mode'     => isset($filters['mode']) ? strtolower(trim((string) $filters['mode'])) : 'all',
            'dateFrom' => quizite_normalize_date_filter(isset($filters['dateFrom']) ? (string) $filters['dateFrom'] : null),
            'dateTo'   => quizite_normalize_date_filter(isset($filters['dateTo']) ? (string) $filters['dateTo'] : null),
        ];
        $matchedRuns = quizite_list_results($pdo, $cleanFilters, false);
        $parts = [];
        if ($cleanFilters['bankId'] !== '' && $cleanFilters['bankId'] !== 'all') {
            $parts[] = 'bank ' . $cleanFilters['bankId'];
        }
        if (in_array($cleanFilters['mode'], ['practice', 'exam'], true)) {
            $parts[] = $cleanFilters['mode'] . ' mode';
        }
        if ($cleanFilters['dateFrom'] !== '' || $cleanFilters['dateTo'] !== '') {
            $parts[] = 'date ' . ($cleanFilters['dateFrom'] ?: 'any') . ' to ' . ($cleanFilters['dateTo'] ?: 'any');
        }
        $filterDesc = empty($parts) ? 'all saved runs' : implode(', ', $parts);
        $scopeLabel = 'Filtered history (' . $filterDesc . ')';
    } else {
        $matchedRuns = $allRuns;
        $scopeLabel = 'All saved run history';
    }

    // Optional explicit legacy summary IDs (or all legacy summaries when scope === 'all' and includeLegacy !== false)
    $matchedLegacyIds = [];
    $rawLegacyIds = isset($input['legacySummaryIds']) && is_array($input['legacySummaryIds']) ? $input['legacySummaryIds'] : [];
    if (!empty($rawLegacyIds)) {
        $allLegacyStmt = $pdo->query('SELECT id FROM legacy_summaries');
        $validLegacy = [];
        foreach (($allLegacyStmt ? $allLegacyStmt->fetchAll() : []) as $lr) {
            $validLegacy[(string) $lr['id']] = true;
        }
        foreach ($rawLegacyIds as $lid) {
            $cleanLid = trim((string) $lid);
            if ($cleanLid !== '' && isset($validLegacy[$cleanLid]) && !in_array($cleanLid, $matchedLegacyIds, true)) {
                $matchedLegacyIds[] = $cleanLid;
            }
        }
    } elseif ($scope === 'all' && !empty($input['includeLegacySummaries'])) {
        $allLegacyStmt = $pdo->query('SELECT id FROM legacy_summaries ORDER BY id ASC');
        foreach (($allLegacyStmt ? $allLegacyStmt->fetchAll() : []) as $lr) {
            $matchedLegacyIds[] = (string) $lr['id'];
        }
    }

    $affectedAttemptIds = [];
    $affectedSummaries = [];
    foreach ($matchedRuns as $run) {
        $aid = (string) $run['attemptId'];
        $affectedAttemptIds[] = $aid;
        $affectedSummaries[] = [
            'attemptId'  => $aid,
            'resultId'   => (string) ($run['resultId'] ?? ('res-' . $aid)),
            'bankId'     => (string) ($run['bankId'] ?? 'sp301'),
            'bankTitle'  => (string) ($run['bankTitle'] ?? $run['bankId'] ?? 'SP 301'),
            'mode'       => (string) ($run['mode'] ?? 'practice'),
            'score'      => (int) ($run['score'] ?? 0),
            'total'      => (int) ($run['total'] ?? 0),
            'accuracy'   => (int) ($run['accuracy'] ?? 0),
            'recordedAt' => (string) ($run['recordedAt'] ?? ''),
        ];
    }

    return [
        'ok'                       => true,
        'scope'                    => $scope,
        'scopeLabel'               => $scopeLabel,
        'affectedCount'            => count($affectedAttemptIds) + count($matchedLegacyIds),
        'affectedAttemptCount'     => count($affectedAttemptIds),
        'affectedLegacyCount'      => count($matchedLegacyIds),
        'affectedAttemptIds'       => $affectedAttemptIds,
        'affectedLegacySummaryIds' => $matchedLegacyIds,
        'affectedRuns'             => $affectedSummaries,
        'totalSavedCount'          => $totalSavedCount,
        'remainingCount'           => max(0, $totalSavedCount - count($affectedAttemptIds)),
        'preservedGuarantee'       => 'Question banks, authored questions, immutable revisions, active in-progress sessions, and all unselected history runs will be preserved.',
    ];
}

/**
 * Atomically delete ONLY the confirmed scope of saved history runs, never touching banks, questions,
 * active attempts, or unselected history results (B16/S21/R17/T25).
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function quizite_delete_scoped_history(PDO $pdo, array $input): array
{
    $preview = quizite_preview_history_deletion($pdo, $input);
    $attemptIds = (array) ($preview['affectedAttemptIds'] ?? []);
    $legacyIds = (array) ($preview['affectedLegacySummaryIds'] ?? []);
    $scope = (string) ($preview['scope'] ?? 'selected');

    if (empty($attemptIds) && empty($legacyIds)) {
        return [
            'ok'         => false,
            'httpStatus' => 422,
            'code'       => 'NOTHING_SELECTED',
            'error'      => 'No saved results matched the selected deletion scope.',
        ];
    }

    $deletedAttempts = 0;
    $deletedLegacy = 0;

    try {
        quizite_with_write_tx($pdo, static function (PDO $tx) use ($attemptIds, $legacyIds, &$deletedAttempts, &$deletedLegacy): void {
            if (!empty($attemptIds)) {
                $placeholders = implode(', ', array_fill(0, count($attemptIds), '?'));

                // Gather child attempt_item IDs so their receipts are cleaned up cleanly with the deleted run
                $itemStmt = $tx->prepare("SELECT id FROM attempt_items WHERE attempt_id IN ({$placeholders})");
                $itemStmt->execute($attemptIds);
                $itemIds = array_map(static fn (array $r): string => (string) $r['id'], $itemStmt->fetchAll());

                $tx->prepare("DELETE FROM attempt_results WHERE attempt_id IN ({$placeholders})")
                    ->execute($attemptIds);

                // Delete ONLY closed attempts matching the exact selected IDs (never active sessions)
                $delAtt = $tx->prepare("DELETE FROM attempts WHERE id IN ({$placeholders}) AND status = 'closed'");
                $delAtt->execute($attemptIds);
                $deletedAttempts = $delAtt->rowCount();

                // Clean up operation receipts belonging strictly to deleted attempts/items
                $tx->prepare("DELETE FROM operation_receipts WHERE entity_type = 'attempt_finish' AND entity_id IN ({$placeholders})")
                    ->execute($attemptIds);
                if (!empty($itemIds)) {
                    $itemPh = implode(', ', array_fill(0, count($itemIds), '?'));
                    $tx->prepare("DELETE FROM operation_receipts WHERE entity_type IN ('attempt_response', 'attempt_flag') AND entity_id IN ({$itemPh})")
                        ->execute($itemIds);
                }
            }

            if (!empty($legacyIds)) {
                $legPh = implode(', ', array_fill(0, count($legacyIds), '?'));
                $delLeg = $tx->prepare("DELETE FROM legacy_summaries WHERE id IN ({$legPh})");
                $delLeg->execute($legacyIds);
                $deletedLegacy = $delLeg->rowCount();
            }

            // Test-only write-interruption hook (verifies transaction rollback preserves all data, T25)
            if (quizite_is_test_hook_enabled('delete_write_fail')) {
                throw new RuntimeException('Simulated storage interruption during history deletion. Existing records were preserved.');
            }
        });
    } catch (Throwable $e) {
        return [
            'ok'         => false,
            'httpStatus' => 500,
            'code'       => 'DELETE_FAILED',
            'error'      => 'Unable to delete selected history records. Existing records were preserved.',
        ];
    }

    if ($scope === 'all') {
        clear_past_runs_with_fallback();
    }

    return [
        'ok'                 => true,
        'scope'              => $scope,
        'deletedCount'       => $deletedAttempts + $deletedLegacy,
        'deletedAttemptIds'  => $attemptIds,
        'deletedLegacyIds'   => $legacyIds,
        'remainingCount'     => count(quizite_list_results($pdo, [], false)),
    ];
}

/**
 * Clear stored closed/abandoned attempts and results from the v1 database without touching banks or active attempts.
 */
function quizite_clear_v1_results(PDO $pdo): bool
{
    try {
        quizite_with_write_tx($pdo, static function (PDO $tx): void {
            $tx->exec('DELETE FROM attempt_results');
            $tx->exec("DELETE FROM attempts WHERE status IN ('closed', 'abandoned')");
        });
        return true;
    } catch (Throwable $e) {
        return false;
    }
}
