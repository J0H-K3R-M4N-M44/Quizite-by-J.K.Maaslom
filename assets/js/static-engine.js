/**
 * Quizite browser-only static engine (packaged for cf-static / Cloudflare Pages preview only).
 * Implements the unified QuiziteClient contract over the static SP 301 JSON bank and localStorage,
 * including M2 shuffled choice identities, eligibility checks, Quick Review, locked Practice
 * feedback, and exact S13 scoring. Authoring mutations require the authoritative PHP Host.
 */
(function initQuiziteStaticEngine(globalScope) {
  "use strict";

  const STORAGE_KEYS = Object.freeze({
    preferences: "quizite.static.preferences.v1",
    runs: "quizite.static.runs.v1"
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

  function create(runtime = {}, hooks = {}) {
    const storage = resolveStorage(hooks.storage);
    const nowFn = typeof hooks.now === "function" ? hooks.now : () => new Date();
    const rng = typeof hooks.rng === "function" ? hooks.rng : Math.random;
    const dataUrl = runtime.staticDataUrl || "data/questions.json";

    let cachedBank = null;
    let activeRun = null;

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

    return {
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

      async getActiveAttempt() {
        return { ok: true, activeAttempt: null };
      },

      async startRun(payload = {}) {
        const quickReview = Boolean(payload.quickReview);
        let mode = quickReview ? "practice" : payload.mode === "exam" ? "exam" : "practice";
        const topic = typeof payload.topic === "string" && payload.topic !== "" ? payload.topic : "all";
        const type = typeof payload.type === "string" && payload.type !== "" ? payload.type : "all";
        if (topic === "missed") mode = "practice";

        const all = await loadQuestionBank();
        const eligible = filterBank(all, { topic, type });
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
              topic === "missed"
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

        const attemptId = `static-${Date.now()}-${Math.floor(rng() * 1e6)}`;
        const itemsByItemId = new Map();
        const itemsByLegacyId = new Map();
        const clientQuestions = selected.map((q, ordinal) => {
          const attemptItemId = `${attemptId}-i${ordinal}`;
          let displayChoices = [];
          if (q.type === "mcq") {
            displayChoices = shuffleArray(q.choices, rng);
          }

          const internal = {
            attemptItemId,
            ordinal,
            question: q,
            displayChoices,
            response: null
          };
          itemsByItemId.set(attemptItemId, internal);
          itemsByLegacyId.set(q.id, internal);

          const pub = {
            id: q.id,
            attemptItemId,
            ordinal,
            questionUid: q.questionUid,
            revisionId: q.revisionId,
            revisionNumber: q.revisionNumber,
            topic: q.topic,
            type: q.type,
            prompt: q.prompt,
            isAnswered: false,
            isLocked: false
          };
          if (q.type === "mcq") {
            pub.choices = displayChoices.map((c) => ({ id: c.id, text: c.text }));
            pub.options = displayChoices.map((c) => c.text);
          } else {
            pub.caseSensitive = Boolean(q.caseSensitive);
          }
          return pub;
        });

        activeRun = {
          attemptId,
          mode,
          bankId: "sp301",
          topic,
          type,
          quickReview,
          status: "active",
          items: selected.map((q, ordinal) => itemsByItemId.get(`${attemptId}-i${ordinal}`)),
          itemsByItemId,
          itemsByLegacyId,
          result: null
        };

        return {
          ok: true,
          attemptId,
          status: "active",
          mode,
          bankId: "sp301",
          topic,
          type,
          quickReview,
          score: 0,
          total: selected.length,
          answeredCount: 0,
          blankCount: selected.length,
          preferences: readPreferences(),
          questions: clientQuestions
        };
      },

      async gradeAnswer(payload = {}) {
        if (!activeRun || activeRun.status !== "active") {
          throw new Error("No active run found. Start a session first.");
        }

        let entry = null;
        if (payload.attemptItemId && activeRun.itemsByItemId.has(payload.attemptItemId)) {
          entry = activeRun.itemsByItemId.get(payload.attemptItemId);
        } else if (typeof payload.questionId !== "undefined") {
          entry = activeRun.itemsByLegacyId.get(Number.parseInt(String(payload.questionId), 10));
        }
        if (!entry) {
          throw new Error("Invalid question ID for current run.");
        }

        const isPractice = activeRun.mode !== "exam";
        if (entry.response && entry.response.isLocked) {
          const err = new Error("This practice answer is already checked and locked.");
          err.code = "RESPONSE_LOCKED";
          throw err;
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

        entry.response = {
          choiceId: selectedChoiceId,
          typedText: q.type === "identification" ? userAnswerLabel : null,
          isCorrect,
          userAnswer: userAnswerLabel,
          correctAnswer: correctAnswerLabel,
          isLocked: isPractice
        };

        let score = 0;
        let answeredCount = 0;
        activeRun.items.forEach((it) => {
          if (it.response) {
            answeredCount += 1;
            if (it.response.isCorrect) score += 1;
          }
        });

        return {
          ok: true,
          attemptId: activeRun.attemptId,
          attemptItemId: entry.attemptItemId,
          questionId: q.id,
          questionUid: q.questionUid,
          isCorrect,
          isLocked: isPractice,
          selectedChoiceId,
          correctChoiceId,
          userAnswer: userAnswerLabel,
          correctAnswer: correctAnswerLabel,
          rationale: q.rationale,
          score,
          total: activeRun.items.length,
          answeredCount,
          blankCount: Math.max(0, activeRun.items.length - answeredCount)
        };
      },

      async finishRun(payload = {}) {
        if (activeRun && activeRun.result) {
          return {
            ok: true,
            run: activeRun.result,
            runs: readRunsAscending().slice().reverse()
          };
        }

        let correctCount = 0;
        let wrongCount = 0;
        let blankCount = 0;
        let missed = [];
        let total = 0;

        if (activeRun) {
          total = activeRun.items.length;
          activeRun.items.forEach((it) => {
            const q = it.question;
            const correctText =
              q.type === "mcq"
                ? (it.displayChoices.find((c) => c.isCorrect) || { text: "" }).text
                : q.answer;
            if (!it.response) {
              blankCount += 1;
              missed.push({
                questionId: q.id,
                questionUid: q.questionUid,
                prompt: q.prompt,
                status: "blank",
                userAnswer: "(Blank)",
                correctAnswer: correctText,
                rationale: q.rationale
              });
            } else if (it.response.isCorrect) {
              correctCount += 1;
            } else {
              wrongCount += 1;
              missed.push({
                questionId: q.id,
                questionUid: q.questionUid,
                prompt: q.prompt,
                status: "wrong",
                userAnswer: it.response.userAnswer,
                correctAnswer: correctText,
                rationale: q.rationale
              });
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

        const accuracy = total > 0 ? Math.round((correctCount / total) * 100) : 0;
        const record = {
          attemptId: activeRun ? activeRun.attemptId : null,
          bankId: activeRun ? activeRun.bankId : "sp301",
          mode: activeRun ? activeRun.mode : payload.mode === "exam" ? "exam" : "practice",
          topic: activeRun ? activeRun.topic : String(payload.topic || "all"),
          score: correctCount,
          total,
          correctCount,
          wrongCount,
          blankCount,
          accuracy,
          cleanSweep: total > 0 && correctCount === total,
          secondsElapsed: Math.max(0, Number.parseInt(String(payload.secondsElapsed ?? 0), 10) || 0),
          missed,
          recordedAt: nowFn().toISOString()
        };

        if (activeRun) {
          activeRun.result = record;
        }

        const runs = readRunsAscending();
        runs.push(record);
        if (!writeJson(STORAGE_KEYS.runs, runs)) {
          throw new Error("Unable to save completed run to browser storage.");
        }

        return {
          ok: true,
          run: record,
          runs: runs.slice().reverse()
        };
      },

      async getPastRuns() {
        return { ok: true, runs: readRunsAscending().slice().reverse() };
      },

      async clearPastRuns() {
        if (!writeJson(STORAGE_KEYS.runs, [])) {
          throw new Error("Unable to clear run history from browser storage.");
        }
        return { ok: true, runs: [] };
      }
    };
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
