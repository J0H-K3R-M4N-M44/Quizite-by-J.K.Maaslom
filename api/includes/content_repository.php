<?php
declare(strict_types=1);

/**
 * Quizite B07 Content Repository: Banks, Drafts, Validation, Identification Aliases/Case Policy,
 * Immutable Published Revisions, Archiving, and Learner Preview.
 */

/**
 * Open the versioned PDO store and idempotently ensure the canonical SP 301 bank is loaded.
 */
function quizite_ensure_v1_ready(): PDO
{
    $pdo = quizite_open_store_pdo(true);
    if (!$pdo) {
        throw new RuntimeException('Versioned local storage is unavailable.');
    }

    $hasSp301 = (int) $pdo->query("SELECT COUNT(*) FROM banks WHERE id = 'sp301'")->fetchColumn();
    if ($hasSp301 === 0) {
        $tracked = read_seed_json_store('questions.json');
        if (is_array($tracked) && !empty($tracked)) {
            $fallback = function_exists('get_starter_question_seed') ? get_starter_question_seed() : [];
            quizite_load_starter_bank($pdo, $tracked, $fallback, 'sp301');
        }
    }

    return $pdo;
}

/**
 * Generate a URL-safe unique slug/ID from a title.
 */
function quizite_make_slug(string $title, string $prefix = 'bank'): string
{
    $base = strtolower(trim($title));
    $base = preg_replace('/[^a-z0-9]+/', '-', $base) ?? '';
    $base = trim($base, '-');
    if ($base === '') {
        $base = $prefix;
    }
    return substr($base, 0, 40) . '-' . bin2hex(random_bytes(3));
}

/**
 * Normalize an alias list from either an array or a newline/comma-separated string.
 *
 * @param mixed $rawAliases
 * @return list<string>
 */
function quizite_normalize_aliases($rawAliases): array
{
    $items = [];
    if (is_string($rawAliases)) {
        $parts = preg_split('/[\r\n,]+/', $rawAliases);
        $items = is_array($parts) ? $parts : [];
    } elseif (is_array($rawAliases)) {
        $items = $rawAliases;
    }

    $clean = [];
    $seen = [];
    foreach ($items as $entry) {
        $trimmed = trim((string) $entry);
        $trimmed = preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;
        if ($trimmed === '') {
            continue;
        }
        $key = $trimmed;
        if (!isset($seen[$key])) {
            $seen[$key] = true;
            $clean[] = $trimmed;
        }
    }

    return $clean;
}

/**
 * List banks with live counts and distinct topics/subjects.
 *
 * @param array<string, mixed> $filters
 * @return array{banks:list<array<string,mixed>>,subjects:list<string>}
 */
