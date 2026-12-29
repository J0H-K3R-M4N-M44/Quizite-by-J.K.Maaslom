document.addEventListener("DOMContentLoaded", () => {
  const client = window.QuiziteClient;
  const runtime = client.getRuntime();
  const capabilities = runtime.capabilities || {};
  const storageLabel = capabilities.storageLabel || "server JSON store (with optional MySQL backup)";

  const DEFAULT_EXAM_SECONDS_PER_QUESTION = 60;
  const EXAM_WARNING_THRESHOLD_SEC = 15;

  const state = {
    mode: "practice",
    topic: "all",
    questions: [],
    currentIndex: 0,
    score: 0,
    total: 0,
    selectedOptionIndex: null,
    isAnswered: false,
    isSubmitting: false,
    awaitingIdConfirmation: false,
    confirmIdentification: true,
    examSecondsPerQuestion: DEFAULT_EXAM_SECONDS_PER_QUESTION,
    missed: [],
    secondsElapsed: 0,
    remainingSeconds: 0,
    timerId: null,
    isAutoSubmitting: false,
    pastRuns: []
  };

  const appShell = document.getElementById("app-shell");
  const drawerToggleBtn = document.getElementById("drawer-toggle-btn");
  const drawerCloseBtn = document.getElementById("drawer-close-btn");
  const confirmIdToggle = document.getElementById("confirm-id-toggle");
  const examPaceSelect = document.getElementById("exam-pace-select");
  const topicSelect = document.getElementById("topic-select");

  const views = {
    hero: document.getElementById("hero-view"),
    stage: document.getElementById("stage-view"),
    summary: document.getElementById("summary-view"),
    history: document.getElementById("history-view")
  };

  const statMode = document.getElementById("stat-mode");
  const statProgress = document.getElementById("stat-progress");
  const statScore = document.getElementById("stat-score");
  const statTimer = document.getElementById("stat-timer");
  const timerBanner = document.getElementById("timer-banner");
  const timerBannerText = document.getElementById("timer-banner-text");

  const qTopic = document.getElementById("q-topic");
  const qType = document.getElementById("q-type");
  const qPrompt = document.getElementById("q-prompt");
  const optionsContainer = document.getElementById("options-container");
  const optionButtons = Array.from(optionsContainer.querySelectorAll(".option-card"));
  const identificationContainer = document.getElementById("identification-container");
  const identificationInput = document.getElementById("identification-input");
  const idRuleHint = document.getElementById("id-rule-hint");

  const confirmBanner = document.getElementById("confirm-banner");
  const confirmText = document.getElementById("confirm-text");
  const confirmYesBtn = document.getElementById("confirm-yes-btn");
  const confirmEditBtn = document.getElementById("confirm-edit-btn");

  const answerForm = document.getElementById("answer-form");
  const submitAnswerBtn = document.getElementById("submit-answer-btn");
  const feedbackDrawer = document.getElementById("feedback-drawer");
  const feedbackStatus = document.getElementById("feedback-status");
  const feedbackCorrectAnswer = document.getElementById("feedback-correct-answer");
  const feedbackRationale = document.getElementById("feedback-rationale");
  const nextQuestionBtn = document.getElementById("next-question-btn");

  const historyList = document.getElementById("history-list");
  const historyStatusNote = document.getElementById("history-status-note");
  const runtimeModeNotice = document.getElementById("runtime-mode-notice");
  const refreshHistoryBtn = document.getElementById("refresh-history-btn");
  const clearHistoryBtn = document.getElementById("clear-history-btn");
  const exportJsonBtn = document.getElementById("export-json-btn");
  const exportCsvBtn = document.getElementById("export-csv-btn");
  const viewHistoryBtn = document.getElementById("view-history-btn");

  if (runtimeModeNotice && capabilities.notice) {
    runtimeModeNotice.textContent = capabilities.notice;
    runtimeModeNotice.classList.remove("is-hidden");
  }
  if (historyStatusNote) {
    historyStatusNote.textContent = `Using ${storageLabel}.`;
  }

  function setDrawerOpen(isOpen) {
    appShell.classList.toggle("is-drawer-open", isOpen);
    drawerToggleBtn.setAttribute("aria-expanded", String(isOpen));
  }

  drawerToggleBtn.addEventListener("click", () => {
    setDrawerOpen(!appShell.classList.contains("is-drawer-open"));
  });

  drawerCloseBtn.addEventListener("click", () => setDrawerOpen(false));

  document.querySelectorAll("[data-nav]").forEach((btn) => {
    btn.addEventListener("click", () => {
      switchView(btn.dataset.nav);
    });
  });

  function switchView(viewName) {
    Object.entries(views).forEach(([key, el]) => {
      el.classList.toggle("is-hidden", key !== viewName);
    });
    document.querySelectorAll("[data-nav]").forEach((btn) => {
      btn.classList.toggle("is-active", btn.dataset.nav === viewName);
    });

    if (viewName === "history") {
      loadPastRuns();
    }
  }

  function applyPreferencesToUi(prefs) {
    if (!prefs || typeof prefs !== "object") return;

    if (typeof prefs.confirmIdentification !== "undefined") {
      state.confirmIdentification = Boolean(prefs.confirmIdentification);
      confirmIdToggle.checked = state.confirmIdentification;
    }

    if (typeof prefs.examSecondsPerQuestion !== "undefined") {
      const parsed = Number(prefs.examSecondsPerQuestion);
      if (Number.isFinite(parsed) && parsed >= 15) {
        state.examSecondsPerQuestion = parsed;
        examPaceSelect.value = String(parsed);
      }
    }
  }

  async function loadPreferences() {
    try {
      const data = await client.getPreferences();
      if (data && data.ok && data.preferences) {
        applyPreferencesToUi(data.preferences);
      }
    } catch {
      // Keep default preference controls if offline
    }
  }

  confirmIdToggle.addEventListener("change", async () => {
    const previousValue = state.confirmIdentification;
    const nextValue = confirmIdToggle.checked;
    state.confirmIdentification = nextValue;
    confirmIdToggle.disabled = true;

    try {
      const data = await client.savePreferences({
        confirmIdentification: nextValue
      });
      if (data.preferences) {
        applyPreferencesToUi(data.preferences);
      }
    } catch (error) {
      state.confirmIdentification = previousValue;
      confirmIdToggle.checked = previousValue;
      alert(`Could not save preference: ${error.message}`);
    } finally {
      confirmIdToggle.disabled = false;
    }
  });

  examPaceSelect.addEventListener("change", async () => {
    const previousValue = state.examSecondsPerQuestion;
    const nextValue = Number(examPaceSelect.value) || DEFAULT_EXAM_SECONDS_PER_QUESTION;
    state.examSecondsPerQuestion = nextValue;
    examPaceSelect.disabled = true;

    try {
      const data = await client.savePreferences({
        examSecondsPerQuestion: nextValue
      });
      if (data.preferences) {
        applyPreferencesToUi(data.preferences);
      }
    } catch (error) {
      state.examSecondsPerQuestion = previousValue;
      examPaceSelect.value = String(previousValue);
      alert(`Could not save Exam Sim pace: ${error.message}`);
    } finally {
      examPaceSelect.disabled = false;
    }
  });

  function formatTime(totalSeconds) {
    const safe = Math.max(0, Number(totalSeconds || 0));
    const mins = String(Math.floor(safe / 60)).padStart(2, "0");
    const secs = String(safe % 60).padStart(2, "0");
    return `${mins}:${secs}`;
  }

  function formatDateLabel(isoOrSqlDate) {
    if (!isoOrSqlDate) return "Recorded";
    const parsed = new Date(isoOrSqlDate);
    if (Number.isNaN(parsed.getTime())) return isoOrSqlDate;
    return parsed.toLocaleString([], {
      month: "short",
      day: "numeric",
      hour: "2-digit",
      minute: "2-digit"
    });
  }

  function resetTimerStyles() {
    statTimer.classList.remove("is-warning", "is-critical");
    timerBanner.classList.add("is-hidden");
    timerBanner.classList.remove("is-critical");
  }

  function updateExamTimerVisuals() {
    if (state.mode !== "exam") {
      statTimer.textContent = formatTime(state.secondsElapsed);
      resetTimerStyles();
      return;
    }

    statTimer.textContent = `Left ${formatTime(state.remainingSeconds)}`;

    if (state.remainingSeconds <= 5) {
      statTimer.classList.remove("is-warning");
      statTimer.classList.add("is-critical");
      timerBanner.classList.remove("is-hidden");
      timerBanner.classList.add("is-critical");
      timerBannerText.textContent = `Final seconds: ${state.remainingSeconds}s remaining before auto-submit!`;
    } else if (state.remainingSeconds <= EXAM_WARNING_THRESHOLD_SEC) {
      statTimer.classList.remove("is-critical");
      statTimer.classList.add("is-warning");
      timerBanner.classList.remove("is-hidden");
      timerBanner.classList.remove("is-critical");
      timerBannerText.textContent = `Time warning: ${state.remainingSeconds}s remaining in Exam Simulation.`;
    } else {
      resetTimerStyles();
    }
  }

  function startTimer(questionCount) {
    stopTimer();
    resetTimerStyles();
    state.secondsElapsed = 0;
    state.isAutoSubmitting = false;

    if (state.mode === "exam") {
      const perQuestion = Number(state.examSecondsPerQuestion) || DEFAULT_EXAM_SECONDS_PER_QUESTION;
      state.remainingSeconds = Math.max(15, questionCount * perQuestion);
      updateExamTimerVisuals();

      state.timerId = setInterval(() => {
        state.secondsElapsed += 1;
        state.remainingSeconds = Math.max(0, state.remainingSeconds - 1);
        updateExamTimerVisuals();

        if (state.remainingSeconds <= 0 && !state.isAutoSubmitting) {
          state.isAutoSubmitting = true;
          stopTimer();
          finishRun({ autoSubmitted: true });
        }
      }, 1000);
    } else {
      state.remainingSeconds = 0;
      statTimer.textContent = "00:00";

      state.timerId = setInterval(() => {
        state.secondsElapsed += 1;
        statTimer.textContent = formatTime(state.secondsElapsed);
      }, 1000);
    }
  }

  function stopTimer() {
    if (state.timerId) {
      clearInterval(state.timerId);
      state.timerId = null;
    }
  }

  document.querySelectorAll("[data-start-mode]").forEach((btn) => {
    btn.addEventListener("click", () => {
      startGame(btn.dataset.startMode);
    });
  });

  async function startGame(mode) {
    const selectedTopic = topicSelect.value;

    try {
      const data = await client.startRun({
        mode,
        topic: selectedTopic
      });

      if (!Array.isArray(data.questions) || data.questions.length === 0) {
        throw new Error("No questions returned for this run.");
      }

      if (data.preferences) {
        applyPreferencesToUi(data.preferences);
      }

      state.mode = data.mode || mode;
      state.topic = data.topic || selectedTopic;
      state.questions = data.questions;
      state.currentIndex = 0;
      state.score = Number(data.score || 0);
      state.total = Number(data.total || data.questions.length);
      state.missed = [];
      state.isSubmitting = false;

      const modeText = state.mode === "exam" ? "Exam Sim" : "Practice";
      statMode.textContent =
        state.topic === "missed" ? `Mode: ${modeText} (Missed)` : `Mode: ${modeText}`;
      updateTopStats();
      startTimer(state.total);
      switchView("stage");
      renderQuestion();
    } catch (error) {
      alert(`Unable to start run: ${error.message}`);
    }
  }

  function updateTopStats() {
    const total = state.total || state.questions.length;
    const current = total > 0 ? Math.min(state.currentIndex + 1, total) : 0;
    statProgress.textContent = `Item ${current} / ${total}`;
    statScore.textContent = `Score: ${state.score}`;
  }

  function renderQuestion() {
    const q = state.questions[state.currentIndex];
    if (!q) return;

    state.selectedOptionIndex = null;
    state.isAnswered = false;
    state.isSubmitting = false;
    state.awaitingIdConfirmation = false;

    qTopic.textContent = q.topic;
    qType.textContent = q.type === "mcq" ? "Multiple Choice" : "Identification";
    qPrompt.textContent = q.prompt;

    confirmBanner.classList.add("is-hidden");
    feedbackDrawer.classList.add("is-hidden");
    feedbackDrawer.classList.remove("is-wrong");
    submitAnswerBtn.classList.remove("is-hidden");
    submitAnswerBtn.disabled = false;

    if (q.type === "mcq") {
      optionsContainer.classList.remove("is-hidden");
      identificationContainer.classList.add("is-hidden");

      optionButtons.forEach((btn, idx) => {
        btn.classList.remove("is-selected", "is-correct", "is-incorrect");
        btn.disabled = false;
        btn.querySelector(".option-text").textContent = (q.options && q.options[idx]) || "";
      });
    } else {
      optionsContainer.classList.add("is-hidden");
      identificationContainer.classList.remove("is-hidden");
      identificationInput.value = "";
      identificationInput.disabled = false;
      idRuleHint.textContent = q.caseSensitive
        ? "Case-sensitive matching (check exact capitalization for acronyms)"
        : "Case-insensitive matching";
      identificationInput.focus();
    }

    updateTopStats();
  }

  function selectOption(index) {
    if (state.isAnswered || state.isSubmitting) return;
    state.selectedOptionIndex = index;
    optionButtons.forEach((btn, idx) => {
      btn.classList.toggle("is-selected", idx === index);
    });
  }

  optionButtons.forEach((btn) => {
    btn.addEventListener("click", () => {
      selectOption(Number(btn.dataset.index));
    });
  });

  answerForm.addEventListener("submit", (event) => {
    event.preventDefault();
    if (state.isAnswered || state.isSubmitting) return;

    const q = state.questions[state.currentIndex];
    if (!q) return;

    if (q.type === "mcq") {
      if (state.selectedOptionIndex === null) return;
      submitGradeRequest({
        questionId: q.id,
        selectedIndex: state.selectedOptionIndex
      });
    } else {
      const rawValue = identificationInput.value.trim();
      if (!rawValue) {
        identificationInput.focus();
        return;
      }

      if (state.confirmIdentification && !state.awaitingIdConfirmation) {
        state.awaitingIdConfirmation = true;
        confirmText.textContent = `Submit "${rawValue}" as your final answer?`;
        confirmBanner.classList.remove("is-hidden");
        confirmYesBtn.focus();
        return;
      }

      submitGradeRequest({
        questionId: q.id,
        answerText: rawValue
      });
    }
  });

  confirmYesBtn.addEventListener("click", () => {
    const q = state.questions[state.currentIndex];
    if (!q || state.isAnswered || state.isSubmitting) return;

    const rawValue = identificationInput.value.trim();
    if (!rawValue) {
      identificationInput.focus();
      return;
    }

    submitGradeRequest({
      questionId: q.id,
      answerText: rawValue
    });
  });

  confirmEditBtn.addEventListener("click", () => {
    state.awaitingIdConfirmation = false;
    confirmBanner.classList.add("is-hidden");
    identificationInput.focus();
  });

  async function submitGradeRequest(payload) {
    const q = state.questions[state.currentIndex];
    if (!q) return;

    state.isSubmitting = true;
    state.awaitingIdConfirmation = false;
    confirmBanner.classList.add("is-hidden");
    submitAnswerBtn.disabled = true;

    try {
      const result = await client.gradeAnswer(payload);

      state.isAnswered = true;
      state.score = Number(result.score ?? state.score);
      if (typeof result.total !== "undefined") {
        state.total = Number(result.total);
      }

      submitAnswerBtn.classList.add("is-hidden");

      const isCorrect = Boolean(result.isCorrect);
      const userAnswerLabel = result.userAnswer || "";
      const correctAnswerLabel = result.correctAnswer || "";

      if (q.type === "mcq") {
        optionButtons.forEach((btn, idx) => {
          btn.disabled = true;
          const optionText = btn.querySelector(".option-text").textContent;
          if (optionText === correctAnswerLabel) {
            btn.classList.add("is-correct");
          }
          if (idx === state.selectedOptionIndex && !isCorrect) {
            btn.classList.add("is-incorrect");
          }
        });
      } else {
        identificationInput.disabled = true;
      }

      if (isCorrect) {
        feedbackStatus.textContent = "✓ Correct!";
        feedbackDrawer.classList.remove("is-wrong");
      } else {
        feedbackStatus.textContent = "✕ Incorrect";
        feedbackDrawer.classList.add("is-wrong");
        state.missed.push({
          questionId: q.id,
          prompt: q.prompt,
          userAnswer: userAnswerLabel,
          correctAnswer: correctAnswerLabel
        });
      }

      feedbackCorrectAnswer.textContent = `Answer: ${correctAnswerLabel}`;
      feedbackRationale.textContent = result.rationale || "";
      feedbackDrawer.classList.remove("is-hidden");
      updateTopStats();
      nextQuestionBtn.focus();
    } catch (error) {
      alert(`Grading error: ${error.message}`);
      submitAnswerBtn.disabled = false;
    } finally {
      state.isSubmitting = false;
    }
  }

  nextQuestionBtn.addEventListener("click", () => {
    if (state.currentIndex + 1 < state.questions.length) {
      state.currentIndex += 1;
      renderQuestion();
    } else {
      finishRun({ autoSubmitted: false });
    }
  });

  async function finishRun(options = {}) {
    stopTimer();
    resetTimerStyles();

    const total = state.total || state.questions.length;
    const score = state.score;
    const pct = total > 0 ? Math.round((score / total) * 100) : 0;

    document.getElementById("sum-score").textContent = `${score} / ${total}`;
    document.getElementById("sum-accuracy").textContent = `${pct}%`;
    document.getElementById("sum-time").textContent = formatTime(state.secondsElapsed);

    const missedList = document.getElementById("missed-list");
    missedList.replaceChildren();

    if (state.missed.length === 0) {
      const cleanItem = document.createElement("li");
      cleanItem.textContent = "Zero missed items—clean sweep!";
      missedList.appendChild(cleanItem);
    } else {
      state.missed.forEach((item) => {
        const li = document.createElement("li");
        const promptStrong = document.createElement("strong");
        promptStrong.textContent = String(item.prompt ?? "");
        const userEm = document.createElement("em");
        userEm.textContent = String(item.userAnswer ?? "");
        const correctStrong = document.createElement("strong");
        correctStrong.textContent = String(item.correctAnswer ?? "");

        li.append(
          promptStrong,
          document.createElement("br"),
          document.createTextNode("Your answer: "),
          userEm,
          document.createTextNode(" • Correct: "),
          correctStrong
        );
        missedList.appendChild(li);
      });
    }

    switchView("summary");

    if (options.autoSubmitted) {
      alert("Time is up! Your Exam Simulation run was automatically submitted and saved.");
    }

    try {
      const response = await client.finishRun({
        mode: state.mode,
        topic: state.topic,
        score,
        total,
        secondsElapsed: state.secondsElapsed,
        missed: state.missed
      });

      if (Array.isArray(response.runs)) {
        state.pastRuns = response.runs;
        renderHistoryList(response.runs);
      }
    } catch {
      // Summary still displays cleanly even if logging fails
    }
  }

  function renderHistoryList(runs) {
    historyList.replaceChildren();

    if (!Array.isArray(runs) || runs.length === 0) {
      const emptyNote = document.createElement("p");
      emptyNote.className = "helper-note";
      emptyNote.textContent = "No completed runs saved yet.";
      historyList.appendChild(emptyNote);
      return;
    }

    runs.forEach((run) => {
      const total = Number(run.total || 0);
      const score = Number(run.score || 0);
      const pct = typeof run.accuracy === "number"
        ? run.accuracy
        : total > 0
          ? Math.round((score / total) * 100)
          : 0;
      const modeLabel = run.mode === "exam" ? "Exam Sim" : "Practice";
      const topicLabel =
        run.topic === "missed"
          ? "Missed Items Only"
          : run.topic && run.topic !== "all"
            ? run.topic
            : "All Topics";
      const timeLabel = formatTime(Number(run.secondsElapsed || 0));
      const dateLabel = formatDateLabel(run.recordedAt);
      const missedItems = Array.isArray(run.missed) ? run.missed : [];

      const card = document.createElement("article");
      card.className = "history-item";

      const head = document.createElement("div");
      head.className = "history-item-head";
      const scoreTitle = document.createElement("strong");
      scoreTitle.textContent = `${modeLabel} • ${score} / ${total} (${pct}%)`;
      const topicBadge = document.createElement("span");
      topicBadge.className = "badge badge-topic";
      topicBadge.textContent = String(topicLabel);
      head.append(scoreTitle, topicBadge);

      const meta = document.createElement("div");
      meta.className = "history-meta";
      meta.textContent = `Time: ${timeLabel} • ${dateLabel}`;

      card.append(head, meta);

      if (missedItems.length > 0) {
        const details = document.createElement("details");
        details.className = "history-missed-details";
        const summary = document.createElement("summary");
        summary.textContent = `Missed Items (${missedItems.length})`;
        const ul = document.createElement("ul");

        missedItems.forEach((m) => {
          const li = document.createElement("li");
          const promptStrong = document.createElement("strong");
          promptStrong.textContent = String(m.prompt ?? "");
          const userEm = document.createElement("em");
          userEm.textContent = String(m.userAnswer ?? "");
          const correctStrong = document.createElement("strong");
          correctStrong.textContent = String(m.correctAnswer ?? "");

          li.append(
            promptStrong,
            document.createTextNode(" — Your answer: "),
            userEm,
            document.createTextNode(" | Correct: "),
            correctStrong
          );
          ul.appendChild(li);
        });

        details.append(summary, ul);
        card.appendChild(details);
      }

      historyList.appendChild(card);
    });
  }

  async function loadPastRuns() {
    historyStatusNote.textContent = "Loading saved runs...";
    try {
      const data = await client.getPastRuns();
      state.pastRuns = Array.isArray(data.runs) ? data.runs : [];
      renderHistoryList(state.pastRuns);
      historyStatusNote.textContent = `Showing runs stored in ${storageLabel}.`;
    } catch (error) {
      historyStatusNote.textContent = `Could not load history: ${error.message}`;
    }
  }

  clearHistoryBtn.addEventListener("click", async () => {
    if (state.pastRuns.length === 0) {
      historyStatusNote.textContent = "Past runs history is already empty.";
      return;
    }

    const confirmed = window.confirm(
      `Clear all saved past runs from ${storageLabel}? This cannot be undone.`
    );
    if (!confirmed) return;

    clearHistoryBtn.disabled = true;
    historyStatusNote.textContent = "Clearing run history...";

    try {
      const data = await client.clearPastRuns();
      state.pastRuns = Array.isArray(data.runs) ? data.runs : [];
      renderHistoryList(state.pastRuns);
      historyStatusNote.textContent = "Past runs history cleared.";
    } catch (error) {
      historyStatusNote.textContent = `Could not clear history: ${error.message}`;
    } finally {
      clearHistoryBtn.disabled = false;
    }
  });

  function triggerDownload(filename, mimeType, content) {
    const blob = new Blob([content], { type: mimeType });
    const url = URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
  }

  function escapeCsvCell(value) {
    const str = String(value ?? "");
    return `"${str.replace(/"/g, '""')}"`;
  }

  exportJsonBtn.addEventListener("click", () => {
    const payload = JSON.stringify(state.pastRuns, null, 2);
    triggerDownload("sp301-past-runs.json", "application/json;charset=utf-8", payload);
  });

  exportCsvBtn.addEventListener("click", () => {
    const headers = [
      "recordedAt",
      "mode",
      "topic",
      "score",
      "total",
      "accuracyPct",
      "secondsElapsed",
      "missedCount"
    ];

    const rows = state.pastRuns.map((run) => {
      const total = Number(run.total || 0);
      const score = Number(run.score || 0);
      const pct = typeof run.accuracy === "number"
        ? run.accuracy
        : total > 0
          ? Math.round((score / total) * 100)
          : 0;
      const missedCount = Array.isArray(run.missed) ? run.missed.length : 0;

      return [
        escapeCsvCell(run.recordedAt || ""),
        escapeCsvCell(run.mode || "practice"),
        escapeCsvCell(run.topic || "all"),
        escapeCsvCell(score),
        escapeCsvCell(total),
        escapeCsvCell(pct),
        escapeCsvCell(Number(run.secondsElapsed || 0)),
        escapeCsvCell(missedCount)
      ].join(",");
    });

    const csvText = [headers.join(","), ...rows].join("\n");
    triggerDownload("sp301-past-runs.csv", "text/csv;charset=utf-8", csvText);
  });

  refreshHistoryBtn.addEventListener("click", loadPastRuns);

  viewHistoryBtn.addEventListener("click", () => {
    switchView("history");
  });

  document.getElementById("replay-btn").addEventListener("click", () => {
    startGame(state.mode);
  });

  document.getElementById("back-hero-btn").addEventListener("click", () => {
    stopTimer();
    resetTimerStyles();
    switchView("hero");
  });

  const KEY_TO_INDEX = {
    "1": 0,
    q: 0,
    "2": 1,
    w: 1,
    "3": 2,
    e: 2,
    "4": 3,
    r: 3
  };

  document.addEventListener("keydown", (event) => {
    if (views.stage.classList.contains("is-hidden")) return;

    const q = state.questions[state.currentIndex];
    if (!q) return;

    if (document.activeElement === identificationInput) return;

    if (q.type === "mcq" && !state.isAnswered && !state.isSubmitting) {
      const key = event.key.toLowerCase();
      if (Object.prototype.hasOwnProperty.call(KEY_TO_INDEX, key)) {
        event.preventDefault();
        selectOption(KEY_TO_INDEX[key]);
      } else if (event.key === "Enter" && state.selectedOptionIndex !== null) {
        event.preventDefault();
        submitGradeRequest({
          questionId: q.id,
          selectedIndex: state.selectedOptionIndex
        });
      }
    }
  });

  loadPreferences();
});