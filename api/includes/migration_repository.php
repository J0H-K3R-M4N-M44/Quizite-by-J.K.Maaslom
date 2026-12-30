<?php
declare(strict_types=1);

/**
 * Quizite B17 Legacy Import, Provenance Reconciliation & Paired Rollback Engine.
 *
 * Guarantees (S01 / S17 / S19 / R01 / R15 / R16 / T26):
 *   - Operates strictly on copied legacy JSON / DB sources; never mutates originals.
 *   - Matches questions by content fingerprint & prompt signature rather than blind numeric ID.
 *   - Preserves overlapping numeric IDs with different content as distinct UIDs + logs conflict.
 *   - Preserves existing canonical answer keys when incoming sources have conflicting keys and logs
 *     the conflicting candidate in reconciliation_conflicts for human review.
 *   - Imports legacy summary-only runs into legacy_summaries without fabricating item responses
 *     (unknown item answers remain explicitly unknown).
 *   - Repeat import is strictly idempotent (0 duplicate questions, conflicts, or legacy summaries).
 *   - Supports verified pre-migration B15 backup and paired rollback parity checks.
 */

/**
 * Compute a normalized (type + prompt) signature to detect conflicting keys on the same question prompt.
 *
 * @param array<string, mixed> $question
 */
function quizite_compute_prompt_signature(array $question): string
{
    $norm = normalize_question_record($question);
    $type = (string) ($norm['type'] ?? 'mcq');
    $prompt = quizite_normalize_fingerprint_text((string) ($norm['prompt'] ?? ''));
    return hash('sha256', (string) json_encode(['type' => $type, 'prompt' => $prompt], JSON_UNESCAPED_UNICODE));
}

/**
 * Extract legacy records read-only from a copied JSON directory (questions.json, preferences.json, runs.json).
 *
 * @return array{sourceName:string,questions:list<array<string,mixed>>,runs:list<array<string,mixed>>,preferences:?array<string,mixed>}
 */
function quizite_extract_legacy_json_source(string $dirPath, string $sourceName = 'legacy-json'): array
{
    $base = rtrim($dirPath, "/\\");
    $questions = read_json_file_at($base . '/questions.json');
    $runs = read_json_file_at($base . '/runs.json');
    $prefs = read_json_file_at($base . '/preferences.json');

    return [
        'sourceName'  => $sourceName,
        'questions'   => is_array($questions) ? array_values($questions) : [],
        'runs'        => is_array($runs) ? array_values($runs) : [],
        'preferences' => is_array($prefs) ? $prefs : null,
    ];
}

/**
 * Extract legacy records read-only from a copied SQL database matching api/sql/schema.sql
 * (tables: questions, user_preferences, quiz_runs — works with copied MariaDB/MySQL or SQLite fixtures).
 *
 * @return array{sourceName:string,questions:list<array<string,mixed>>,runs:list<array<string,mixed>>,preferences:?array<string,mixed>}
 */