function quizite_list_banks(PDO $pdo, array $filters = []): array
{
    $subjectFilter = isset($filters['subject']) ? trim((string) $filters['subject']) : '';
    $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
    $includeArchived = !empty($filters['includeArchived']);

    $sql = 'SELECT id, slug, title, subject, description, is_archived, created_at, updated_at
            FROM banks
            WHERE 1=1';
    $params = [];

    if (!$includeArchived) {
        $sql .= ' AND is_archived = 0';
    }
    if ($subjectFilter === '__standalone__') {
        $sql .= " AND (subject IS NULL OR TRIM(subject) = '')";
    } elseif ($subjectFilter !== '' && $subjectFilter !== 'all') {
        $sql .= ' AND subject = :subject';
        $params[':subject'] = $subjectFilter;
    }
    if ($search !== '') {
        $sql .= ' AND (LOWER(title) LIKE :search OR LOWER(COALESCE(subject, \'\')) LIKE :search OR LOWER(description) LIKE :search)';
        $params[':search'] = '%' . strtolower($search) . '%';
    }
    $sql .= " ORDER BY CASE WHEN id = 'sp301' THEN 0 ELSE 1 END, created_at ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $statusStmt = $pdo->prepare(
        'SELECT status, COUNT(*) AS cnt FROM questions WHERE bank_id = :b GROUP BY status'
    );
    $typeStmt = $pdo->prepare(
        "SELECT r.q_type, COUNT(*) AS cnt
         FROM questions q
         JOIN question_revisions r ON r.id = q.current_revision_id
         WHERE q.bank_id = :b AND q.status = 'published' AND r.state = 'published'
         GROUP BY r.q_type"
    );
    $topicStmt = $pdo->prepare(
        "SELECT DISTINCT r.topic
         FROM questions q
         JOIN question_revisions r ON r.id = q.current_revision_id
         WHERE q.bank_id = :b AND q.status = 'published' AND r.state = 'published'
         ORDER BY r.topic ASC"
    );

    $banks = [];
    foreach ($rows as $row) {
        $bankId = (string) $row['id'];
        $statusStmt->execute([':b' => $bankId]);
        $counts = ['published' => 0, 'draft' => 0, 'archived' => 0];
        foreach ($statusStmt->fetchAll() as $sRow) {
            $st = (string) $sRow['status'];
            if (array_key_exists($st, $counts)) {
                $counts[$st] = (int) $sRow['cnt'];
            }
        }

        $typeStmt->execute([':b' => $bankId]);
        $mcqCount = 0;
        $idCount = 0;
        foreach ($typeStmt->fetchAll() as $tRow) {
            if ($tRow['q_type'] === 'mcq') {
                $mcqCount = (int) $tRow['cnt'];
            } elseif ($tRow['q_type'] === 'identification') {
                $idCount = (int) $tRow['cnt'];
            }
        }

        $topicStmt->execute([':b' => $bankId]);
        $topics = array_values(array_map('strval', $topicStmt->fetchAll(PDO::FETCH_COLUMN)));

        $banks[] = [
            'id'                  => $bankId,
            'slug'                => (string) $row['slug'],
            'title'               => (string) $row['title'],
            'subject'             => $row['subject'] !== null && trim((string) $row['subject']) !== '' ? (string) $row['subject'] : null,
            'description'         => (string) $row['description'],
            'isArchived'          => !empty($row['is_archived']),
            'publishedCount'      => $counts['published'],
            'draftCount'          => $counts['draft'],
            'archivedCount'       => $counts['archived'],
            'mcqCount'            => $mcqCount,
            'identificationCount' => $idCount,
            'topics'              => $topics,
            'createdAt'           => (string) $row['created_at'],
            'updatedAt'           => (string) $row['updated_at'],
        ];
    }

    $subjects = array_values(array_filter(
        array_map('strval', $pdo->query(
            "SELECT DISTINCT subject FROM banks WHERE is_archived = 0 AND subject IS NOT NULL AND TRIM(subject) != '' ORDER BY subject ASC"
        )->fetchAll(PDO::FETCH_COLUMN)),
        static fn (string $s): bool => $s !== ''
    ));

    return [
        'banks'    => $banks,
        'subjects' => $subjects,
    ];
}

/**
 * Create a new bank (standalone when subject is omitted/empty, or grouped under a subject).
 *
 * @param array<string, mixed> $input
 * @return array{ok:bool,bank?:array<string,mixed>,error?:string,fieldErrors?:array<string,string>}
 */
function quizite_create_bank(PDO $pdo, array $input): array
{
    $title = trim((string) ($input['title'] ?? ''));
    $subjectRaw = isset($input['subject']) ? trim((string) $input['subject']) : '';
    $subject = ($subjectRaw !== '') ? $subjectRaw : null;
    $description = trim((string) ($input['description'] ?? ''));

    $fieldErrors = [];
    if ($title === '') {
        $fieldErrors['title'] = 'Enter a bank name.';
    } elseif (strlen($title) > 160) {
        $fieldErrors['title'] = 'Bank name must be 160 characters or fewer.';
    }
    if ($subject !== null && strlen($subject) > 100) {
        $fieldErrors['subject'] = 'Subject name must be 100 characters or fewer.';
    }

    if (!empty($fieldErrors)) {
        return [
            'ok'          => false,
            'error'       => 'Please fix the highlighted bank fields.',
            'fieldErrors' => $fieldErrors,
        ];
    }

    $id = quizite_make_slug($title, 'bank');
    $now = gmdate('c');

    $pdo->prepare(
        'INSERT INTO banks (id, slug, title, subject, description, is_archived, created_at, updated_at)
         VALUES (:id, :slug, :title, :subject, :desc, 0, :c, :u)'
    )->execute([
        ':id'      => $id,
        ':slug'    => $id,
        ':title'   => $title,
        ':subject' => $subject,
        ':desc'    => $description,
        ':c'       => $now,
        ':u'       => $now,
    ]);

    return [
        'ok'   => true,
        'bank' => [
            'id'                  => $id,
            'slug'                => $id,
            'title'               => $title,
            'subject'             => $subject,
            'description'         => $description,
            'isArchived'          => false,
            'publishedCount'      => 0,
            'draftCount'          => 0,
            'archivedCount'       => 0,
            'mcqCount'            => 0,
            'identificationCount' => 0,
            'topics'              => [],
            'createdAt'           => $now,
            'updatedAt'           => $now,
        ],
    ];
}

