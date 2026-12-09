document.addEventListener("DOMContentLoaded", () => {
  const API = {
    start: "api/start.php",
    grade: "api/grade.php",
    preferences: "api/preferences.php",
    finish: "api/finish.php"
  };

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
    missed: [],
    secondsElapsed: 0,
    timerId: null
  };

  const appShell = document.getElementById("app-shell");
  const drawerToggleBtn = document.getElementById("drawer-toggle-btn");
  const drawerCloseBtn = document.getElementById("drawer-close-btn");
  const confirmIdToggle = document.getElementById("confirm-id-toggle");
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
  const refreshHistoryBtn = document.getElementById("refresh-history-btn");
  const viewHistoryBtn = document.getElementById("view-history-btn");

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

  async function postJson(url, payload) {
    const response = await fetch(url, {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        Accept: "application/json"
      },
      body: JSON.stringify(payload)
    });

    const data = await response.json().catch(() => null);
    if (!response.ok || !data || data.ok === false) {
      const message = data && data.error ? data.error : `Request failed (${response.status})`;
      throw new Error(message);
    }
    return data;
  }

  async function loadPreferences() {
    try {
      const response = await fetch(API.preferences, {
        method: "GET",
        headers: { Accept: "application/json" }
      });
      const data = await response.json().catch(() => null);
      if (response.ok && data && data.ok && data.preferences) {
        const enabled = Boolean(data.preferences.confirmIdentification);
        state.confirmIdentification = enabled;
        confirmIdToggle.checked = enabled;
      }
    } catch {
      // Keep default toggle state if offline or before first API hit
    }
  }

  confirmIdToggle.addEventListener("change", async () => {
    const previousValue = state.confirmIdentification;
    const nextValue = confirmIdToggle.checked;
    state.confirmIdentification = nextValue;
    confirmIdToggle.disabled = true;

    try {
      const data = await postJson(API.preferences, {
        confirmIdentification: nextValue
      });
      if (data.preferences && typeof data.preferences.confirmIdentification !== "undefined") {
        state.confirmIdentification = Boolean(data.preferences.confirmIdentification);
        confirmIdToggle.checked = state.confirmIdentification;
      }
    } catch (error) {
      state.confirmIdentification = previousValue;
      confirmIdToggle.checked = previousValue;
      alert(`Could not save preference: ${error.message}`);
    } finally {
      confirmIdToggle.disabled = false;
    }
  });

  function formatTime(totalSeconds) {
    const mins = String(Math.floor(totalSeconds / 60)).padStart(2, "0");
    const secs = String(totalSeconds % 60).padStart(2, "0");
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

  function startTimer() {
    stopTimer();
    state.secondsElapsed = 0;
    statTimer.textContent = "00:00";
    state.timerId = setInterval(() => {
      state.secondsElapsed += 1;
      statTimer.textContent = formatTime(state.secondsElapsed);
    }, 1000);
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
      const data = await postJson(API.start, {
        mode,
        topic: selectedTopic
      });

      if (!Array.isArray(data.questions) || data.questions.length === 0) {
        throw new Error("No questions returned for this run.");
      }

      if (data.preferences && typeof data.preferences.confirmIdentification !== "undefined") {
        state.confirmIdentification = Boolean(data.preferences.confirmIdentification);
        confirmIdToggle.checked = state.confirmIdentification;
      }

      state.mode = data.mode || mode;
      state.topic = data.topic || selectedTopic;
      state.questions = data.questions;
      state.currentIndex = 0;
      state.score = Number(data.score || 0);
      state.total = Number(data.total || data.questions.length);
      state.missed = [];
      state.isSubmitting = false;

      statMode.textContent = `Mode: ${state.mode === "exam" ? "Exam Sim" : "Practice"}`;
      updateTopStats();
      startTimer();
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
      const result = await postJson(API.grade, payload);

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
      finishRun();
    }
  });

  async function finishRun() {
    stopTimer();
    const total = state.total || state.questions.length;
    const score = state.score;
    const pct = total > 0 ? Math.round((score / total) * 100) : 0;

    document.getElementById("sum-score").textContent = `${score} / ${total}`;
    document.getElementById("sum-accuracy").textContent = `${pct}%`;
    document.getElementById("sum-time").textContent = formatTime(state.secondsElapsed);

    const missedList = document.getElementById("missed-list");
    missedList.innerHTML = "";

    if (state.missed.length === 0) {
      missedList.innerHTML = "<li>Zero missed items—clean sweep!</li>";
    } else {
      state.missed.forEach((item) => {
        const li = document.createElement("li");
        li.innerHTML = `<strong>${item.prompt}</strong><br />Your answer: <em>${item.userAnswer}</em> • Correct: <strong>${item.correctAnswer}</strong>`;
        missedList.appendChild(li);
      });
    }

    switchView("summary");

    try {
      const response = await postJson(API.finish, {
        mode: state.mode,
        topic: state.topic,
        score,
        total,
        secondsElapsed: state.secondsElapsed,
        missed: state.missed
      });

      if (Array.isArray(response.runs)) {
        renderHistoryList(response.runs);
      }
    } catch {
      // Summary still displays cleanly even if logging fails
    }
  }

  function renderHistoryList(runs) {
    historyList.innerHTML = "";

    if (!Array.isArray(runs) || runs.length === 0) {
      historyList.innerHTML = '<p class="helper-note">No completed runs saved yet.</p>';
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
      const topicLabel = run.topic && run.topic !== "all" ? run.topic : "All Topics";
      const timeLabel = formatTime(Number(run.secondsElapsed || 0));
      const dateLabel = formatDateLabel(run.recordedAt);
      const missedItems = Array.isArray(run.missed) ? run.missed : [];

      const card = document.createElement("article");
      card.className = "history-item";

      const missedHtml =
        missedItems.length > 0
          ? `<details class="history-missed-details">
               <summary>Missed Items (${missedItems.length})</summary>
               <ul>
                 ${missedItems
                   .map(
                     (m) =>
                       `<li><strong>${m.prompt}</strong> — Your answer: <em>${m.userAnswer}</em> | Correct: <strong>${m.correctAnswer}</strong></li>`
                   )
                   .join("")}
               </ul>
             </details>`
          : "";

      card.innerHTML = `
        <div class="history-item-head">
          <strong>${modeLabel} • ${score} / ${total} (${pct}%)</strong>
          <span class="badge badge-topic">${topicLabel}</span>
        </div>
        <div class="history-meta">Time: ${timeLabel} • ${dateLabel}</div>
        ${missedHtml}
      `;

      historyList.appendChild(card);
    });
  }

  async function loadPastRuns() {
    historyStatusNote.textContent = "Loading saved runs...";
    try {
      const response = await fetch(API.finish, {
        method: "GET",
        headers: { Accept: "application/json" }
      });
      const data = await response.json().catch(() => null);
      if (!response.ok || !data || data.ok === false) {
        throw new Error((data && data.error) || "Could not load past runs.");
      }

      renderHistoryList(data.runs || []);
      historyStatusNote.textContent = "Showing runs stored in JSON primary store with MySQL backup.";
    } catch (error) {
      historyStatusNote.textContent = `Could not load history: ${error.message}`;
    }
  }

  refreshHistoryBtn.addEventListener("click", loadPastRuns);

  viewHistoryBtn.addEventListener("click", () => {
    switchView("history");
  });

  document.getElementById("replay-btn").addEventListener("click", () => {
    startGame(state.mode);
  });

  document.getElementById("back-hero-btn").addEventListener("click", () => {
    stopTimer();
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