<?php
declare(strict_types=1);

/**
 * Quizite B06 Versioned Starter Bank Loader & Provenance Reconciler.
 *
 * Guarantees:
 *   - Stable question identities (sp301-q01..sp301-q25), immutable published revisions (r1),
 *     and stable choice identities (c0..c3) decoupled from display order.
 *   - Idempotent loading: loading SP 301 twice produces exactly 25 distinct items with zero duplicates
 *     and never overwrites subsequent learner/author revisions.
 *   - Explicit provenance reconciliation: matches starter fallback items (IDs 1, 2, 3 in helper.php)
 *     against tracked SP 301 items (IDs 3, 21, 22 in api/data/questions.json) by content fingerprint
 *     and preserves ID-collision and rationale-drift conflicts in reconciliation_conflicts.
 */

function quizite_normalize_fingerprint_text(string $value): string
{
    $cleaned = trim($value);
    $cleaned = preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned;
    if (function_exists('mb_strtolower')) {
        return mb_strtolower($cleaned, 'UTF-8');
    }
    return strtolower($cleaned);
}

/**
 * Compute a deterministic content fingerprint independent of display order or numeric source ID.
 *
 * @param array<string, mixed> $question
 */
function quizite_compute_content_fingerprint(array $question): string
{
    $norm = normalize_question_record($question);
    $type = (string) $norm['type'];
    $prompt = quizite_normalize_fingerprint_text((string) $norm['prompt']);

    if ($type === 'mcq') {
        $opts = (array) ($norm['options'] ?? []);
        $ansIdx = (int) ($norm['answerIndex'] ?? 0);
        $keyText = quizite_normalize_fingerprint_text((string) ($opts[$ansIdx] ?? ''));
        $sortedOpts = array_map('quizite_normalize_fingerprint_text', array_map('strval', $opts));
        sort($sortedOpts);
        $canonical = json_encode(['type' => $type, 'prompt' => $prompt, 'key' => $keyText, 'options' => $sortedOpts], JSON_UNESCAPED_UNICODE);
    } else {
        $keyText = quizite_normalize_fingerprint_text((string) ($norm['answer'] ?? ''));
        $canonical = json_encode(['type' => $type, 'prompt' => $prompt, 'key' => $keyText], JSON_UNESCAPED_UNICODE);
    }

    return hash('sha256', (string) $canonical);
}

/**
 * Compute a hash of all revision fields (including rationale and caseSensitive) to detect drift.
 *
 * @param array<string, mixed> $question
 */
function quizite_compute_revision_hash(array $question): string
{
    $norm = normalize_question_record($question);
    return hash('sha256', (string) json_encode([
        'topic'         => (string) ($norm['topic'] ?? ''),
        'type'          => (string) ($norm['type'] ?? ''),
        'prompt'        => (string) ($norm['prompt'] ?? ''),
        'options'       => $norm['type'] === 'mcq' ? array_values((array) ($norm['options'] ?? [])) : null,
        'answerIndex'   => $norm['type'] === 'mcq' ? (int) ($norm['answerIndex'] ?? 0) : null,
        'answer'        => $norm['type'] === 'identification' ? (string) ($norm['answer'] ?? '') : null,
        'caseSensitive' => $norm['type'] === 'identification' ? !empty($norm['caseSensitive']) : false,
        'rationale'     => (string) ($norm['rationale'] ?? ''),
    ], JSON_UNESCAPED_UNICODE));
}

/**
 * Idempotently load the SP 301 canonical bank into the v1 versioned schema and reconcile
 * starter fallback seed provenance against tracked items.
 *
 * @param list<array<string, mixed>> $trackedQuestions
 * @param list<array<string, mixed>> $fallbackSeed
 * @return array<string, mixed>
 */