/**
 * Validate a question payload for draft saving ($forPublish=false) or publishing ($forPublish=true).
 * Preserves all valid user inputs in `normalized` so the UI never loses entries on validation failure.
 *
 * @param array<string, mixed> $input
 * @return array{valid:bool,fieldErrors:array<string,string>,normalized:array<string,mixed>}
 */
function quizite_validate_question_payload(PDO $pdo, array $input, bool $forPublish): array
{
    $bankId = trim((string) ($input['bankId'] ?? ''));
    $questionUid = trim((string) ($input['questionUid'] ?? ''));
    $typeRaw = strtolower(trim((string) ($input['type'] ?? 'mcq')));
    $type = ($typeRaw === 'identification') ? 'identification' : 'mcq';
    $topic = trim((string) ($input['topic'] ?? ''));
    $prompt = trim((string) ($input['prompt'] ?? ''));
    $rationale = trim((string) ($input['rationale'] ?? ''));

    $fieldErrors = [];

    if ($bankId === '') {
        $fieldErrors['bankId'] = 'Select a target question bank.';
    } else {
        $bStmt = $pdo->prepare('SELECT id FROM banks WHERE id = :id AND is_archived = 0 LIMIT 1');
        $bStmt->execute([':id' => $bankId]);
        if ($bStmt->fetch() === false) {
            $fieldErrors['bankId'] = 'The selected question bank does not exist.';
        }
    }

    if ($forPublish && $prompt === '') {
        $fieldErrors['prompt'] = 'Enter a question prompt before publishing.';
    }

    $normalized = [
        'bankId'      => $bankId,
        'questionUid' => $questionUid,
        'type'        => $type,
        'topic'       => $topic !== '' ? $topic : ($forPublish ? 'General' : ''),
        'prompt'      => $prompt,
        'rationale'   => $rationale,
    ];

    if ($type === 'mcq') {
        $rawOptions = isset($input['options']) && is_array($input['options']) ? $input['options'] : [];
        $cleanOptions = [];
        $nonEmptyIndices = [];

        foreach (array_values($rawOptions) as $idx => $opt) {
            $text = trim((string) $opt);
            $cleanOptions[] = $text;
            if ($text !== '') {
                $nonEmptyIndices[] = $idx;
            }
        }

        // Accept either correctIndices (array, allows catching 0 or 2+ keys per T04) or single answerIndex
        $correctIndices = [];
        if (array_key_exists('correctIndices', $input) && is_array($input['correctIndices'])) {
            foreach ($input['correctIndices'] as $ci) {
                if (is_numeric($ci)) {
                    $intIdx = (int) $ci;
                    if (!in_array($intIdx, $correctIndices, true)) {
                        $correctIndices[] = $intIdx;
                    }
                }
            }
        } elseif (array_key_exists('answerIndex', $input) && $input['answerIndex'] !== null && $input['answerIndex'] !== '') {
            if (is_numeric($input['answerIndex']) && (int) $input['answerIndex'] >= 0) {
                $correctIndices[] = (int) $input['answerIndex'];
            }
        }

        $normalized['options'] = $cleanOptions;
        $normalized['correctIndices'] = $correctIndices;

        if ($forPublish) {
            $finalOptions = [];
            $indexMap = [];
            foreach ($cleanOptions as $origIdx => $optText) {
                if ($optText !== '') {
                    $indexMap[$origIdx] = count($finalOptions);
                    $finalOptions[] = $optText;
                }
            }

            if (count($finalOptions) < 2) {
                $fieldErrors['options'] = 'Provide at least two non-empty answer choices.';
            } else {
                $seenLower = [];
                foreach ($finalOptions as $optText) {
                    $key = quizite_normalize_fingerprint_text($optText);
                    if (isset($seenLower[$key])) {
                        $fieldErrors['options'] = 'Choice options must not contain duplicates.';
                        break;
                    }
                    $seenLower[$key] = true;
                }
            }

            $mappedCorrect = [];
            foreach ($correctIndices as $ci) {
                if (isset($indexMap[$ci])) {
                    $mappedCorrect[] = $indexMap[$ci];
                }
            }

            if (count($correctIndices) === 0 || count($mappedCorrect) === 0) {
                $fieldErrors['correctChoice'] = 'Select one correct answer choice before publishing.';
            } elseif (count($correctIndices) > 1 || count($mappedCorrect) > 1) {
                $fieldErrors['correctChoice'] = 'Select exactly one correct choice (multiple keys are not allowed).';
            }

            if (empty($fieldErrors)) {
                $normalized['options'] = $finalOptions;
                $normalized['answerIndex'] = $mappedCorrect[0];
            }
        } else {
            $normalized['answerIndex'] = $correctIndices[0] ?? 0;
        }
    } else {
        $answerRaw = (string) ($input['answer'] ?? '');
        $answer = trim($answerRaw);
        $answer = preg_replace('/\s+/u', ' ', $answer) ?? $answer;
        $aliases = quizite_normalize_aliases($input['aliases'] ?? []);
        $caseSensitive = filter_var($input['caseSensitive'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $normalized['answer'] = $answer;
        $normalized['aliases'] = $aliases;
        $normalized['caseSensitive'] = $caseSensitive;

        if ($forPublish && $answer === '') {
            $fieldErrors['answer'] = 'Enter a typed answer key before publishing.';
        }
    }

    return [
        'valid'       => empty($fieldErrors),
        'fieldErrors' => $fieldErrors,
        'normalized'  => $normalized,
    ];
}

/**
 * List questions in a bank (including drafts and archived items for Library/Editor views).
 *
 * @param array<string, mixed> $filters
 * @return list<array<string, mixed>>
 */
function quizite_list_bank_questions(PDO $pdo, string $bankId, array $filters = []): array
{
    $statusFilter = isset($filters['status']) ? strtolower(trim((string) $filters['status'])) : 'all';
    $typeFilter = isset($filters['type']) ? strtolower(trim((string) $filters['type'])) : 'all';
    $search = isset($filters['search']) ? trim((string) $filters['search']) : '';

    $sql = 'SELECT q.id AS question_uid, q.bank_id, q.legacy_source_id, q.current_revision_id,
                   q.status, q.provenance, q.created_at, q.updated_at
            FROM questions q
            WHERE q.bank_id = :bank';
    $params = [':bank' => $bankId];

    if (in_array($statusFilter, ['published', 'draft', 'archived'], true)) {
        $sql .= ' AND q.status = :status';
        $params[':status'] = $statusFilter;
    }
    $sql .= ' ORDER BY CASE q.status WHEN \'draft\' THEN 0 WHEN \'published\' THEN 1 ELSE 2 END,
                       COALESCE(q.legacy_source_id, 999999) ASC, q.created_at DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $qRows = $stmt->fetchAll();

    $revByIdStmt = $pdo->prepare('SELECT * FROM question_revisions WHERE id = :id LIMIT 1');
    $latestRevStmt = $pdo->prepare(
        'SELECT * FROM question_revisions WHERE question_id = :qid ORDER BY revision_number DESC LIMIT 1'
    );
    $choiceStmt = $pdo->prepare(
        'SELECT id, ordinal, choice_text, is_correct FROM question_choices WHERE revision_id = :rid ORDER BY ordinal ASC'
    );

    $result = [];
    foreach ($qRows as $qRow) {
        $rev = false;
        if (!empty($qRow['current_revision_id'])) {
            $revByIdStmt->execute([':id' => $qRow['current_revision_id']]);
            $rev = $revByIdStmt->fetch();
        }
        if ($rev === false) {
            $latestRevStmt->execute([':qid' => $qRow['question_uid']]);
            $rev = $latestRevStmt->fetch();
        }
        if ($rev === false) {
            continue;
        }

        $qType = ($rev['q_type'] === 'identification') ? 'identification' : 'mcq';
        if (in_array($typeFilter, ['mcq', 'identification'], true) && $qType !== $typeFilter) {
            continue;
        }
        if ($search !== '') {
            $haystack = strtolower((string) $rev['prompt'] . ' ' . (string) $rev['topic']);
            if (!str_contains($haystack, strtolower($search))) {
                continue;
            }
        }

        $item = [
            'questionUid'    => (string) $qRow['question_uid'],
            'bankId'         => (string) $qRow['bank_id'],
            'legacySourceId' => $qRow['legacy_source_id'] !== null ? (int) $qRow['legacy_source_id'] : null,
            'status'         => (string) $qRow['status'],
            'revisionId'     => (string) $rev['id'],
            'revisionNumber' => (int) $rev['revision_number'],
            'revisionState'  => (string) $rev['state'],
            'topic'          => (string) $rev['topic'],
            'type'           => $qType,
            'prompt'         => (string) $rev['prompt'],
            'rationale'      => (string) $rev['rationale'],
            'updatedAt'      => (string) $qRow['updated_at'],
        ];

        if ($qType === 'mcq') {
            $choiceStmt->execute([':rid' => $rev['id']]);
            $choiceRows = $choiceStmt->fetchAll();
            $options = [];
            $choices = [];
            $answerIndex = 0;
            foreach ($choiceRows as $pos => $c) {
                $isCorr = !empty($c['is_correct']);
                if ($isCorr) {
                    $answerIndex = $pos;
                }
                $options[] = (string) $c['choice_text'];
                $choices[] = [
                    'id'        => (string) $c['id'],
                    'ordinal'   => (int) $c['ordinal'],
                    'text'      => (string) $c['choice_text'],
                    'isCorrect' => $isCorr,
                ];
            }
            $item['options'] = $options;
            $item['choices'] = $choices;
            $item['answerIndex'] = $answerIndex;
        } else {
            $aliases = [];
            if (!empty($rev['aliases_json'])) {
                $dec = json_decode((string) $rev['aliases_json'], true);
                if (is_array($dec)) {
                    $aliases = array_values(array_map('strval', $dec));
                }
            }
            $item['answer'] = (string) ($rev['correct_answer'] ?? '');
            $item['aliases'] = $aliases;
            $item['caseSensitive'] = !empty($rev['case_sensitive']);
        }

        $result[] = $item;
    }

    return $result;
}

/**
 * Save an incomplete/editable draft question (always excluded from study sessions until published).
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function quizite_save_question_draft(PDO $pdo, array $input): array
{
    $check = quizite_validate_question_payload($pdo, $input, false);
    if (!$check['valid']) {
        return [
            'ok'          => false,
            'error'       => 'Please fix the highlighted fields.',
            'fieldErrors' => $check['fieldErrors'],
            'preserved'   => $check['normalized'],
        ];
    }

    $data = $check['normalized'];
    $bankId = (string) $data['bankId'];
    $qUid = (string) $data['questionUid'];
    $now = gmdate('c');

    $pdo->beginTransaction();
    try {
        if ($qUid === '') {
            $qUid = 'q-' . bin2hex(random_bytes(6));
            $rUid = "{$qUid}-r1";
            $fp = 'draft-' . bin2hex(random_bytes(12));

            $pdo->prepare(
                'INSERT INTO questions (id, bank_id, legacy_source_id, content_fingerprint, current_revision_id, status, provenance, created_at, updated_at)
                 VALUES (:id, :b, NULL, :fp, NULL, :st, :prov, :c, :u)'
            )->execute([
                ':id' => $qUid, ':b' => $bankId, ':fp' => $fp, ':st' => 'draft',
                ':prov' => 'author:editor', ':c' => $now, ':u' => $now,
            ]);

            quizite_insert_revision_and_choices($pdo, $qUid, $rUid, 1, null, 'draft', $data, $now);
        } else {
            $existing = $pdo->prepare('SELECT id, status, current_revision_id FROM questions WHERE id = :id AND bank_id = :b LIMIT 1');
            $existing->execute([':id' => $qUid, ':b' => $bankId]);
            $qRow = $existing->fetch();
            if ($qRow === false) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Question not found in this bank.'];
            }

            if ($qRow['status'] !== 'draft') {
                // Keep existing published revision untouched; create a new draft revision row
                $maxRev = (int) $pdo->query(
                    'SELECT COALESCE(MAX(revision_number), 0) FROM question_revisions WHERE question_id = ' . $pdo->quote($qUid)
                )->fetchColumn();
                $nextRev = $maxRev + 1;
                $rUid = "{$qUid}-r{$nextRev}";
                quizite_insert_revision_and_choices(
                    $pdo,
                    $qUid,
                    $rUid,
                    $nextRev,
                    $qRow['current_revision_id'] ? (string) $qRow['current_revision_id'] : null,
                    'draft',
                    $data,
                    $now
                );
                $pdo->prepare('UPDATE questions SET updated_at = :u WHERE id = :id')->execute([':u' => $now, ':id' => $qUid]);
            } else {
                // Update existing unpublished draft revision in place
                $draftRev = $pdo->prepare(
                    "SELECT id FROM question_revisions WHERE question_id = :qid AND state = 'draft' ORDER BY revision_number DESC LIMIT 1"
                );
                $draftRev->execute([':qid' => $qUid]);
                $draftRevId = $draftRev->fetchColumn();
                if ($draftRevId === false) {
                    $rUid = "{$qUid}-r1";
                    quizite_insert_revision_and_choices($pdo, $qUid, $rUid, 1, null, 'draft', $data, $now);
                } else {
                    $rUid = (string) $draftRevId;
                    quizite_update_draft_revision_in_place($pdo, $rUid, $data);
                }
                $pdo->prepare('UPDATE questions SET updated_at = :u WHERE id = :id')->execute([':u' => $now, ':id' => $qUid]);
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $items = quizite_list_bank_questions($pdo, $bankId);
    $saved = null;
    foreach ($items as $it) {
        if ($it['questionUid'] === $qUid) {
            $saved = $it;
            break;
        }
    }

    return [
        'ok'       => true,
        'question' => $saved,
    ];
}

/**
 * Validate and publish a question. Editing an already-published question creates an immutable
 * new revision (revision_number + 1) while preserving all prior revisions for active runs and history.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function quizite_publish_question(PDO $pdo, array $input): array
{
    $check = quizite_validate_question_payload($pdo, $input, true);
    if (!$check['valid']) {
        return [
            'ok'          => false,
            'error'       => 'Please fix the highlighted validation errors before publishing.',
            'fieldErrors' => $check['fieldErrors'],
            'preserved'   => $check['normalized'],
        ];
    }

    $data = $check['normalized'];
    $bankId = (string) $data['bankId'];
    $qUid = (string) $data['questionUid'];
    $now = gmdate('c');
    $fp = quizite_compute_content_fingerprint($data);

    $pdo->beginTransaction();
    try {
        if ($qUid === '') {
            // Check duplicate published content in same bank
            $dupStmt = $pdo->prepare('SELECT id FROM questions WHERE bank_id = :b AND content_fingerprint = :fp LIMIT 1');
            $dupStmt->execute([':b' => $bankId, ':fp' => $fp]);
            if ($dupStmt->fetch() !== false) {
                $pdo->rollBack();
                return [
                    'ok'          => false,
                    'error'       => 'An identical question already exists in this bank.',
                    'fieldErrors' => ['prompt' => 'An identical question already exists in this bank.'],
                    'preserved'   => $data,
                ];
            }

            $qUid = 'q-' . bin2hex(random_bytes(6));
            $rUid = "{$qUid}-r1";

            $pdo->prepare(
                'INSERT INTO questions (id, bank_id, legacy_source_id, content_fingerprint, current_revision_id, status, provenance, created_at, updated_at)
                 VALUES (:id, :b, NULL, :fp, :rid, :st, :prov, :c, :u)'
            )->execute([
                ':id' => $qUid, ':b' => $bankId, ':fp' => $fp, ':rid' => $rUid,
                ':st' => 'published', ':prov' => 'author:editor', ':c' => $now, ':u' => $now,
            ]);

            quizite_insert_revision_and_choices($pdo, $qUid, $rUid, 1, null, 'published', $data, $now);
        } else {
            $qStmt = $pdo->prepare('SELECT id, status, current_revision_id FROM questions WHERE id = :id AND bank_id = :b LIMIT 1');
            $qStmt->execute([':id' => $qUid, ':b' => $bankId]);
            $qRow = $qStmt->fetch();
            if ($qRow === false) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Question not found in this bank.'];
            }

            // Ensure fingerprint doesn't collide with a different question in the same bank
            $dupStmt = $pdo->prepare('SELECT id FROM questions WHERE bank_id = :b AND content_fingerprint = :fp AND id != :id LIMIT 1');
            $dupStmt->execute([':b' => $bankId, ':fp' => $fp, ':id' => $qUid]);
            if ($dupStmt->fetch() !== false) {
                $pdo->rollBack();
                return [
                    'ok'          => false,
                    'error'       => 'Another question in this bank already matches this prompt and key.',
                    'fieldErrors' => ['prompt' => 'Another question in this bank already matches this prompt and key.'],
                    'preserved'   => $data,
                ];
            }

            $oldRevId = $qRow['current_revision_id'] ? (string) $qRow['current_revision_id'] : null;

            if ($oldRevId === null) {
                // First-time publish of an existing draft question -> clean up draft revision and publish r1
                $draftRevStmt = $pdo->prepare(
                    "SELECT id, revision_number FROM question_revisions WHERE question_id = :qid ORDER BY revision_number DESC LIMIT 1"
                );
                $draftRevStmt->execute([':qid' => $qUid]);
                $draftRev = $draftRevStmt->fetch();

                if ($draftRev !== false && $draftRev['state'] === 'draft') {
                    // Never referenced by any attempt; safe to finalize this draft revision as published
                    $rUid = (string) $draftRev['id'];
                    quizite_update_draft_revision_in_place($pdo, $rUid, $data, 'published');
                } else {
                    $nextNum = ($draftRev !== false) ? ((int) $draftRev['revision_number'] + 1) : 1;
                    $rUid = "{$qUid}-r{$nextNum}";
                    quizite_insert_revision_and_choices($pdo, $qUid, $rUid, $nextNum, null, 'published', $data, $now);
                }

                $pdo->prepare(
                    'UPDATE questions SET content_fingerprint = :fp, current_revision_id = :rid, status = :st, updated_at = :u WHERE id = :id'
                )->execute([
                    ':fp' => $fp, ':rid' => $rUid, ':st' => 'published', ':u' => $now, ':id' => $qUid,
                ]);
            } else {
                // Editing an already-published question -> IMMUTABLE new revision (rN+1); old revision untouched!
                $maxRev = (int) $pdo->query(
                    'SELECT COALESCE(MAX(revision_number), 0) FROM question_revisions WHERE question_id = ' . $pdo->quote($qUid)
                )->fetchColumn();
                $nextNum = $maxRev + 1;
                $rUid = "{$qUid}-r{$nextNum}";

                $pdo->prepare("UPDATE question_revisions SET state = 'superseded' WHERE id = :oldId")
                    ->execute([':oldId' => $oldRevId]);

                quizite_insert_revision_and_choices($pdo, $qUid, $rUid, $nextNum, $oldRevId, 'published', $data, $now);

                $pdo->prepare(
                    'UPDATE questions SET content_fingerprint = :fp, current_revision_id = :rid, status = :st, updated_at = :u WHERE id = :id'
                )->execute([
                    ':fp' => $fp, ':rid' => $rUid, ':st' => 'published', ':u' => $now, ':id' => $qUid,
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

    $items = quizite_list_bank_questions($pdo, $bankId);
    $saved = null;
    foreach ($items as $it) {
        if ($it['questionUid'] === $qUid) {
            $saved = $it;
            break;
        }
    }

    return [
        'ok'       => true,
        'question' => $saved,
    ];
}

/**
 * Archive or restore a question without altering any past revision or historical attempt.
 *
 * @return array<string, mixed>
 */
function quizite_set_question_archive_state(PDO $pdo, string $bankId, string $questionUid, bool $archive): array
{
    $stmt = $pdo->prepare('SELECT id, current_revision_id, status FROM questions WHERE id = :id AND bank_id = :b LIMIT 1');
    $stmt->execute([':id' => $questionUid, ':b' => $bankId]);
    $row = $stmt->fetch();
    if ($row === false) {
        return ['ok' => false, 'error' => 'Question not found in this bank.'];
    }

    $nextStatus = $archive
        ? 'archived'
        : (!empty($row['current_revision_id']) ? 'published' : 'draft');

    $pdo->prepare('UPDATE questions SET status = :st, updated_at = :u WHERE id = :id')
        ->execute([':st' => $nextStatus, ':u' => gmdate('c'), ':id' => $questionUid]);

    return [
        'ok'          => true,
        'questionUid' => $questionUid,
        'status'      => $nextStatus,
    ];
}

/**
 * Build a read-only learner preview without writing to the database or creating an attempt (S03/T03).
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function quizite_build_question_preview(array $input): array
{
    $type = strtolower(trim((string) ($input['type'] ?? 'mcq'))) === 'identification' ? 'identification' : 'mcq';
    $topic = trim((string) ($input['topic'] ?? '')) ?: 'General';
    $prompt = trim((string) ($input['prompt'] ?? '')) ?: '(Untitled draft prompt)';
    $rationale = trim((string) ($input['rationale'] ?? ''));

    $preview = [
        'topic'     => $topic,
        'type'      => $type,
        'prompt'    => $prompt,
        'rationale' => $rationale,
    ];

    if ($type === 'mcq') {
        $opts = isset($input['options']) && is_array($input['options']) ? $input['options'] : [];
        $clean = array_values(array_filter(array_map(static fn ($o): string => trim((string) $o), $opts), static fn (string $s): bool => $s !== ''));
        $preview['options'] = $clean;
    } else {
        $preview['caseSensitive'] = filter_var($input['caseSensitive'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $preview['aliasCount'] = count(quizite_normalize_aliases($input['aliases'] ?? []));
    }

    return ['ok' => true, 'preview' => $preview];
}

/**
 * @param array<string, mixed> $data
 */
function quizite_insert_revision_and_choices(
    PDO $pdo,
    string $qUid,
    string $rUid,
    int $revNum,
    ?string $parentRevId,
    string $state,
    array $data,
    string $now
): void {
    $isId = ($data['type'] === 'identification');
    $revHash = quizite_compute_revision_hash($data);

    $pdo->prepare(
        'INSERT INTO question_revisions
            (id, question_id, revision_number, parent_revision_id, state, topic, q_type, prompt, correct_answer, aliases_json, case_sensitive, rationale, content_hash, created_at)
         VALUES
            (:id, :qid, :rnum, :parent, :st, :topic, :qt, :prompt, :ans, :aliases, :cs, :rat, :ch, :c)'
    )->execute([
        ':id'      => $rUid,
        ':qid'     => $qUid,
        ':rnum'    => $revNum,
        ':parent'  => $parentRevId,
        ':st'      => $state,
        ':topic'   => (string) ($data['topic'] ?? ''),
        ':qt'      => (string) $data['type'],
        ':prompt'  => (string) ($data['prompt'] ?? ''),
        ':ans'     => $isId ? (string) ($data['answer'] ?? '') : null,
        ':aliases' => $isId ? json_encode($data['aliases'] ?? [], JSON_UNESCAPED_UNICODE) : null,
        ':cs'      => ($isId && !empty($data['caseSensitive'])) ? 1 : 0,
        ':rat'     => (string) ($data['rationale'] ?? ''),
        ':ch'      => $revHash,
        ':c'       => $now,
    ]);

    if (!$isId) {
        $cStmt = $pdo->prepare(
            'INSERT INTO question_choices (id, revision_id, ordinal, choice_text, is_correct)
             VALUES (:id, :rid, :ord, :txt, :corr)'
        );
        $options = array_values((array) ($data['options'] ?? []));
        $ansIdx = (int) ($data['answerIndex'] ?? 0);
        foreach ($options as $ord => $text) {
            $cStmt->execute([
                ':id'   => "{$rUid}-c{$ord}",
                ':rid'  => $rUid,
                ':ord'  => $ord,
                ':txt'  => (string) $text,
                ':corr' => ($ord === $ansIdx) ? 1 : 0,
            ]);
        }
    }
}

/**
 * Update an unpublished draft revision in place (only safe for drafts never referenced by attempts).
 *
 * @param array<string, mixed> $data
 */
function quizite_update_draft_revision_in_place(PDO $pdo, string $rUid, array $data, string $nextState = 'draft'): void
{
    $isId = ($data['type'] === 'identification');
    $revHash = quizite_compute_revision_hash($data);

    $pdo->prepare(
        'UPDATE question_revisions
         SET state = :st, topic = :topic, q_type = :qt, prompt = :prompt,
             correct_answer = :ans, aliases_json = :aliases, case_sensitive = :cs,
             rationale = :rat, content_hash = :ch
         WHERE id = :id'
    )->execute([
        ':st'      => $nextState,
        ':topic'   => (string) ($data['topic'] ?? ''),
        ':qt'      => (string) $data['type'],
        ':prompt'  => (string) ($data['prompt'] ?? ''),
        ':ans'     => $isId ? (string) ($data['answer'] ?? '') : null,
        ':aliases' => $isId ? json_encode($data['aliases'] ?? [], JSON_UNESCAPED_UNICODE) : null,
        ':cs'      => ($isId && !empty($data['caseSensitive'])) ? 1 : 0,
        ':rat'     => (string) ($data['rationale'] ?? ''),
        ':ch'      => $revHash,
        ':id'      => $rUid,
    ]);

    $pdo->prepare('DELETE FROM question_choices WHERE revision_id = :rid')->execute([':rid' => $rUid]);
    if (!$isId) {
        $cStmt = $pdo->prepare(
            'INSERT INTO question_choices (id, revision_id, ordinal, choice_text, is_correct)
             VALUES (:id, :rid, :ord, :txt, :corr)'
        );
        $options = array_values((array) ($data['options'] ?? []));
        $ansIdx = (int) ($data['answerIndex'] ?? 0);
        foreach ($options as $ord => $text) {
            $cStmt->execute([
                ':id'   => "{$rUid}-c{$ord}",
                ':rid'  => $rUid,
                ':ord'  => $ord,
                ':txt'  => (string) $text,
                ':corr' => ($ord === $ansIdx) ? 1 : 0,
            ]);
        }
    }
}