function quizite_extract_legacy_db_source(PDO $legacyPdo, string $sourceName = 'legacy-db'): array
{
    $questions = [];
    try {
        $qStmt = $legacyPdo->query(
            'SELECT id, topic, q_type, prompt, options_json, correct_answer, case_sensitive, rationale
             FROM questions
             ORDER BY id ASC'
        );
        if ($qStmt) {
            $questions = $qStmt->fetchAll();
        }
    } catch (Throwable $e) {
        $questions = [];
    }

    $runs = [];
    try {
        $rStmt = $legacyPdo->query(
            'SELECT id, mode, topic, score, total_items, seconds_elapsed, missed_json, created_at
             FROM quiz_runs
             ORDER BY id ASC'
        );
        if ($rStmt) {
            foreach ($rStmt->fetchAll() as $row) {
                $missed = [];
                if (!empty($row['missed_json'])) {
                    $dec = json_decode((string) $row['missed_json'], true);
                    if (is_array($dec)) {
                        $missed = $dec;
                    }
                }
                $runs[] = [
                    'sourceRecordKey' => 'db-run-' . (string) ($row['id'] ?? ''),
                    'mode'            => (string) ($row['mode'] ?? 'practice'),
                    'topic'           => (string) ($row['topic'] ?? 'all'),
                    'score'           => (int) ($row['score'] ?? 0),
                    'total'           => (int) ($row['total_items'] ?? 0),
                    'secondsElapsed'  => (int) ($row['seconds_elapsed'] ?? 0),
                    'missed'          => $missed,
                    'recordedAt'      => (string) ($row['created_at'] ?? ''),
                ];
            }
        }
    } catch (Throwable $e) {
        $runs = [];
    }

    $prefs = null;
    try {
        $pStmt = $legacyPdo->prepare(
            'SELECT confirm_identification, exam_seconds_per_question
             FROM user_preferences
             WHERE pref_key = :pk
             LIMIT 1'
        );
        $pStmt->execute([':pk' => 'default']);
        $pRow = $pStmt->fetch();
        if ($pRow !== false) {
            $prefs = [
                'confirmIdentification'  => !empty($pRow['confirm_identification']),
                'examSecondsPerQuestion' => normalize_exam_seconds_per_question($pRow['exam_seconds_per_question'] ?? 60),
            ];
        }
    } catch (Throwable $e) {
        $prefs = null;
    }

    return [
        'sourceName'  => $sourceName,
        'questions'   => $questions,
        'runs'        => $runs,
        'preferences' => $prefs,
    ];
}

/**
 * Compute a deterministic key for a legacy summary run so repeat imports never duplicate.
 *
 * @param array<string, mixed> $run
 */
function quizite_legacy_run_record_key(array $run): string
{
    if (!empty($run['sourceRecordKey'])) {
        return substr(trim((string) $run['sourceRecordKey']), 0, 96);
    }
    if (isset($run['id']) && $run['id'] !== '' && $run['id'] !== null) {
        return 'id-' . substr(trim((string) $run['id']), 0, 80);
    }

    $canonical = [
        'mode'           => (($run['mode'] ?? 'practice') === 'exam') ? 'exam' : 'practice',
        'topic'          => (string) ($run['topic'] ?? 'all'),
        'score'          => (int) ($run['score'] ?? 0),
        'total'          => (int) ($run['total'] ?? $run['total_items'] ?? 0),
        'secondsElapsed' => (int) ($run['secondsElapsed'] ?? $run['seconds_elapsed'] ?? 0),
        'recordedAt'     => (string) ($run['recordedAt'] ?? $run['created_at'] ?? ''),
        'missed'         => isset($run['missed']) && is_array($run['missed']) ? $run['missed'] : [],
    ];
    return 'hash-' . substr(hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_UNICODE)), 0, 32);
}

/**
 * Idempotently import one or more copied legacy sources into the v1 workspace (B17/T26).
 *
 * @param list<array{sourceName:string,questions?:list<array<string,mixed>>,runs?:list<array<string,mixed>>,preferences?:?array<string,mixed>}> $sources
 * @return array<string, mixed>
 */
