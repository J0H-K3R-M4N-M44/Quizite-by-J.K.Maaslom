/**
 * Quizite browser-only static engine (packaged for cf-static / Cloudflare Pages only).
 * Implements the exact 7-method QuiziteClient contract against a static JSON bank
 * and browser localStorage. Note: static mode exposes the bundled question bank to
 * the browser and relies on the client clock (S24/Q03/R12 waiver for preview/personal use).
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

  function normalizeQuestionRecord(row) {
    const type = (row.type || row.q_type || "mcq") === "identification" ? "identification" : "mcq";
    const question = {
      id: Number.parseInt(String(row.id ?? 0), 10) || 0,
      topic: String(row.topic ?? "Professional Ethics"),
      type,
      prompt: String(row.prompt ?? ""),
      rationale: String(row.rationale ?? "")
    };

    if (type === "mcq") {
      const options = Array.isArray(row.options) ? row.options.map((opt) => String(opt)) : [];
      question.options = options;
      if (typeof row.answerIndex !== "undefined") {
        question.answerIndex = Number.parseInt(String(row.answerIndex), 10) || 0;
      } else if (typeof row.correct_answer !== "undefined") {
        const idx = options.indexOf(String(row.correct_answer));
        question.answerIndex = idx >= 0 ? idx : 0;
      } else {
        question.answerIndex = 0;
      }
    } else {
      question.answer = String(row.answer ?? row.correct_answer ?? "");
      question.caseSensitive = Boolean(row.caseSensitive || row.case_sensitive);
    }

    return question;
  }

  function sanitizeQuestionForClient(question) {
    const publicQuestion = {
      id: question.id,
      topic: question.topic,
      type: question.type,
      prompt: question.prompt
    };

    if (question.type === "mcq") {
      publicQuestion.options = question.options.slice();
    } else {
      publicQuestion.caseSensitive = Boolean(question.caseSensitive);
    }

    return publicQuestion;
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
      getItem(key) {
        return map.has(key) ? map.get(key) : null;
      },
      setItem(key, value) {
        map.set(key, String(value));
      },
      removeItem(key) {
        map.delete(key);
      }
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
      // Fall back to in-memory storage if browser blocks localStorage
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
        const parsed = JSON.parse(raw);
        return parsed ?? fallback;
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

      cachedBank = rawRows.map(normalizeQuestionRecord);
      return cachedBank;
    }

    return {
      async getPreferences() {
        return {
          ok: true,
          preferences: readPreferences()
        };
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

        return {
          ok: true,
          preferences: next
        };
      },

      async startRun(payload = {}) {
        let mode = payload.mode === "exam" ? "exam" : "practice";
        const topic = typeof payload.topic === "string" && payload.topic !== "" ? payload.topic : "all";
        let bank = await loadQuestionBank();

        if (topic === "missed") {
          mode = "practice";
          const runs = readRunsAscending();
          const missedIds = new Set();
          const missedPrompts = new Set();

          runs.forEach((runItem) => {
            if (Array.isArray(runItem.missed)) {
              runItem.missed.forEach((m) => {
                if (m && m.questionId) {
                  missedIds.add(Number.parseInt(String(m.questionId), 10));
                }
                if (m && m.prompt) {
                  missedPrompts.add(String(m.prompt).trim());
                }
              });
            }
          });

          bank = bank.filter(
            (q) => missedIds.has(q.id) || missedPrompts.has(String(q.prompt).trim())
          );

          if (bank.length === 0) {
            throw new Error(
              "No previously missed questions found yet. Complete a run with missed items first."
            );
          }
        } else if (topic !== "all") {
          bank = bank.filter((q) => q.topic === topic);
        }

        if (bank.length === 0) {
          throw new Error("No questions found for the selected topic.");
        }

        const shuffled = shuffleArray(bank, rng);
        const answerKey = new Map();
        const clientQuestions = shuffled.map((q) => {
          answerKey.set(q.id, q);
          return sanitizeQuestionForClient(q);
        });

        activeRun = {
          mode,
          topic,
          score: 0,
          total: shuffled.length,
          answeredIds: new Set(),
          answerKey,
          startedAt: Math.floor(nowFn().getTime() / 1000)
        };

        return {
          ok: true,
          mode,
          topic,
          score: 0,
          total: shuffled.length,
          preferences: readPreferences(),
          questions: clientQuestions
        };
      },

      async gradeAnswer(payload = {}) {
        if (!activeRun || activeRun.answerKey.size === 0) {
          throw new Error("No active run found. Start a game first.");
        }

        const questionId = Number.parseInt(String(payload.questionId ?? 0), 10);
        const question = activeRun.answerKey.get(questionId);
        if (!question) {
          throw new Error("Invalid question ID for current run.");
        }

        const alreadyAnswered = activeRun.answeredIds.has(questionId);
        let isCorrect = false;
        let userAnswerLabel = "";
        let correctAnswerLabel = "";

        if (question.type === "mcq") {
          const selectedIndex =
            typeof payload.selectedIndex === "undefined"
              ? -1
              : Number.parseInt(String(payload.selectedIndex), 10);
          const correctIndex = question.answerIndex;
          const options = question.options || [];

          if (selectedIndex < 0 || selectedIndex >= options.length) {
            throw new Error("Please select a valid option.");
          }

          isCorrect = selectedIndex === correctIndex;
          userAnswerLabel = String(options[selectedIndex]);
          correctAnswerLabel = String(options[correctIndex] ?? "");
        } else {
          const rawAnswer = String(payload.answerText ?? "");
          const trimmedAnswer = rawAnswer.trim();
          if (trimmedAnswer === "") {
            throw new Error("Please enter an identification answer.");
          }

          const caseSensitive = Boolean(question.caseSensitive);
          const expectedAnswer = String(question.answer ?? "");
          const normalizedUser = normalizeIdentificationAnswer(trimmedAnswer, caseSensitive);
          const normalizedExpected = normalizeIdentificationAnswer(expectedAnswer, caseSensitive);

          isCorrect = normalizedUser === normalizedExpected;
          userAnswerLabel = trimmedAnswer;
          correctAnswerLabel = expectedAnswer;
        }

        if (!alreadyAnswered) {
          activeRun.answeredIds.add(questionId);
          if (isCorrect) {
            activeRun.score += 1;
          }
        }

        return {
          ok: true,
          questionId,
          isCorrect,
          userAnswer: userAnswerLabel,
          correctAnswer: correctAnswerLabel,
          rationale: String(question.rationale ?? ""),
          score: activeRun.score,
          total: activeRun.total
        };
      },

      async finishRun(payload = {}) {
        const mode =
          activeRun && activeRun.mode
            ? activeRun.mode
            : payload.mode === "exam"
              ? "exam"
              : "practice";
        const topic =
          activeRun && activeRun.topic
            ? activeRun.topic
            : typeof payload.topic === "string" && payload.topic !== ""
              ? payload.topic
              : "all";
        const score =
          activeRun && typeof activeRun.score === "number"
            ? activeRun.score
            : Math.max(0, Number.parseInt(String(payload.score ?? 0), 10) || 0);
        const total =
          activeRun && typeof activeRun.total === "number"
            ? activeRun.total
            : Math.max(0, Number.parseInt(String(payload.total ?? 0), 10) || 0);
        const secondsElapsed = Math.max(
          0,
          Number.parseInt(String(payload.secondsElapsed ?? 0), 10) || 0
        );
        const missed = Array.isArray(payload.missed) ? payload.missed : [];
        const accuracy = total > 0 ? Math.round((score / total) * 100) : 0;

        const record = {
          mode,
          topic,
          score,
          total,
          accuracy,
          secondsElapsed,
          missed,
          recordedAt: nowFn().toISOString()
        };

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
        return {
          ok: true,
          runs: readRunsAscending().slice().reverse()
        };
      },

      async clearPastRuns() {
        if (!writeJson(STORAGE_KEYS.runs, [])) {
          throw new Error("Unable to clear run history from browser storage.");
        }
        return {
          ok: true,
          runs: []
        };
      }
    };
  }

  const exported = Object.freeze({
    create,
    normalizeIdentificationAnswer,
    normalizeExamSeconds,
    normalizeQuestionRecord,
    sanitizeQuestionForClient
  });

  globalScope.QuiziteStaticEngine = exported;
  if (typeof module !== "undefined" && module.exports) {
    module.exports = exported;
  }
})(typeof window !== "undefined" ? window : globalThis);
