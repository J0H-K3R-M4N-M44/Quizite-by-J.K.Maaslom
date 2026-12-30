/**
 * Quizite browser-only static engine (packaged for cf-static / Cloudflare Pages preview only).
 * Implements the unified QuiziteClient contract over the static SP 301 JSON bank and localStorage,
 * including M2 shuffled choice identities, eligibility checks, Quick Review, locked Practice
 * feedback, exact S13 scoring, and M3 Exam deadlines, flagging, revisions, live-key-hidden
 * responses, operationId replay, optimistic version checks, and localStorage session resume.
 * Authoring mutations and server-authoritative timing/privacy require PHP Host.
 */
(function initQuiziteStaticEngine(globalScope) {
  "use strict";

  const STORAGE_KEYS = Object.freeze({
    preferences: "quizite.static.preferences.v1",
    runs: "quizite.static.runs.v1",
    activeAttempt: "quizite.static.activeAttempt.v1"
  });

  const DEFAULT_PREFERENCES = Object.freeze({
    confirmIdentification: true,
    examSecondsPerQuestion: 60
  });

  function normalizeExamSeconds(value) {
    const parsed = Number.parseInt(String(value ?? 60), 10);
    if (!Number.isFinite(parsed) || parsed < 15) return 15;
    if (parsed > 300) return 300;
    return parsed;
  }

  function normalizeIdentificationAnswer(value, caseSensitive = false) {
    const cleaned = String(value ?? "").trim().replace(/\s+/g, " ");
    return caseSensitive ? cleaned : cleaned.toLowerCase();
  }

  function evaluateIdentificationAnswer(submitted, primaryKey, aliases, caseSensitive) {
    const normUser = normalizeIdentificationAnswer(submitted, caseSensitive);
    if (!normUser) return false;
    const candidates = [primaryKey].concat(Array.isArray(aliases) ? aliases : []);
    return candidates.some((expected) => {
      const normExp = normalizeIdentificationAnswer(expected, caseSensitive);
      return normExp !== "" && normUser === normExp;
    });
  }

  function normalizeQuestionRecord(row, idx = 0) {
    const type = (row.type || row.q_type || "mcq") === "identification" ? "identification" : "mcq";
    const id = Number.parseInt(String(row.id ?? idx + 1), 10) || idx + 1;
    const questionUid = `sp301-q${String(id).padStart(2, "0")}`;
    const revisionId = `${questionUid}-r1`;

    const question = {
      id,
      questionUid,
      bankId: "sp301",
      revisionId,
      revisionNumber: 1,
      status: "published",
      topic: String(row.topic ?? "Professional Ethics"),
      type,
      prompt: String(row.prompt ?? ""),
      rationale: String(row.rationale ?? "")
    };

    if (type === "mcq") {
      const options = Array.isArray(row.options) ? row.options.map((opt) => String(opt)) : [];
      const ansIdx =
        typeof row.answerIndex !== "undefined"
          ? Number.parseInt(String(row.answerIndex), 10) || 0
          : Math.max(0, options.indexOf(String(row.correct_answer ?? "")));
      question.options = options;
      question.answerIndex = ansIdx;
      question.choices = options.map((text, ord) => ({
        id: `${revisionId}-c${ord}`,
        ordinal: ord,
        text,
        isCorrect: ord === ansIdx
      }));
    } else {
      question.answer = String(row.answer ?? row.correct_answer ?? "");
      question.aliases = Array.isArray(row.aliases) ? row.aliases.map((a) => String(a)) : [];
      question.caseSensitive = Boolean(row.caseSensitive || row.case_sensitive);
    }

    return question;
  }

  function shuffleArray(items, rng) {
    const copy = items.slice();
    const randomFn = typeof rng === "function" ? rng : Math.random;
    for (let i = copy.length - 1; i > 0; i -= 1) {
      const j = Math.floor(randomFn() * (i + 1));
      const tmp = copy[i];
      copy[i] = copy[j];
      copy[j] = tmp;
    }
    return copy;
  }

  function createMemoryStorage() {
    const map = new Map();
    return {
      getItem: (key) => (map.has(key) ? map.get(key) : null),
      setItem: (key, value) => map.set(key, String(value)),
      removeItem: (key) => map.delete(key)
    };
  }

  function resolveStorage(injectedStorage) {
    if (injectedStorage) return injectedStorage;
    try {
      if (typeof globalScope.localStorage !== "undefined" && globalScope.localStorage !== null) {
        const probeKey = "__quizite_probe__";
        globalScope.localStorage.setItem(probeKey, "1");
        globalScope.localStorage.removeItem(probeKey);
        return globalScope.localStorage;
      }
    } catch {
      // Fallback to in-memory storage if blocked
    }
    return createMemoryStorage();
  }

  function makeCodedError(message, code, data = null) {
    const err = new Error(message);
    err.code = code;
    err.status = code === "ATTEMPT_EXPIRED" || code === "STALE_VERSION" || code === "RESPONSE_LOCKED" ? 409 : 400;
    if (data) err.data = data;
    return err;
  }

  function create(runtime = {}, hooks = {}) {
    const storage = resolveStorage(hooks.storage);
    const nowFn = typeof hooks.now === "function" ? hooks.now : () => new Date();
    const rng = typeof hooks.rng === "function" ? hooks.rng : Math.random;
    const dataUrl = runtime.staticDataUrl || "data/questions.json";

    let cachedBank = null;
    let activeRun = null;
    let attemptSeq = 0;
    const receipts = new Map();

    function readJson(key, fallback) {
      try {
        const raw = storage.getItem(key);
        if (!raw) return fallback;
        return JSON.parse(raw) ?? fallback;
      } catch {
        return fallback;
      }
    }

    function writeJson(key, value) {
      try {
        storage.setItem(key, JSON.stringify(value));
        return true;
      } catch {
        return false;
      }
    }

    function persistActiveRun() {
      if (!activeRun || activeRun.status !== "active") {
        try {
          storage.removeItem(STORAGE_KEYS.activeAttempt);
        } catch {
          // Ignore storage error
        }
        return;
      }
      writeJson(STORAGE_KEYS.activeAttempt, {
        attemptId: activeRun.attemptId,
        mode: activeRun.mode,
        bankId: activeRun.bankId,
        topic: activeRun.topic,
        type: activeRun.type,
        quickReview: activeRun.quickReview,
        status: activeRun.status,
        startedAt: activeRun.startedAt,
        deadlineAt: activeRun.deadlineAt,
        examTotalSeconds: activeRun.examTotalSeconds,
        preferences: activeRun.preferences,
        items: activeRun.items.map((it) => ({
          attemptItemId: it.attemptItemId,
          ordinal: it.ordinal,
          questionId: it.question.id,
          displayChoiceIds: it.displayChoices.map((c) => c.id),
          isFlagged: Boolean(it.isFlagged),
          response: it.response
        }))
      });
    }

    function readPreferences() {
      const stored = readJson(STORAGE_KEYS.preferences, {});
      const base = Object.assign({}, DEFAULT_PREFERENCES);
      if (stored && typeof stored === "object") {
        if (Object.prototype.hasOwnProperty.call(stored, "confirmIdentification")) {
          base.confirmIdentification = Boolean(stored.confirmIdentification);
        }
        if (Object.prototype.hasOwnProperty.call(stored, "examSecondsPerQuestion")) {
          base.examSecondsPerQuestion = normalizeExamSeconds(stored.examSecondsPerQuestion);
        }
      }
      return base;
    }

    function readRunsAscending() {
      const stored = readJson(STORAGE_KEYS.runs, []);
      return Array.isArray(stored) ? stored : [];
    }

    async function loadQuestionBank() {
      if (Array.isArray(cachedBank) && cachedBank.length > 0) {
        return cachedBank;
      }
      let rawRows;
      if (typeof hooks.loadBank === "function") {
        rawRows = await hooks.loadBank();
      } else {
        const response = await fetch(dataUrl, {
          method: "GET",
          headers: { Accept: "application/json" }
        });
        if (!response.ok) {
          throw new Error(`Could not load static question bank (${response.status}).`);
        }
        rawRows = await response.json();
      }
      if (!Array.isArray(rawRows) || rawRows.length === 0) {
        throw new Error("Static question bank is empty or invalid.");
      }
      cachedBank = rawRows.map((row, idx) => normalizeQuestionRecord(row, idx));
      return cachedBank;
    }

    async function hydrateStoredActiveRun() {
      if (activeRun) return activeRun;
      const saved = readJson(STORAGE_KEYS.activeAttempt, null);
      if (!saved || saved.status !== "active" || !Array.isArray(saved.items)) return null;
      const bank = await loadQuestionBank();
      const bankById = new Map(bank.map((q) => [q.id, q]));
      const itemsByItemId = new Map();
      const itemsByLegacyId = new Map();
      const items = [];

      for (const sItem of saved.items) {
        const q = bankById.get(sItem.questionId);
        if (!q) continue;
        let displayChoices = [];
        if (q.type === "mcq") {
          const byCid = new Map(q.choices.map((c) => [c.id, c]));
          displayChoices = (Array.isArray(sItem.displayChoiceIds) ? sItem.displayChoiceIds : [])
            .map((cid) => byCid.get(cid))
            .filter(Boolean);
          if (displayChoices.length === 0) displayChoices = q.choices.slice();
        }
        const entry = {
          attemptItemId: sItem.attemptItemId,
          ordinal: sItem.ordinal,
          question: q,
          displayChoices,
          isFlagged: Boolean(sItem.isFlagged),
          response: sItem.response || null
        };
        items.push(entry);
        itemsByItemId.set(entry.attemptItemId, entry);
        itemsByLegacyId.set(q.id, entry);
      }

      if (items.length === 0) return null;
      activeRun = {
        attemptId: saved.attemptId,
        mode: saved.mode === "exam" ? "exam" : "practice",
        bankId: saved.bankId || "sp301",
        topic: saved.topic || "all",
        type: saved.type || "all",
        quickReview: Boolean(saved.quickReview),
        status: "active",
        startedAt: saved.startedAt,
        deadlineAt: saved.deadlineAt || null,
        examTotalSeconds: saved.examTotalSeconds || null,
        preferences: saved.preferences || readPreferences(),
        items,
        itemsByItemId,
        itemsByLegacyId,
        result: null
      };
      return activeRun;
    }

    function isRunExpired(run, nowDate) {
      if (!run || run.mode !== "exam" || !run.deadlineAt) return false;
      return nowDate.getTime() >= new Date(run.deadlineAt).getTime();
    }

    function remainingSecondsForRun(run, nowDate) {
      if (!run || run.mode !== "exam" || !run.deadlineAt) return null;
      return Math.max(0, Math.floor((new Date(run.deadlineAt).getTime() - nowDate.getTime()) / 1000));
    }

    function serializeActiveRun(run, nowDate) {
      const isPractice = run.mode !== "exam";
      let score = 0;
      let answeredCount = 0;
      let flaggedCount = 0;

      const questions = run.items.map((it) => {
        const q = it.question;
        const hasSaved = Boolean(it.response);
        if (hasSaved) answeredCount += 1;
        if (it.isFlagged) flaggedCount += 1;
        if (isPractice && hasSaved && it.response.isCorrect) score += 1;

        const pub = {
          id: q.id,
          attemptItemId: it.attemptItemId,
          ordinal: it.ordinal,
          questionUid: q.questionUid,
          revisionId: q.revisionId,
          revisionNumber: q.revisionNumber,
          topic: q.topic,
          type: q.type,
          prompt: q.prompt,
          isFlagged: Boolean(it.isFlagged),
          isAnswered: hasSaved,
          isLocked: Boolean(hasSaved && it.response.isLocked),
          responseVersion: hasSaved ? Number(it.response.version || 1) : 0,
          savedAt: hasSaved ? it.response.savedAt || null : null
        };

        if (q.type === "mcq") {
          pub.choices = it.displayChoices.map((c) => ({ id: c.id, text: c.text }));
          pub.options = it.displayChoices.map((c) => c.text);
          if (hasSaved) {
            pub.selectedChoiceId = it.response.choiceId;
            pub.selectedIndex = it.displayChoices.findIndex((c) => c.id === it.response.choiceId);
          }
        } else {
          pub.caseSensitive = Boolean(q.caseSensitive);
          if (hasSaved) {
            pub.answerText = it.response.typedText || "";
          }
        }

        if (isPractice && hasSaved && it.response.isLocked) {
          pub.feedback = {
            isCorrect: Boolean(it.response.isCorrect),
            userAnswer: it.response.userAnswer || "",
            correctAnswer: it.response.correctAnswer || "",
            acceptedAliases: Array.isArray(q.aliases) ? q.aliases : [],
            correctChoiceId: it.response.correctChoiceId || null,
            rationale: q.rationale || ""
          };
        }

        return pub;
      });

      const payload = {
        ok: true,
        attemptId: run.attemptId,
        status: "active",
        mode: run.mode,
        bankId: run.bankId,
        topic: run.topic,
        type: run.type,
        quickReview: run.quickReview,
        startedAt: run.startedAt,
        deadlineAt: run.deadlineAt,
        serverNow: nowDate.toISOString(),
        remainingSeconds: remainingSecondsForRun(run, nowDate),
        examTotalSeconds: run.examTotalSeconds,
        total: run.items.length,
        answeredCount,
        blankCount: Math.max(0, run.items.length - answeredCount),
        flaggedCount,
        preferences: run.preferences,
        questions
      };

      if (isPractice) {
        payload.score = score;
      }
      return payload;
    }

    function filterBank(bank, filters = {}) {
      const topic = typeof filters.topic === "string" && filters.topic !== "" ? filters.topic : "all";
      const type = typeof filters.type === "string" && filters.type !== "" ? filters.type : "all";
      let list = bank.slice();

      if (topic === "missed") {
        const runs = readRunsAscending();
        const missedIds = new Set();
        const missedPrompts = new Set();
        runs.forEach((runItem) => {
          (Array.isArray(runItem.missed) ? runItem.missed : []).forEach((m) => {
            if (m && m.questionId) missedIds.add(Number.parseInt(String(m.questionId), 10));
            if (m && m.prompt) missedPrompts.add(String(m.prompt).trim());
          });
        });
        list = list.filter((q) => missedIds.has(q.id) || missedPrompts.has(String(q.prompt).trim()));
      } else if (topic !== "all") {
        list = list.filter((q) => q.topic === topic);
      }

      if (type === "mcq" || type === "identification") {
        list = list.filter((q) => q.type === type);
      }

      return list;
    }

    function authoringNotSupported() {
      return {
        ok: false,
        error: "Creating or editing banks and questions requires PHP Host (SQLite v1 backend). Static Preview is read-only for SP 301."
      };
    }

    function finalizeActiveRunSync(payload = {}) {
      const nowDate = nowFn();
      if (activeRun && activeRun.result) {
        return {
          ok: true,
          alreadyClosed: true,
          replayed: false,
          run: activeRun.result,
          runs: readRunsAscending().slice().reverse()
        };
      }

      let correctCount = 0;
      let wrongCount = 0;
      let blankCount = 0;
      let missed = [];
      let itemBreakdown = [];
      let total = 0;

      if (activeRun) {
        total = activeRun.items.length;
        activeRun.items.forEach((it) => {
          const q = it.question;
          const correctText =
            q.type === "mcq"
              ? (it.displayChoices.find((c) => c.isCorrect) || { text: "" }).text
              : q.answer;
          let status = "blank";
          let userAnswer = "(Blank)";
          if (!it.response) {
            blankCount += 1;
          } else if (it.response.isCorrect) {
            correctCount += 1;
            status = "correct";
            userAnswer = it.response.userAnswer;
          } else {
            wrongCount += 1;
            status = "wrong";
            userAnswer = it.response.userAnswer;
          }
          const detail = {
            questionId: q.id,
            questionUid: q.questionUid,
            revisionId: q.revisionId,
            revisionNumber: q.revisionNumber || 1,
            topic: q.topic,
            prompt: q.prompt,
            isFlagged: Boolean(it.isFlagged),
            status,
            userAnswer,
            correctAnswer: correctText,
            rationale: q.rationale
          };
          itemBreakdown.push(detail);
          if (status !== "correct") {
            missed.push(detail);
          }
        });
        activeRun.status = "closed";
      } else {
        total = Math.max(0, Number.parseInt(String(payload.total ?? 0), 10) || 0);
        correctCount = Math.max(0, Number.parseInt(String(payload.score ?? 0), 10) || 0);
        missed = Array.isArray(payload.missed) ? payload.missed : [];
        wrongCount = missed.length;
        blankCount = Math.max(0, total - correctCount - wrongCount);
      }

      const expired = activeRun && isRunExpired(activeRun, nowDate);
      const closeReason = expired || payload.closeReason === "expired" ? "expired" : "manual";
      const closedAtIso = expired && activeRun.deadlineAt ? activeRun.deadlineAt : nowDate.toISOString();
      const attemptId = activeRun ? activeRun.attemptId : `static-${nowDate.getTime()}`;
      const accuracy = total > 0 ? Math.round((correctCount / total) * 100) : 0;

      let secondsElapsed = Math.max(0, Number.parseInt(String(payload.secondsElapsed ?? 0), 10) || 0);
      if (expired && activeRun && activeRun.examTotalSeconds) {
        secondsElapsed = activeRun.examTotalSeconds;
      }

      const sourceAttemptId = activeRun && activeRun.sourceAttemptId ? activeRun.sourceAttemptId : null;
      const topicVal = activeRun ? activeRun.topic : String(payload.topic || "all");

      const record = {
        resultId: `res-${attemptId}`,
        attemptId,
        bankId: activeRun ? activeRun.bankId : "sp301",
        bankTitle: "SP 301: Social & Professional Issues",
        mode: activeRun ? activeRun.mode : payload.mode === "exam" ? "exam" : "practice",
        topic: topicVal,
        isRetry: Boolean(sourceAttemptId || topicVal === "missed"),
        sourceAttemptId,
        score: correctCount,
        total,
        correctCount,
        wrongCount,
        blankCount,
        accuracy,
        cleanSweep: total > 0 && correctCount === total,
        secondsElapsed,
        closeReason,
        missed,
        items: itemBreakdown,
        recordedAt: closedAtIso
      };

      if (activeRun) {
        activeRun.result = record;
        persistActiveRun();
      }

      const runs = readRunsAscending();
      runs.push(record);
      if (!writeJson(STORAGE_KEYS.runs, runs)) {
        throw new Error("Unable to save completed run to browser storage.");
      }

      return {
        ok: true,
        alreadyClosed: false,
        replayed: false,
        run: record,
        runs: runs.slice().reverse()
      };
    }

    function filterStoredRuns(runs, filters = {}) {
      const bankId = filters && filters.bankId ? String(filters.bankId).trim() : "all";
      const mode = filters && filters.mode ? String(filters.mode).trim().toLowerCase() : "all";
      const dateFrom = filters && /^\d{4}-\d{2}-\d{2}$/.test(String(filters.dateFrom || "").trim())
        ? String(filters.dateFrom).trim()
        : "";
      const dateTo = filters && /^\d{4}-\d{2}-\d{2}$/.test(String(filters.dateTo || "").trim())
        ? String(filters.dateTo).trim()
        : "";

      return runs.filter((run) => {
        if (bankId && bankId !== "all" && (run.bankId || "sp301") !== bankId) return false;
        if ((mode === "practice" || mode === "exam") && (run.mode || "practice") !== mode) return false;
        const rec = String(run.recordedAt || "");
        if (dateFrom && rec && rec < `${dateFrom}T00:00:00.000Z`) return false;
        if (dateTo && rec && rec > `${dateTo}T23:59:59.999Z`) return false;
        return true;
      });
    }

    function escapeCsvCell(value, neutralizeFormula = false) {
      let safe = String(value ?? "");
      if (neutralizeFormula && safe !== "" && ["=", "+", "-", "@"].includes(safe[0])) {
        safe = `'${safe}`;
      }
      return `"${safe.replace(/"/g, '""')}"`;
    }

    async function buildStaticRetryPlan(sourceAttemptId = null, filters = {}) {
      const bank = await loadQuestionBank();
      const byUid = new Map(bank.map((q) => [q.questionUid, q]));
      const byId = new Map(bank.map((q) => [q.id, q]));
      const runs = readRunsAscending().slice().reverse();

      const uniqueMissed = new Map();
      if (sourceAttemptId) {
        const src = runs.find((r) => r.attemptId === sourceAttemptId);
        if (!src) {
          return { ok: false, error: "Source result not found for retry." };
        }
        (Array.isArray(src.missed) ? src.missed : []).forEach((m) => {
          const key = m.questionUid || `id:${m.questionId}`;
          if (!uniqueMissed.has(key)) uniqueMissed.set(key, m);
        });
      } else {
        filterStoredRuns(runs, filters).forEach((run) => {
          (Array.isArray(run.missed) ? run.missed : []).forEach((m) => {
            const key = m.questionUid || `id:${m.questionId}`;
            if (!uniqueMissed.has(key)) uniqueMissed.set(key, m);
          });
        });
      }

      const eligibleQuestions = [];
      const excludedItems = [];
      const seenUids = new Set();

      uniqueMissed.forEach((m) => {
        const q = (m.questionUid && byUid.get(m.questionUid)) || (m.questionId && byId.get(Number(m.questionId))) || null;
        if (!q) {
          excludedItems.push({
            questionUid: m.questionUid || "",
            prompt: m.prompt || "(Untitled question)",
            reason: "removed",
            reasonLabel: "Question is no longer in the static bank"
          });
          return;
        }
        if (seenUids.has(q.questionUid)) return;
        seenUids.add(q.questionUid);
        eligibleQuestions.push(q);
      });

      return {
        ok: true,
        sourceAttemptId: sourceAttemptId || null,
        sourceBankId: "sp301",
        sourceMissedCount: uniqueMissed.size,
        eligibleCount: eligibleQuestions.length,
        excludedCount: excludedItems.length,
        excludedItems,
        editedCount: 0,
        editedItems: [],
        suggestLibrary: eligibleQuestions.length === 0 && excludedItems.length > 0,
        revisionPolicy: "current_published_with_preview",
        revisionPolicyDescription:
          "History keeps original pinned revisions; missed-item retries use current published revisions and disclose edited items upfront (D05).",
        eligibleQuestionUids: eligibleQuestions.map((q) => q.questionUid),
        eligibleQuestions
      };
    }

    const engineApi = {
      async getPreferences() {
        return { ok: true, preferences: readPreferences() };
      },

      async savePreferences(patch = {}) {
        const next = readPreferences();
        if (Object.prototype.hasOwnProperty.call(patch, "confirmIdentification")) {
          next.confirmIdentification = Boolean(patch.confirmIdentification);
        }
        if (Object.prototype.hasOwnProperty.call(patch, "examSecondsPerQuestion")) {
          next.examSecondsPerQuestion = normalizeExamSeconds(patch.examSecondsPerQuestion);
        }
        if (!writeJson(STORAGE_KEYS.preferences, next)) {
          throw new Error("Failed to save preferences to browser storage.");
        }
        return { ok: true, preferences: next };
      },

      async listBanks() {
        const bank = await loadQuestionBank();
        const topics = Array.from(new Set(bank.map((q) => q.topic))).sort();
        const mcqCount = bank.filter((q) => q.type === "mcq").length;
        const idCount = bank.filter((q) => q.type === "identification").length;
        return {
          ok: true,
          subjects: [],
          banks: [
            {
              id: "sp301",
              slug: "sp301",
              title: "SP 301: Social & Professional Issues",
              subject: null,
              description: "Static preview copy of the canonical 25-item SP 301 bank.",
              isArchived: false,
              publishedCount: bank.length,
              draftCount: 0,
              archivedCount: 0,
              mcqCount,
              identificationCount: idCount,
              topics
            }
          ]
        };
      },

      async createBank() {
        return authoringNotSupported();
      },

      async listQuestions(params = {}) {
        const bank = await loadQuestionBank();
        const filtered = filterBank(bank, { type: params.type || "all" });
        return { ok: true, bankId: "sp301", questions: filtered };
      },

      async saveQuestionDraft() {
        return authoringNotSupported();
      },

      async publishQuestion() {
        return authoringNotSupported();
      },

      async archiveQuestion() {
        throw new Error(authoringNotSupported().error);
      },

      async previewQuestion(input = {}) {
        return {
          ok: true,
          preview: {
            topic: String(input.topic || "General"),
            type: input.type === "identification" ? "identification" : "mcq",
            prompt: String(input.prompt || "(Untitled draft prompt)"),
            options: Array.isArray(input.options) ? input.options.filter((o) => String(o).trim() !== "") : [],
            caseSensitive: Boolean(input.caseSensitive),
            rationale: String(input.rationale || "")
          }
        };
      },

      async checkEligibility(filters = {}) {
        const bank = await loadQuestionBank();
        return { ok: true, eligibleCount: filterBank(bank, filters).length };
      },

      async previewRetry(params = {}) {
        const srcId = params && params.sourceAttemptId ? String(params.sourceAttemptId).trim() : null;
        const plan = await buildStaticRetryPlan(srcId, params || {});
        if (!plan.ok) return plan;
        const safePlan = Object.assign({}, plan);
        delete safePlan.eligibleQuestions;
        return safePlan;
      },

      async getActiveAttempt() {
        const run = await hydrateStoredActiveRun();
        const nowDate = nowFn();
        if (!run) {
          return { ok: true, activeAttempt: null, expiredAttempt: null };
        }
        if (run.status === "closed" && run.result) {
          return {
            ok: true,
            activeAttempt: null,
            expiredAttempt: run.result.closeReason === "expired" ? { status: "closed", expired: true, run: run.result } : null,
            run: run.result
          };
        }
        if (isRunExpired(run, nowDate)) {
          const fin = finalizeActiveRunSync({ closeReason: "expired" });
          return {
            ok: true,
            activeAttempt: null,
            expiredAttempt: { status: "closed", expired: true, closeReason: "expired", run: fin.run },
            run: fin.run
          };
        }
        return {
          ok: true,
          activeAttempt: serializeActiveRun(run, nowDate),
          expiredAttempt: null
        };
      },

      async abandonAttempt() {
        const run = await hydrateStoredActiveRun();
        if (!run || run.status !== "active") {
          return { ok: true, abandoned: false };
        }
        const nowDate = nowFn();
        if (isRunExpired(run, nowDate)) {
          const fin = finalizeActiveRunSync({ closeReason: "expired" });
          return { ok: true, abandoned: false, expired: true, run: fin.run };
        }
        run.status = "abandoned";
        activeRun = null;
        persistActiveRun();
        return { ok: true, abandoned: true };
      },

      async startRun(payload = {}) {
        const quickReview = Boolean(payload.quickReview);
        const sourceAttemptId = payload.sourceAttemptId ? String(payload.sourceAttemptId).trim() : "";
        let mode = quickReview ? "practice" : payload.mode === "exam" ? "exam" : "practice";
        let topic = typeof payload.topic === "string" && payload.topic !== "" ? payload.topic : "all";
        const type = typeof payload.type === "string" && payload.type !== "" ? payload.type : "all";
        const isRetry = Boolean(sourceAttemptId || topic === "missed");

        let eligible;
        if (isRetry) {
          mode = "practice";
          if (sourceAttemptId) topic = "missed";
          const plan = await buildStaticRetryPlan(sourceAttemptId || null, { bankId: "sp301" });
          if (!plan.ok) return plan;
          eligible = plan.eligibleQuestions;
        } else {
          const all = await loadQuestionBank();
          eligible = filterBank(all, { topic, type });
        }
        const eligibleCount = eligible.length;

        let requestedCount = null;
        if (quickReview) {
          requestedCount = Math.min(5, Math.max(1, eligibleCount));
        } else if (payload.count && payload.count !== "all" && Number.isFinite(Number(payload.count))) {
          const n = Number.parseInt(String(payload.count), 10);
          if (n > 0) requestedCount = n;
        }

        if (eligibleCount === 0) {
          return {
            ok: false,
            code: "ZERO_MATCHES",
            eligibleCount: 0,
            requestedCount,
            error:
              isRetry
                ? "No previously missed questions found yet. Complete a run with missed items first."
                : "No published questions match your current filters. Reset filters to see available items."
          };
        }

        if (requestedCount !== null && requestedCount > eligibleCount && !payload.confirmInsufficient) {
          return {
            ok: false,
            code: "INSUFFICIENT_ITEMS",
            eligibleCount,
            requestedCount,
            error: `You requested ${requestedCount} items, but only ${eligibleCount} eligible item(s) match. Choose 'Use ${eligibleCount}' or change filters.`
          };
        }

        let selected = shuffleArray(eligible, rng);
        if (requestedCount !== null) {
          selected = selected.slice(0, Math.min(requestedCount, eligibleCount));
        }

        const nowDate = nowFn();
        const prefs = readPreferences();
        const examTotalSeconds = mode === "exam" ? selected.length * prefs.examSecondsPerQuestion : null;
        const deadlineAt =
          mode === "exam" && examTotalSeconds !== null
            ? new Date(nowDate.getTime() + examTotalSeconds * 1000).toISOString()
            : null;

        attemptSeq += 1;
        const attemptId = `static-${nowDate.getTime()}-${attemptSeq}-${Math.floor(rng() * 1e6)}`;
        const itemsByItemId = new Map();
        const itemsByLegacyId = new Map();
        const items = selected.map((q, ordinal) => {
          const attemptItemId = `${attemptId}-i${ordinal}`;
          const displayChoices = q.type === "mcq" ? shuffleArray(q.choices, rng) : [];
          const entry = {
            attemptItemId,
            ordinal,
            question: q,
            displayChoices,
            isFlagged: false,
            response: null
          };
          itemsByItemId.set(attemptItemId, entry);
          itemsByLegacyId.set(q.id, entry);
          return entry;
        });

        activeRun = {
          attemptId,
          mode,
          bankId: "sp301",
          topic,
          type,
          quickReview,
          isRetry,
          sourceAttemptId: sourceAttemptId || null,
          status: "active",
          startedAt: nowDate.toISOString(),
          deadlineAt,
          examTotalSeconds,
          preferences: prefs,
          items,
          itemsByItemId,
          itemsByLegacyId,
          result: null
        };
        persistActiveRun();

        const serialized = serializeActiveRun(activeRun, nowDate);
        serialized.isRetry = isRetry;
        serialized.sourceAttemptId = sourceAttemptId || null;
        return serialized;
      },

      async toggleFlag(payload = {}) {
        return engineApi.gradeAnswer(Object.assign({}, payload, { action: "flag" }));
      },

      async gradeAnswer(payload = {}) {
        const opId = payload.operationId ? String(payload.operationId) : "";
        if (opId && receipts.has(opId)) {
          return Object.assign({}, receipts.get(opId), { replayed: true });
        }

        const run = await hydrateStoredActiveRun();
        const nowDate = nowFn();
        if (!run || run.status !== "active") {
          throw makeCodedError("No active run found. Start a session first.", "ATTEMPT_CLOSED");
        }

        if (isRunExpired(run, nowDate)) {
          const fin = finalizeActiveRunSync({ closeReason: "expired" });
          throw makeCodedError(
            "Exam time expired before this change arrived. Your confirmed answers have been finalized.",
            "ATTEMPT_EXPIRED",
            { ok: false, code: "ATTEMPT_EXPIRED", expired: true, run: fin.run }
          );
        }

        let entry = null;
        if (payload.attemptItemId && run.itemsByItemId.has(payload.attemptItemId)) {
          entry = run.itemsByItemId.get(payload.attemptItemId);
        } else if (typeof payload.questionId !== "undefined") {
          entry = run.itemsByLegacyId.get(Number.parseInt(String(payload.questionId), 10));
        }
        if (!entry) {
          throw new Error("Invalid question ID for current run.");
        }

        if (payload.action === "flag") {
          entry.isFlagged =
            typeof payload.isFlagged !== "undefined" ? Boolean(payload.isFlagged) : !entry.isFlagged;
          persistActiveRun();
          const flaggedCount = run.items.filter((it) => it.isFlagged).length;
          const out = {
            ok: true,
            action: "flag",
            mode: run.mode,
            attemptId: run.attemptId,
            attemptItemId: entry.attemptItemId,
            questionId: entry.question.id,
            isFlagged: entry.isFlagged,
            flaggedCount,
            operationId: opId || null,
            replayed: false,
            serverNow: nowDate.toISOString(),
            deadlineAt: run.deadlineAt,
            remainingSeconds: remainingSecondsForRun(run, nowDate)
          };
          if (opId) receipts.set(opId, out);
          return out;
        }

        const isPractice = run.mode !== "exam";
        if (entry.response && entry.response.isLocked) {
          throw makeCodedError("This practice answer is already checked and locked.", "RESPONSE_LOCKED");
        }

        const currentVersion = entry.response ? Number(entry.response.version || 1) : 0;
        if (
          typeof payload.expectedVersion !== "undefined" &&
          payload.expectedVersion !== null &&
          Number(payload.expectedVersion) !== currentVersion
        ) {
          throw makeCodedError(
            "A newer confirmed answer was already saved.",
            "STALE_VERSION",
            {
              ok: false,
              code: "STALE_VERSION",
              confirmedVersion: currentVersion,
              confirmedResponse: {
                type: entry.question.type,
                choiceId: entry.response ? entry.response.choiceId : null,
                answerText: entry.response ? entry.response.typedText : null,
                label: entry.response ? entry.response.userAnswer : "(Blank)"
              }
            }
          );
        }

        const q = entry.question;
        let isCorrect = false;
        let userAnswerLabel = "";
        let correctAnswerLabel = "";
        let selectedChoiceId = null;
        let correctChoiceId = null;

        if (q.type === "mcq") {
          const correctChoice = entry.displayChoices.find((c) => c.isCorrect) || entry.displayChoices[0];
          correctChoiceId = correctChoice ? correctChoice.id : null;
          correctAnswerLabel = correctChoice ? correctChoice.text : "";

          let chosen = null;
          if (payload.choiceId) {
            chosen = entry.displayChoices.find((c) => c.id === payload.choiceId) || null;
          } else if (typeof payload.selectedIndex !== "undefined") {
            const idx = Number.parseInt(String(payload.selectedIndex), 10);
            chosen = entry.displayChoices[idx] || null;
          }
          if (!chosen) {
            throw new Error("Please select a valid option.");
          }

          selectedChoiceId = chosen.id;
          userAnswerLabel = chosen.text;
          isCorrect = Boolean(chosen.isCorrect);
        } else {
          const trimmed = String(payload.answerText ?? "").trim();
          if (!trimmed) {
            throw new Error("Please enter an identification answer.");
          }
          correctAnswerLabel = q.answer;
          userAnswerLabel = trimmed;
          isCorrect = evaluateIdentificationAnswer(trimmed, q.answer, q.aliases, q.caseSensitive);
        }

        const newVersion = currentVersion + 1;
        entry.response = {
          choiceId: selectedChoiceId,
          typedText: q.type === "identification" ? userAnswerLabel : null,
          isCorrect,
          userAnswer: userAnswerLabel,
          correctAnswer: correctAnswerLabel,
          correctChoiceId,
          version: newVersion,
          savedAt: nowDate.toISOString(),
          isLocked: isPractice
        };
        persistActiveRun();

        let score = 0;
        let answeredCount = 0;
        let flaggedCount = 0;
        run.items.forEach((it) => {
          if (it.isFlagged) flaggedCount += 1;
          if (it.response) {
            answeredCount += 1;
            if (it.response.isCorrect) score += 1;
          }
        });

        let out;
        if (isPractice) {
          out = {
            ok: true,
            mode: "practice",
            attemptId: run.attemptId,
            attemptItemId: entry.attemptItemId,
            questionId: q.id,
            questionUid: q.questionUid,
            saved: true,
            version: newVersion,
            savedAt: nowDate.toISOString(),
            operationId: opId || null,
            replayed: false,
            isCorrect,
            isLocked: true,
            selectedChoiceId,
            correctChoiceId,
            userAnswer: userAnswerLabel,
            correctAnswer: correctAnswerLabel,
            acceptedAliases: Array.isArray(q.aliases) ? q.aliases : [],
            rationale: q.rationale,
            score,
            total: run.items.length,
            answeredCount,
            blankCount: Math.max(0, run.items.length - answeredCount),
            flaggedCount,
            serverNow: nowDate.toISOString()
          };
        } else {
          // Strict live Exam response parity (omits keys, rationale, correctness, score)
          out = {
            ok: true,
            mode: "exam",
            attemptId: run.attemptId,
            attemptItemId: entry.attemptItemId,
            questionId: q.id,
            questionUid: q.questionUid,
            saved: true,
            isLocked: false,
            version: newVersion,
            savedAt: nowDate.toISOString(),
            operationId: opId || null,
            replayed: false,
            selectedChoiceId,
            userAnswer: userAnswerLabel,
            total: run.items.length,
            answeredCount,
            blankCount: Math.max(0, run.items.length - answeredCount),
            flaggedCount,
            serverNow: nowDate.toISOString(),
            deadlineAt: run.deadlineAt,
            remainingSeconds: remainingSecondsForRun(run, nowDate)
          };
        }

        if (opId) receipts.set(opId, out);
        return out;
      },

      async finishRun(payload = {}) {
        const opId = payload.operationId ? String(payload.operationId) : "";
        if (opId && receipts.has(opId)) {
          return Object.assign({}, receipts.get(opId), {
            replayed: true,
            runs: readRunsAscending().slice().reverse()
          });
        }
        await hydrateStoredActiveRun();
        const out = finalizeActiveRunSync(payload);
        if (opId) receipts.set(opId, out);
        return out;
      },

      async getPastRuns(filters = {}) {
        const runs = filterStoredRuns(readRunsAscending().slice().reverse(), filters || {});
        return { ok: true, filters: filters || {}, runs };
      },

      async getRunDetail(attemptId) {
        const runs = readRunsAscending().slice().reverse();
        const found = runs.find((r) => r.attemptId === attemptId);
        if (!found) {
          throw new Error("Saved result not found.");
        }
        const retryAttempts = runs
          .filter((r) => r.sourceAttemptId === attemptId)
          .map((r) => ({
            attemptId: r.attemptId,
            resultId: r.resultId || `res-${r.attemptId}`,
            score: r.score,
            total: r.total,
            accuracy: r.accuracy,
            recordedAt: r.recordedAt
          }));
        return {
          ok: true,
          run: Object.assign({}, found, { retryAttempts })
        };
      },

      async exportSummary(opts = {}) {
        const format = opts && opts.format === "csv" ? "csv" : "json";
        const params = (opts && opts.params) || {};
        const allDesc = readRunsAscending().slice().reverse();
        let exportRuns;
        let slug = "history";

        if (params.attemptId) {
          const found = allDesc.find((r) => r.attemptId === params.attemptId);
          if (!found) throw new Error("Result not found for export.");
          exportRuns = [found];
          slug = String(params.attemptId).replace(/[^a-zA-Z0-9_-]/g, "") || "run";
        } else {
          exportRuns = filterStoredRuns(allDesc, params);
        }

        if (format === "csv") {
          const headers = [
            "exportType",
            "restorableBackup",
            "resultId",
            "attemptId",
            "recordedAt",
            "mode",
            "bankId",
            "topic",
            "score",
            "total",
            "correctCount",
            "wrongCount",
            "blankCount",
            "accuracyPct",
            "closeReason",
            "secondsElapsed",
            "isRetry",
            "sourceAttemptId"
          ];
          const lines = [headers.join(",")];
          exportRuns.forEach((run) => {
            const total = Number(run.total || 0);
            const score = Number(run.score || 0);
            const correct = Number(run.correctCount ?? score);
            const wrong = Number(run.wrongCount ?? 0);
            const blank = Number(run.blankCount ?? Math.max(0, total - correct - wrong));
            const pct = typeof run.accuracy === "number" ? run.accuracy : total > 0 ? Math.round((correct / total) * 100) : 0;
            lines.push(
              [
                escapeCsvCell("quizite-summary"),
                escapeCsvCell("false"),
                escapeCsvCell(run.resultId || ""),
                escapeCsvCell(run.attemptId || ""),
                escapeCsvCell(run.recordedAt || ""),
                escapeCsvCell(run.mode || "practice"),
                escapeCsvCell(run.bankId || "sp301"),
                escapeCsvCell(run.topic || "all", true),
                escapeCsvCell(score),
                escapeCsvCell(total),
                escapeCsvCell(correct),
                escapeCsvCell(wrong),
                escapeCsvCell(blank),
                escapeCsvCell(pct),
                escapeCsvCell(run.closeReason || "manual"),
                escapeCsvCell(Number(run.secondsElapsed || 0)),
                escapeCsvCell(run.isRetry ? "true" : "false"),
                escapeCsvCell(run.sourceAttemptId || "")
              ].join(",")
            );
          });
          return {
            ok: true,
            format: "csv",
            mimeType: "text/csv;charset=utf-8",
            filename: `quizite-summary-only-${slug}.csv`,
            content: `${lines.join("\n")}\n`
          };
        }

        const payload = {
          exportType: "quizite-summary",
          schemaType: "summary-only",
          formatVersion: "1",
          restorableBackup: false,
          warning: "Summary export only. Not a workspace backup and cannot be used to restore Quizite data.",
          exportedAt: nowFn().toISOString(),
          filters: params,
          runCount: exportRuns.length,
          runs: exportRuns
        };
        return {
          ok: true,
          format: "json",
          mimeType: "application/json;charset=utf-8",
          filename: `quizite-summary-only-${slug}.json`,
          content: JSON.stringify(payload, null, 2)
        };
      },

      async previewDeleteHistory(payload = {}) {
        const allDesc = readRunsAscending().slice().reverse();
        const scope = ["selected", "filtered", "all"].includes(String(payload.scope || "").toLowerCase())
          ? String(payload.scope).toLowerCase()
          : "selected";

        let matched = [];
        let scopeLabel = "";
        if (scope === "selected") {
          const wanted = new Set(Array.isArray(payload.attemptIds) ? payload.attemptIds.map(String) : []);
          matched = allDesc.filter((r) => r.attemptId && wanted.has(String(r.attemptId)));
          scopeLabel =
            matched.length === 1 ? "1 selected saved result" : `${matched.length} selected saved results`;
        } else if (scope === "filtered") {
          matched = filterStoredRuns(allDesc, payload.filters || {});
          scopeLabel = "Filtered history view";
        } else {
          matched = allDesc;
          scopeLabel = "All saved run history";
        }

        return {
          ok: true,
          scope,
          scopeLabel,
          affectedCount: matched.length,
          affectedAttemptCount: matched.length,
          affectedLegacyCount: 0,
          affectedAttemptIds: matched.map((r) => String(r.attemptId || "")).filter(Boolean),
          affectedLegacySummaryIds: [],
          affectedRuns: matched.map((r) => ({
            attemptId: String(r.attemptId || ""),
            resultId: String(r.resultId || ""),
            bankId: String(r.bankId || "sp301"),
            bankTitle: String(r.bankTitle || "SP 301"),
            mode: String(r.mode || "practice"),
            score: Number(r.score || 0),
            total: Number(r.total || 0),
            accuracy: Number(r.accuracy || 0),
            recordedAt: String(r.recordedAt || "")
          })),
          totalSavedCount: allDesc.length,
          remainingCount: Math.max(0, allDesc.length - matched.length),
          preservedGuarantee:
            "Question banks, active sessions, and all unselected history runs will be preserved."
        };
      },

      async deleteHistory(payload = {}) {
        const preview = await engineApi.previewDeleteHistory(payload);
        if (preview.affectedCount === 0) {
          return {
            ok: false,
            code: "NOTHING_SELECTED",
            error: "No saved results matched the selected deletion scope."
          };
        }
        const removeSet = new Set(preview.affectedAttemptIds);
        const existingAsc = readRunsAscending();
        const keptAsc =
          preview.scope === "all"
            ? []
            : existingAsc.filter((r) => !r.attemptId || !removeSet.has(String(r.attemptId)));

        if (!writeJson(STORAGE_KEYS.runs, keptAsc)) {
          throw new Error("Unable to delete selected history from browser storage.");
        }

        const returnFilters = payload.returnFilters || {};
        const visibleDesc = filterStoredRuns(keptAsc.slice().reverse(), returnFilters);
        return {
          ok: true,
          scope: preview.scope,
          deletedCount: existingAsc.length - keptAsc.length,
          deletedAttemptIds: preview.affectedAttemptIds,
          deletedLegacyIds: [],
          remainingCount: keptAsc.length,
          runs: visibleDesc
        };
      },

      async getDataStatus() {
        const bank = await loadQuestionBank();
        const runs = readRunsAscending();
        return {
          ok: true,
          schemaVersion: "1",
          storageDriver: "localStorage (static preview)",
          counts: {
            banks: 1,
            questions: bank.length,
            questionRevisions: bank.length,
            activeAttempts: activeRun && activeRun.status === "active" ? 1 : 0,
            closedResults: runs.length,
            reconciliationConflicts: 0,
            openConflicts: 0,
            legacySummaries: 0
          },
          conflicts: [],
          legacySummaries: []
        };
      },

      async exportWorkspaceBackup() {
        throw new Error(
          "Versioned SQLite workspace backups are available in PHP Host mode. Static preview supports summary exports and scoped browser history deletion."
        );
      },

      async previewBackupRestore(payload = {}) {
        const raw = typeof payload.rawContent === "string" ? payload.rawContent.trim() : "";
        if (raw.startsWith("exportType,restorableBackup") || raw.includes('"restorableBackup": false') || raw.includes('"exportType": "quizite-summary"')) {
          return {
            ok: false,
            code: "SUMMARY_EXPORT_NOT_RESTORABLE",
            error:
              "This file is a labeled summary-only export, not a restorable workspace backup. Full backup/restore also requires PHP Host mode."
          };
        }
        return {
          ok: false,
          code: "BACKUP_UNSUPPORTED_STATIC",
          error:
            "Workspace backup restore requires PHP Host mode with SQLite storage. Active browser preview data was not modified."
        };
      },

      async restoreWorkspaceBackup(payload = {}) {
        return engineApi.previewBackupRestore(payload);
      },

      async clearPastRuns() {
        if (!writeJson(STORAGE_KEYS.runs, [])) {
          throw new Error("Unable to clear run history from browser storage.");
        }
        return { ok: true, runs: [] };
      }
    };

    return engineApi;
  }

  const exported = Object.freeze({
    create,
    normalizeIdentificationAnswer,
    evaluateIdentificationAnswer,
    normalizeExamSeconds,
    normalizeQuestionRecord
  });

  globalScope.QuiziteStaticEngine = exported;
  if (typeof module !== "undefined" && module.exports) {
    module.exports = exported;
  }
})(typeof window !== "undefined" ? window : globalThis);