function quizite_import_legacy_sources(PDO $pdo, array $sources, string $bankId = 'sp301'): array
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $now = quizite_iso_from_ts(quizite_now_ts());

    $stats = [
        'ok'                               => true,
        'bankId'                           => $bankId,
        'sourcesProcessed'                 => 0,
        'questionsProcessed'               => 0,
        'questionsInserted'                => 0,
        'questionsMatchedByContent'        => 0,
        'questionsSkippedKeyConflict'      => 0,
        'questionsInsertedWithIdOverlap'   => 0,
        'conflictsRecordedNew'             => 0,
        'conflictsAlreadyPresent'          => 0,
        'legacySummariesProcessed'         => 0,
        'legacySummariesInserted'          => 0,
        'legacySummariesSkippedDuplicate'  => 0,
        'preferencesApplied'               => 0,
        'preferencesKeptExisting'          => 0,
        'reconciledRecords'                => [],
    ];

    quizite_with_write_tx($pdo, static function (PDO $tx) use ($driver, $now, $sources, $bankId, &$stats): void {
        // Ensure target bank exists
        $bankStmt = $tx->prepare('SELECT id FROM banks WHERE id = :id LIMIT 1');
        $bankStmt->execute([':id' => $bankId]);
        if ($bankStmt->fetch() === false) {
            $tx->prepare(
                'INSERT INTO banks (id, slug, title, subject, description, is_archived, created_at, updated_at)
                 VALUES (:id, :slug, :title, NULL, :desc, 0, :c, :u)'
            )->execute([
                ':id'    => $bankId,
                ':slug'  => $bankId,
                ':title' => 'SP 301: Social & Professional Issues',
                ':desc'  => 'Target bank created for legacy migration.',
                ':c'     => $now,
                ':u'     => $now,
            ]);
        }

        // Index existing bank questions by content_fingerprint, prompt_signature, and legacy_source_id
        $existingStmt = $tx->prepare(
            'SELECT q.id AS question_uid, q.legacy_source_id, q.content_fingerprint, q.provenance, q.current_revision_id,
                    r.topic, r.q_type, r.prompt, r.correct_answer, r.case_sensitive, r.rationale, r.content_hash
             FROM questions q
             LEFT JOIN question_revisions r ON r.id = q.current_revision_id
             WHERE q.bank_id = :b
             ORDER BY q.id ASC'
        );
        $existingStmt->execute([':b' => $bankId]);

        $choiceLookup = $tx->prepare(
            'SELECT ordinal, choice_text, is_correct FROM question_choices WHERE revision_id = :rid ORDER BY ordinal ASC'
        );

        /** @var array<string, array<string, mixed>> $byFingerprint */
        $byFingerprint = [];
        /** @var array<string, array<string, mixed>> $byPromptSig */
        $byPromptSig = [];
        /** @var array<int, list<array<string, mixed>>> $byLegacyId */
        $byLegacyId = [];

        foreach ($existingStmt->fetchAll() as $row) {
            $qType = ($row['q_type'] === 'identification') ? 'identification' : 'mcq';
            $options = [];
            $answerIndex = 0;
            $correctText = (string) ($row['correct_answer'] ?? '');
            if ($qType === 'mcq' && !empty($row['current_revision_id'])) {
                $choiceLookup->execute([':rid' => $row['current_revision_id']]);
                foreach ($choiceLookup->fetchAll() as $pos => $c) {
                    $options[] = (string) $c['choice_text'];
                    if (!empty($c['is_correct'])) {
                        $answerIndex = $pos;
                        $correctText = (string) $c['choice_text'];
                    }
                }
            }

            $entry = [
                'questionUid'    => (string) $row['question_uid'],
                'legacySourceId' => $row['legacy_source_id'] !== null ? (int) $row['legacy_source_id'] : null,
                'fingerprint'    => (string) $row['content_fingerprint'],
                'provenance'     => (string) $row['provenance'],
                'type'           => $qType,
                'topic'          => (string) ($row['topic'] ?? ''),
                'prompt'         => (string) ($row['prompt'] ?? ''),
                'options'        => $options,
                'answerIndex'    => $answerIndex,
                'correctAnswer'  => $correctText,
                'caseSensitive'  => !empty($row['case_sensitive']),
                'rationale'      => (string) ($row['rationale'] ?? ''),
                'revisionHash'   => (string) ($row['content_hash'] ?? ''),
            ];
            $pSig = quizite_compute_prompt_signature([
                'type'   => $qType,
                'prompt' => $entry['prompt'],
            ]);

            $byFingerprint[$entry['fingerprint']] = $entry;
            if (!isset($byPromptSig[$pSig])) {
                $byPromptSig[$pSig] = $entry;
            }
            if ($entry['legacySourceId'] !== null) {
                $byLegacyId[$entry['legacySourceId']][] = $entry;
            }
        }

        $insertQuestion = $tx->prepare(
            'INSERT INTO questions (id, bank_id, legacy_source_id, content_fingerprint, current_revision_id, status, provenance, created_at, updated_at)
             VALUES (:id, :b, :lid, :fp, :rid, :st, :prov, :c, :u)'
        );
        $insertRevision = $tx->prepare(
            'INSERT INTO question_revisions
                (id, question_id, revision_number, parent_revision_id, state, topic, q_type, prompt, correct_answer, aliases_json, case_sensitive, rationale, content_hash, created_at)
             VALUES
                (:id, :qid, 1, NULL, :st, :topic, :qt, :prompt, :ans, :aliases, :cs, :rat, :ch, :c)'
        );
        $insertChoice = $tx->prepare(
            'INSERT INTO question_choices (id, revision_id, ordinal, choice_text, is_correct)
             VALUES (:id, :rid, :ord, :txt, :corr)'
        );

        $conflictSql = ($driver === 'mysql')
            ? 'INSERT IGNORE INTO reconciliation_conflicts
                (id, source_a, source_a_key, source_b, source_b_key, conflict_type, details_json, status, created_at)
               VALUES (:id, :sa, :sak, :sb, :sbk, :ct, :det, :st, :c)'
            : 'INSERT OR IGNORE INTO reconciliation_conflicts
                (id, source_a, source_a_key, source_b, source_b_key, conflict_type, details_json, status, created_at)
               VALUES (:id, :sa, :sak, :sb, :sbk, :ct, :det, :st, :c)';
        $insertConflict = $tx->prepare($conflictSql);

        $legacySql = ($driver === 'mysql')
            ? 'INSERT IGNORE INTO legacy_summaries
                (id, source_name, source_record_key, mode, topic, score, total_items, seconds_elapsed, missed_json, recorded_at, imported_at)
               VALUES (:id, :sn, :sk, :mode, :topic, :sc, :tot, :sec, :mj, :rec, :imp)'
            : 'INSERT OR IGNORE INTO legacy_summaries
                (id, source_name, source_record_key, mode, topic, score, total_items, seconds_elapsed, missed_json, recorded_at, imported_at)
               VALUES (:id, :sn, :sk, :mode, :topic, :sc, :tot, :sec, :mj, :rec, :imp)';
        $insertLegacySummary = $tx->prepare($legacySql);

        $recordConflict = static function (
            string $conflictId,
            string $sourceA,
            string $sourceAKey,
            string $sourceB,
            string $sourceBKey,
            string $conflictType,
            array $details
        ) use ($insertConflict, $now, &$stats): void {
            $safeId = substr($conflictId, 0, 96);
            $insertConflict->execute([
                ':id'  => $safeId,
                ':sa'  => substr($sourceA, 0, 120),
                ':sak' => substr($sourceAKey, 0, 64),
                ':sb'  => substr($sourceB, 0, 120),
                ':sbk' => substr($sourceBKey, 0, 64),
                ':ct'  => substr($conflictType, 0, 48),
                ':det' => json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':st'  => 'open',
                ':c'   => $now,
            ]);
            if ($insertConflict->rowCount() > 0) {
                $stats['conflictsRecordedNew']++;
            } else {
                $stats['conflictsAlreadyPresent']++;
            }
        };

        foreach ($sources as $source) {
            $sourceName = trim((string) ($source['sourceName'] ?? 'legacy-source'));
            if ($sourceName === '') {
                $sourceName = 'legacy-source';
            }
            $stats['sourcesProcessed']++;

            // 1. Reconcile legacy questions by content & provenance
            foreach ((array) ($source['questions'] ?? []) as $idx => $rawQ) {
                if (!is_array($rawQ)) {
                    continue;
                }
                $norm = normalize_question_record($rawQ);
                if (trim((string) $norm['prompt']) === '') {
                    continue;
                }

                $stats['questionsProcessed']++;
                $legacyId = (int) ($norm['id'] > 0 ? $norm['id'] : ($idx + 1));
                $fp = quizite_compute_content_fingerprint($norm);
                $pSig = quizite_compute_prompt_signature($norm);
                $revHash = quizite_compute_revision_hash($norm);
                $incomingKeyText = $norm['type'] === 'mcq'
                    ? (string) (($norm['options'][$norm['answerIndex']] ?? ''))
                    : (string) ($norm['answer'] ?? '');

                // Case A: Exact content match (same type, prompt, options, and answer key)
                if (isset($byFingerprint[$fp])) {
                    $existing = $byFingerprint[$fp];
                    $stats['questionsMatchedByContent']++;

                    $idDiffers = ($existing['legacySourceId'] !== null && $existing['legacySourceId'] !== $legacyId);
                    $rationaleDiffers = ($existing['rationale'] !== $norm['rationale']);
                    $alreadyMigratedSameSource = (
                        $existing['provenance'] === ('migrated:' . $sourceName)
                        && $existing['legacySourceId'] === $legacyId
                        && !$rationaleDiffers
                    );

                    $sameIdOtherContent = false;
                    if (!$alreadyMigratedSameSource) {
                        foreach ($byLegacyId[$legacyId] ?? [] as $colliding) {
                            if ($colliding['fingerprint'] !== $fp) {
                                $sameIdOtherContent = true;
                                break;
                            }
                        }
                    }

                    if (!$alreadyMigratedSameSource && ($idDiffers || $rationaleDiffers || $sameIdOtherContent)) {
                        $cType = $sameIdOtherContent
                            ? 'id_overlap_different_content'
                            : ($idDiffers ? 'id_remap_same_content' : 'rationale_drift');
                        $cId = 'mig-' . substr(hash('sha256', "{$sourceName}|{$legacyId}|{$existing['questionUid']}|{$cType}"), 0, 24);
                        $recordConflict(
                            $cId,
                            $sourceName,
                            (string) $legacyId,
                            $existing['provenance'],
                            $existing['questionUid'],
                            $cType,
                            [
                                'incomingSource'       => $sourceName,
                                'incomingLegacyId'     => $legacyId,
                                'matchedQuestionUid'   => $existing['questionUid'],
                                'matchedLegacyId'      => $existing['legacySourceId'],
                                'rationaleDiffers'     => $rationaleDiffers,
                                'incomingRationale'    => $norm['rationale'],
                                'existingRationale'    => $existing['rationale'],
                                'resolutionNote'       => 'Matched existing question by content fingerprint; no duplicate created.',
                            ]
                        );
                    }

                    $stats['reconciledRecords'][] = [
                        'source'             => $sourceName,
                        'incomingLegacyId'   => $legacyId,
                        'action'             => 'matched_existing',
                        'matchedQuestionUid' => $existing['questionUid'],
                    ];
                    continue;
                }

                // Case B: Same prompt & type, CONFLICTING answer key or options -> preserve existing + log open conflict!
                if (isset($byPromptSig[$pSig])) {
                    $existing = $byPromptSig[$pSig];
                    $stats['questionsSkippedKeyConflict']++;
                    $cId = 'mig-key-' . substr(hash('sha256', "{$sourceName}|{$legacyId}|{$existing['questionUid']}|{$fp}"), 0, 24);
                    $recordConflict(
                        $cId,
                        $sourceName,
                        (string) $legacyId,
                        $existing['provenance'],
                        $existing['questionUid'],
                        'conflicting_answer_key',
                        [
                            'incomingSource'     => $sourceName,
                            'incomingLegacyId'   => $legacyId,
                            'existingQuestionUid'=> $existing['questionUid'],
                            'prompt'             => $norm['prompt'],
                            'existingKey'        => $existing['correctAnswer'],
                            'incomingKey'        => $incomingKeyText,
                            'existingOptions'    => $existing['options'],
                            'incomingOptions'    => $norm['type'] === 'mcq' ? (array) ($norm['options'] ?? []) : null,
                            'incomingRationale'  => $norm['rationale'],
                            'resolutionNote'     => 'Existing canonical key preserved; conflicting legacy answer key retained for manual review.',
                        ]
                    );
                    $stats['reconciledRecords'][] = [
                        'source'             => $sourceName,
                        'incomingLegacyId'   => $legacyId,
                        'action'             => 'conflict_key_preserved_existing',
                        'matchedQuestionUid' => $existing['questionUid'],
                    ];
                    continue;
                }

                // Case C: Distinct new content (possibly with overlapping numeric legacy ID) -> insert with deterministic stable UID
                $qUid = 'leg-' . substr($bankId, 0, 16) . '-' . substr($fp, 0, 12);
                $rUid = "{$qUid}-r1";
                $isId = ($norm['type'] === 'identification');

                $insertQuestion->execute([
                    ':id'   => $qUid,
                    ':b'    => $bankId,
                    ':lid'  => $legacyId,
                    ':fp'   => $fp,
                    ':rid'  => $rUid,
                    ':st'   => 'published',
                    ':prov' => 'migrated:' . $sourceName,
                    ':c'    => $now,
                    ':u'    => $now,
                ]);

                $insertRevision->execute([
                    ':id'      => $rUid,
                    ':qid'     => $qUid,
                    ':st'      => 'published',
                    ':topic'   => $norm['topic'],
                    ':qt'      => $norm['type'],
                    ':prompt'  => $norm['prompt'],
                    ':ans'     => $isId ? (string) ($norm['answer'] ?? '') : null,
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

                $stats['questionsInserted']++;

                // Check for numeric legacy ID overlap with a different existing item
                if (!empty($byLegacyId[$legacyId])) {
                    $stats['questionsInsertedWithIdOverlap']++;
                    $colliding = $byLegacyId[$legacyId][0];
                    $cId = 'mig-id-' . substr(hash('sha256', "{$sourceName}|{$legacyId}|{$qUid}|{$colliding['questionUid']}"), 0, 24);
                    $recordConflict(
                        $cId,
                        $sourceName,
                        (string) $legacyId,
                        $colliding['provenance'],
                        $colliding['questionUid'],
                        'id_overlap_different_content',
                        [
                            'overlappingNumericId' => $legacyId,
                            'importedQuestionUid'  => $qUid,
                            'existingQuestionUid'  => $colliding['questionUid'],
                            'importedPrompt'       => $norm['prompt'],
                            'existingPrompt'       => $colliding['prompt'],
                            'resolutionNote'       => 'Both distinct items preserved under stable UIDs despite overlapping legacy numeric ID.',
                        ]
                    );
                }

                $newEntry = [
                    'questionUid'    => $qUid,
                    'legacySourceId' => $legacyId,
                    'fingerprint'    => $fp,
                    'provenance'     => 'migrated:' . $sourceName,
                    'type'           => $norm['type'],
                    'topic'          => $norm['topic'],
                    'prompt'         => $norm['prompt'],
                    'options'        => $isId ? [] : array_values((array) ($norm['options'] ?? [])),
                    'answerIndex'    => $isId ? 0 : (int) ($norm['answerIndex'] ?? 0),
                    'correctAnswer'  => $incomingKeyText,
                    'caseSensitive'  => ($isId && !empty($norm['caseSensitive'])),
                    'rationale'      => $norm['rationale'],
                    'revisionHash'   => $revHash,
                ];
                $byFingerprint[$fp] = $newEntry;
                if (!isset($byPromptSig[$pSig])) {
                    $byPromptSig[$pSig] = $newEntry;
                }
                $byLegacyId[$legacyId][] = $newEntry;

                $stats['reconciledRecords'][] = [
                    'source'              => $sourceName,
                    'incomingLegacyId'    => $legacyId,
                    'action'              => 'inserted_distinct',
                    'importedQuestionUid' => $qUid,
                ];
            }

            // 2. Import legacy summary-only runs into legacy_summaries (NEVER fabricating item answers!)
            foreach ((array) ($source['runs'] ?? []) as $rawRun) {
                if (!is_array($rawRun)) {
                    continue;
                }
                $stats['legacySummariesProcessed']++;
                $recKey = quizite_legacy_run_record_key($rawRun);
                $summaryId = 'legsum-' . substr(hash('sha256', "{$sourceName}|{$recKey}"), 0, 24);

                $mode = (($rawRun['mode'] ?? 'practice') === 'exam') ? 'exam' : 'practice';
                $topic = (string) ($rawRun['topic'] ?? 'all');
                $score = max(0, (int) ($rawRun['score'] ?? 0));
                $total = max(0, (int) ($rawRun['total'] ?? $rawRun['total_items'] ?? 0));
                $seconds = max(0, (int) ($rawRun['secondsElapsed'] ?? $rawRun['seconds_elapsed'] ?? 0));
                $missed = isset($rawRun['missed']) && is_array($rawRun['missed']) ? array_values($rawRun['missed']) : [];
                $recordedAtRaw = trim((string) ($rawRun['recordedAt'] ?? $rawRun['created_at'] ?? ''));
                $recordedAt = $recordedAtRaw !== '' ? $recordedAtRaw : null;

                $insertLegacySummary->execute([
                    ':id'    => $summaryId,
                    ':sn'    => substr($sourceName, 0, 120),
                    ':sk'    => $recKey,
                    ':mode'  => $mode,
                    ':topic' => substr($topic, 0, 120),
                    ':sc'    => $score,
                    ':tot'   => $total,
                    ':sec'   => $seconds,
                    ':mj'    => json_encode($missed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ':rec'   => $recordedAt,
                    ':imp'   => $now,
                ]);

                if ($insertLegacySummary->rowCount() > 0) {
                    $stats['legacySummariesInserted']++;
                } else {
                    $stats['legacySummariesSkippedDuplicate']++;
                }
            }

            // 3. Reconcile legacy preferences without clobbering existing v1 preferences
            if (isset($source['preferences']) && is_array($source['preferences'])) {
                $incomingPrefs = [
                    'confirmIdentification'  => array_key_exists('confirmIdentification', $source['preferences'])
                        ? filter_var($source['preferences']['confirmIdentification'], FILTER_VALIDATE_BOOLEAN)
                        : true,
                    'examSecondsPerQuestion' => normalize_exam_seconds_per_question(
                        $source['preferences']['examSecondsPerQuestion'] ?? 60
                    ),
                ];
                $existingPrefs = quizite_load_v1_preferences($tx);
                if ($existingPrefs === null) {
                    quizite_save_v1_preferences($tx, $incomingPrefs);
                    $stats['preferencesApplied']++;
                } else {
                    $stats['preferencesKeptExisting']++;
                    if (
                        $existingPrefs['confirmIdentification'] !== $incomingPrefs['confirmIdentification']
                        || $existingPrefs['examSecondsPerQuestion'] !== $incomingPrefs['examSecondsPerQuestion']
                    ) {
                        $cId = 'mig-pref-' . substr(hash('sha256', "{$sourceName}|" . json_encode($incomingPrefs)), 0, 24);
                        $recordConflict(
                            $cId,
                            $sourceName,
                            'preferences:default',
                            'v1_user_preferences',
                            'default',
                            'preference_drift',
                            [
                                'existingPreferences' => $existingPrefs,
                                'incomingPreferences' => $incomingPrefs,
                                'resolutionNote'      => 'Existing v1 preferences retained; legacy preference values logged for review.',
                            ]
                        );
                    }
                }
            }
        }
    });

    return $stats;
}

/**
 * Compute an exact deterministic workspace parity signature (row counts + canonical tables SHA-256)
 * for verifying paired rollback parity (B17/T26) and isolated restore parity (B15/T22).
 *
 * @return array{tablesSha256:string,tableCounts:array<string,int>}
 */
function quizite_workspace_parity_signature(PDO $pdo): array
{
    $backup = quizite_export_workspace_backup($pdo);
    $tables = (array) ($backup['tables'] ?? []);
    $tableCounts = [];
    foreach (quizite_backup_table_specs() as $tableName => $_spec) {
        $tableCounts[$tableName] = count($tables[$tableName] ?? []);
    }

    return [
        'tablesSha256' => (string) $backup['integritySha256'],
        'tableCounts'  => $tableCounts,
    ];
}