function quizite_load_starter_bank(
    PDO $pdo,
    array $trackedQuestions,
    array $fallbackSeed = [],
    string $bankId = 'sp301'
): array {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $now = gmdate('c');

    $inserted = 0;
    $skippedExisting = 0;
    $reconciledMatches = [];

    $pdo->beginTransaction();
    try {
        // 1. Ensure starter bank exists without overwriting user edits if already present
        $bankExists = $pdo->prepare('SELECT id FROM banks WHERE id = :id LIMIT 1');
        $bankExists->execute([':id' => $bankId]);
        if ($bankExists->fetch() === false) {
            $pdo->prepare(
                'INSERT INTO banks (id, slug, title, subject, description, is_archived, created_at, updated_at)
                 VALUES (:id, :slug, :title, NULL, :desc, 0, :c, :u)'
            )->execute([
                ':id'    => $bankId,
                ':slug'  => $bankId,
                ':title' => 'SP 301: Social & Professional Issues',
                ':desc'  => 'Canonical 25-item SP 301 starter review bank (20 multiple-choice, 5 identification).',
                ':c'     => $now,
                ':u'     => $now,
            ]);
        }

        $findByFingerprint = $pdo->prepare(
            'SELECT id, legacy_source_id, current_revision_id FROM questions WHERE bank_id = :b AND content_fingerprint = :fp LIMIT 1'
        );
        $findByLegacyId = $pdo->prepare(
            'SELECT id, legacy_source_id, current_revision_id FROM questions WHERE bank_id = :b AND legacy_source_id = :lid LIMIT 1'
        );
        $insertQuestion = $pdo->prepare(
            'INSERT INTO questions (id, bank_id, legacy_source_id, content_fingerprint, current_revision_id, status, provenance, created_at, updated_at)
             VALUES (:id, :b, :lid, :fp, :rid, :st, :prov, :c, :u)'
        );
        $insertRevision = $pdo->prepare(
            'INSERT INTO question_revisions
                (id, question_id, revision_number, parent_revision_id, state, topic, q_type, prompt, correct_answer, aliases_json, case_sensitive, rationale, content_hash, created_at)
             VALUES
                (:id, :qid, 1, NULL, :st, :topic, :qt, :prompt, :ans, :aliases, :cs, :rat, :ch, :c)'
        );
        $insertChoice = $pdo->prepare(
            'INSERT INTO question_choices (id, revision_id, ordinal, choice_text, is_correct)
             VALUES (:id, :rid, :ord, :txt, :corr)'
        );

        /** @var array<string, array<string, mixed>> $trackedByFingerprint */
        $trackedByFingerprint = [];
        /** @var array<int, array<string, mixed>> $trackedByLegacyId */
        $trackedByLegacyId = [];

        // 2. Load each canonical tracked question idempotently
        foreach ($trackedQuestions as $idx => $rawRow) {
            $norm = normalize_question_record($rawRow);
            $legacyId = (int) ($norm['id'] > 0 ? $norm['id'] : ($idx + 1));
            $fingerprint = quizite_compute_content_fingerprint($norm);
            $revHash = quizite_compute_revision_hash($norm);

            $trackedByFingerprint[$fingerprint] = [
                'legacyId' => $legacyId,
                'record'   => $norm,
                'revHash'  => $revHash,
            ];
            $trackedByLegacyId[$legacyId] = [
                'legacyId'    => $legacyId,
                'record'      => $norm,
                'fingerprint' => $fingerprint,
            ];

            $findByFingerprint->execute([':b' => $bankId, ':fp' => $fingerprint]);
            $existing = $findByFingerprint->fetch();
            if ($existing === false) {
                $findByLegacyId->execute([':b' => $bankId, ':lid' => $legacyId]);
                $existing = $findByLegacyId->fetch();
            }

            if ($existing !== false) {
                $skippedExisting++;
                continue;
            }

            $qUid = sprintf('%s-q%02d', $bankId, $legacyId);
            $rUid = "{$qUid}-r1";

            $insertQuestion->execute([
                ':id'   => $qUid,
                ':b'    => $bankId,
                ':lid'  => $legacyId,
                ':fp'   => $fingerprint,
                ':rid'  => $rUid,
                ':st'   => 'published',
                ':prov' => 'bundled:api/data/questions.json',
                ':c'    => $now,
                ':u'    => $now,
            ]);

            $isId = ($norm['type'] === 'identification');
            $insertRevision->execute([
                ':id'      => $rUid,
                ':qid'     => $qUid,
                ':st'      => 'published',
                ':topic'   => $norm['topic'],
                ':qt'      => $norm['type'],
                ':prompt'  => $norm['prompt'],
                ':ans'     => $isId ? (string) $norm['answer'] : null,
                ':aliases' => $isId ? '[]' : null,
                ':cs'      => ($isId && !empty($norm['caseSensitive'])) ? 1 : 0,
                ':rat'     => $norm['rationale'],
                ':ch'      => $revHash,
                ':c'       => $now,
            ]);

            if (!$isId) {
                $options = array_values((array) ($norm['options'] ?? []));
                $ansIdx = (int) ($norm['answerIndex'] ?? 0);
                foreach ($options as $ord => $text) {
                    $insertChoice->execute([
                        ':id'   => "{$rUid}-c{$ord}",
                        ':rid'  => $rUid,
                        ':ord'  => $ord,
                        ':txt'  => (string) $text,
                        ':corr' => ($ord === $ansIdx) ? 1 : 0,
                    ]);
                }
            }

            $inserted++;
        }

        // 3. Reconcile starter fallback seed (helper.php IDs 1, 2, 3) by content & provenance
        $conflictSql = ($driver === 'mysql')
            ? 'INSERT IGNORE INTO reconciliation_conflicts
                (id, source_a, source_a_key, source_b, source_b_key, conflict_type, details_json, status, created_at)
               VALUES (:id, :sa, :sak, :sb, :sbk, :ct, :det, :st, :c)'
            : 'INSERT OR IGNORE INTO reconciliation_conflicts
                (id, source_a, source_a_key, source_b, source_b_key, conflict_type, details_json, status, created_at)
               VALUES (:id, :sa, :sak, :sb, :sbk, :ct, :det, :st, :c)';
        $insertConflict = $pdo->prepare($conflictSql);

        foreach ($fallbackSeed as $rawSeed) {
            $seedNorm = normalize_question_record($rawSeed);
            $seedId = (int) ($seedNorm['id'] ?? 0);
            $seedFp = quizite_compute_content_fingerprint($seedNorm);
            $seedRevHash = quizite_compute_revision_hash($seedNorm);

            $contentMatch = $trackedByFingerprint[$seedFp] ?? null;
            $idCollision = $trackedByLegacyId[$seedId] ?? null;

            if ($contentMatch !== null) {
                $matchedTrackedId = (int) $contentMatch['legacyId'];
                $rationaleDiffers = ($contentMatch['record']['rationale'] !== $seedNorm['rationale']);
                $idDiffers = ($matchedTrackedId !== $seedId);
                $collisionDifferentContent = (
                    $idCollision !== null
                    && $idCollision['fingerprint'] !== $seedFp
                );

                $conflictType = $collisionDifferentContent
                    ? 'id_overlap_different_content'
                    : ($idDiffers ? 'id_remap_same_content' : ($rationaleDiffers ? 'rationale_drift' : 'exact_duplicate'));

                $conflictId = "seed-reconcile-fallback-{$seedId}-tracked-{$matchedTrackedId}";
                $details = [
                    'fallbackId'                => $seedId,
                    'matchedTrackedId'          => $matchedTrackedId,
                    'matchedQuestionUid'        => sprintf('%s-q%02d', $bankId, $matchedTrackedId),
                    'collidingTrackedId'        => $collisionDifferentContent ? $seedId : null,
                    'rationaleWordingDiffers'   => $rationaleDiffers,
                    'fallbackRationale'         => $seedNorm['rationale'],
                    'trackedRationale'          => $contentMatch['record']['rationale'],
                    'sameContentFingerprint'    => true,
                    'sameRevisionHash'          => ($seedRevHash === $contentMatch['revHash']),
                    'resolutionNote'            => 'Canonical tracked api/data/questions.json record retained; fallback provenance preserved for review.',
                ];

                $insertConflict->execute([
                    ':id'  => $conflictId,
                    ':sa'  => 'helper.php:get_starter_question_seed',
                    ':sak' => (string) $seedId,
                    ':sb'  => 'api/data/questions.json',
                    ':sbk' => (string) $matchedTrackedId,
                    ':ct'  => $conflictType,
                    ':det' => json_encode($details, JSON_UNESCAPED_UNICODE),
                    ':st'  => 'open',
                    ':c'   => $now,
                ]);

                $reconciledMatches[] = [
                    'fallbackId'       => $seedId,
                    'matchedTrackedId' => $matchedTrackedId,
                    'conflictType'     => $conflictType,
                    'rationaleDiffers' => $rationaleDiffers,
                ];
            } else {
                // Unmatched fallback item: log as open conflict instead of silently discarding or overwriting
                $conflictId = "seed-unmatched-fallback-{$seedId}";
                $insertConflict->execute([
                    ':id'  => $conflictId,
                    ':sa'  => 'helper.php:get_starter_question_seed',
                    ':sak' => (string) $seedId,
                    ':sb'  => 'api/data/questions.json',
                    ':sbk' => 'unmatched',
                    ':ct'  => 'unmatched_seed_item',
                    ':det' => json_encode(['fallbackId' => $seedId, 'prompt' => $seedNorm['prompt']], JSON_UNESCAPED_UNICODE),
                    ':st'  => 'open',
                    ':c'   => $now,
                ]);
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $countsStmt = $pdo->prepare(
        "SELECT r.q_type, COUNT(*) AS cnt
         FROM questions q
         JOIN question_revisions r ON r.id = q.current_revision_id
         WHERE q.bank_id = :b AND q.status = 'published'
         GROUP BY r.q_type"
    );
    $countsStmt->execute([':b' => $bankId]);
    $mcqCount = 0;
    $idCount = 0;
    foreach ($countsStmt->fetchAll() as $row) {
        if ($row['q_type'] === 'mcq') {
            $mcqCount = (int) $row['cnt'];
        } elseif ($row['q_type'] === 'identification') {
            $idCount = (int) $row['cnt'];
        }
    }

    $openConflicts = (int) $pdo->query("SELECT COUNT(*) FROM reconciliation_conflicts WHERE status = 'open'")->fetchColumn();

    return [
        'bankId'                => $bankId,
        'totalActive'           => $mcqCount + $idCount,
        'mcqCount'              => $mcqCount,
        'identificationCount'   => $idCount,
        'inserted'              => $inserted,
        'skippedExisting'       => $skippedExisting,
        'reconciledSeedMatches' => $reconciledMatches,
        'openConflicts'         => $openConflicts,
    ];
}

/**
 * Fetch published questions for a bank with stable question/revision/choice identities
 * AND backward-compatible fields for existing api/start.php and api/grade.php endpoints.
 *
 * @return list<array<string, mixed>>
 */
function quizite_fetch_published_questions(PDO $pdo, string $bankId = 'sp301'): array
{
    $stmt = $pdo->prepare(
        "SELECT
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
         JOIN question_revisions r ON r.id = q.current_revision_id
         WHERE q.bank_id = :b AND q.status = 'published' AND r.state = 'published'
         ORDER BY COALESCE(q.legacy_source_id, 999999) ASC, q.id ASC"
    );
    $stmt->execute([':b' => $bankId]);
    $rows = $stmt->fetchAll();

    if (empty($rows)) {
        return [];
    }

    $choiceStmt = $pdo->prepare(
        'SELECT id, ordinal, choice_text, is_correct
         FROM question_choices
         WHERE revision_id = :rid
         ORDER BY ordinal ASC'
    );

    $questions = [];
    foreach ($rows as $idx => $row) {
        $type = ($row['q_type'] === 'identification') ? 'identification' : 'mcq';
        $q = [
            'id'             => $row['legacy_source_id'] !== null ? (int) $row['legacy_source_id'] : ($idx + 1),
            'questionUid'    => (string) $row['question_uid'],
            'bankId'         => (string) $row['bank_id'],
            'revisionId'     => (string) $row['revision_id'],
            'revisionNumber' => (int) $row['revision_number'],
            'topic'          => (string) $row['topic'],
            'type'           => $type,
            'prompt'         => (string) $row['prompt'],
            'rationale'      => (string) $row['rationale'],
        ];

        if ($type === 'mcq') {
            $choiceStmt->execute([':rid' => $row['revision_id']]);
            $choiceRows = $choiceStmt->fetchAll();
            $options = [];
            $choices = [];
            $answerIndex = 0;

            foreach ($choiceRows as $pos => $c) {
                $isCorrect = !empty($c['is_correct']);
                if ($isCorrect) {
                    $answerIndex = $pos;
                }
                $options[] = (string) $c['choice_text'];
                $choices[] = [
                    'id'        => (string) $c['id'],
                    'ordinal'   => (int) $c['ordinal'],
                    'text'      => (string) $c['choice_text'],
                    'isCorrect' => $isCorrect,
                ];
            }

            $q['options'] = $options;
            $q['choices'] = $choices;
            $q['answerIndex'] = $answerIndex;
        } else {
            $aliases = [];
            if (!empty($row['aliases_json'])) {
                $decoded = json_decode((string) $row['aliases_json'], true);
                if (is_array($decoded)) {
                    $aliases = array_values(array_map('strval', $decoded));
                }
            }
            $q['answer'] = (string) ($row['correct_answer'] ?? '');
            $q['aliases'] = $aliases;
            $q['caseSensitive'] = !empty($row['case_sensitive']);
        }

        $questions[] = $q;
    }

    return $questions;
}
