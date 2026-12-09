document.addEventListener("DOMContentLoaded", () => {
  // Starter sample items so you can test the UI immediately in XAMPP
  // before we wire up the full 50-item PHP bank in api/start.php & api/grade.php
  const SAMPLE_QUESTIONS = [
    {
      id: 1,
      topic: "Professional Ethics",
      type: "mcq",
      prompt:
        "A lead systems architect independently selects a fault-tolerant storage design for a client's financial ledger while withholding sensitive client details from casual conversation with colleagues. How do these two actions map onto the two senses of 'discretion' in professional ethics?",
      options: [
        "Autonomous choice paired with confidential conduct",
        "Strict regulatory compliance paired with public disclosure",
        "Managerial delegation paired with algorithmic transparency",
        "Employer loyalty paired with open-source licensing"
      ],
      answerIndex: 0,
      rationale:
        "Discretion in professional ethics carries two meanings: exercising independent, sound professional judgment in technical choices and maintaining confidentiality regarding sensitive client information."
    },
    {
      id: 2,
      topic: "The Future of Globalization",
      type: "identification",
      prompt:
        "Identify the Philippine statute (abbreviated law number) breached when a personal information controller collects excessive biometric data for a simple raffle and retains it indefinitely without a stated purpose.",
      answer: "RA 10173",
      caseSensitive: true,
      rationale:
        "Republic Act No. 10173 (Data Privacy Act of 2012) requires transparency, legitimate purpose, and proportionality—forbidding excessive collection and indefinite retention."
    },
    {
      id: 3,
      topic: "The Future of Globalization",
      type: "identification",
      prompt:
        "Identify the information disorder category where genuine, unedited private information (such as a home address or medical record) is leaked specifically to inflict harm or harassment.",
      answer: "Malinformation",
      caseSensitive: false,
      rationale:
        "Malinformation involves sharing genuine information with the intent to cause harm, distinguishing it from misinformation (unintentional falsehood) and disinformation (deliberate fabrication)."
    }
  ];

  // App State
  const state = {
    mode: "practice",
    questions: [],
    currentIndex: 0,
    score: 0,
    selectedOptionIndex: null,
    isAnswered: false,
    awaitingIdConfirmation: false,
    confirmIdentification: true,
    missed: [],
    secondsElapsed: 0,
    timerId: null
  };

  // DOM References
  const appShell = document.getElementById("app-shell");
  const drawerToggleBtn = document.getElementById("drawer-toggle-btn");
  const drawerCloseBtn = document.getElementById("drawer-close-btn");
  const confirmIdToggle = document.getElementById("confirm-id-toggle");
  const topicSelect = document.getElementById("topic-select");

  const views = {
    hero: document.getElementById("hero-view"),
    stage: document.getElementById("stage-view"),
    summary: document.getElementById("summary-view")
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

  // Push Drawer Toggle
  function setDrawerOpen(isOpen) {
    appShell.classList.toggle("is-drawer-open", isOpen);
    drawerToggleBtn.setAttribute("aria-expanded", String(isOpen));
  }

  drawerToggleBtn.addEventListener("click", () => {
    setDrawerOpen(!appShell.classList.contains("is-drawer-open"));
  });

  drawerCloseBtn.addEventListener("click", () => setDrawerOpen(false));

  // Sidebar View Navigation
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
  }

  // Preferences Toggle
  confirmIdToggle.addEventListener("change", () => {
    state.confirmIdentification = confirmIdToggle.checked;
    // Hook for api/preferences.php
  });

  // Timer Helpers
  function formatTime(totalSeconds) {
    const mins = String(Math.floor(totalSeconds / 60)).padStart(2, "0");
    const secs = String(totalSeconds % 60).padStart(2, "0");
    return `${mins}:${secs}`;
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

  // Start Game Run
  document.querySelectorAll("[data-start-mode]").forEach((btn) => {
    btn.addEventListener("click", () => {
      startGame(btn.dataset.startMode);
    });
  });

  function startGame(mode) {
    const selectedTopic = topicSelect.value;
    const filtered =
      selectedTopic === "all"
        ? [...SAMPLE_QUESTIONS]
        : SAMPLE_QUESTIONS.filter((q) => q.topic === selectedTopic);

    state.mode = mode;
    state.questions = filtered;
    state.currentIndex = 0;
    state.score = 0;
    state.missed = [];

    statMode.textContent = `Mode: ${mode === "exam" ? "Exam Sim" : "Practice"}`;
    updateTopStats();
    startTimer();
    switchView("stage");
    renderQuestion();
  }

  function updateTopStats() {
    const total = state.questions.length;
    const current = total > 0 ? Math.min(state.currentIndex + 1, total) : 0;
    statProgress.textContent = `Item ${current} / ${total}`;
    statScore.textContent = `Score: ${state.score}`;
  }

  // Render Current Question
  function renderQuestion() {
    const q = state.questions[state.currentIndex];
    if (!q) return;

    state.selectedOptionIndex = null;
    state.isAnswered = false;
    state.awaitingIdConfirmation = false;

    qTopic.textContent = q.topic;
    qType.textContent = q.type === "mcq" ? "Multiple Choice" : "Identification";
    qPrompt.textContent = q.prompt;

    confirmBanner.classList.add("is-hidden");
    feedbackDrawer.classList.add("is-hidden");
    feedbackDrawer.classList.remove("is-wrong");
    submitAnswerBtn.classList.remove("is-hidden");

    if (q.type === "mcq") {
      optionsContainer.classList.remove("is-hidden");
      identificationContainer.classList.add("is-hidden");

      optionButtons.forEach((btn, idx) => {
        btn.classList.remove("is-selected", "is-correct", "is-incorrect");
        btn.disabled = false;
        btn.querySelector(".option-text").textContent = q.options[idx] || "";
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

  // Select Option Card
  function selectOption(index) {
    if (state.isAnswered) return;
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

  // Normalize Identification Text
  function normalizeText(value, caseSensitive) {
    const cleaned = value.trim().replace(/\s+/g, " ");
    return caseSensitive ? cleaned : cleaned.toLowerCase();
  }

  // Form Submission
  answerForm.addEventListener("submit", (event) => {
    event.preventDefault();
    if (state.isAnswered) return;

    const q = state.questions[state.currentIndex];
    if (!q) return;

    if (q.type === "mcq") {
      if (state.selectedOptionIndex === null) return;
      gradeCurrentQuestion();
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

      gradeCurrentQuestion();
    }
  });

  confirmYesBtn.addEventListener("click", () => {
    if (!state.isAnswered) {
      gradeCurrentQuestion();
    }
  });

  confirmEditBtn.addEventListener("click", () => {
    state.awaitingIdConfirmation = false;
    confirmBanner.classList.add("is-hidden");
    identificationInput.focus();
  });

  function gradeCurrentQuestion() {
    const q = state.questions[state.currentIndex];
    state.isAnswered = true;
    state.awaitingIdConfirmation = false;
    confirmBanner.classList.add("is-hidden");
    submitAnswerBtn.classList.add("is-hidden");

    let isCorrect = false;
    let userAnswerLabel = "";
    let correctAnswerLabel = "";

    if (q.type === "mcq") {
      isCorrect = state.selectedOptionIndex === q.answerIndex;
      userAnswerLabel = q.options[state.selectedOptionIndex];
      correctAnswerLabel = q.options[q.answerIndex];

      optionButtons.forEach((btn, idx) => {
        btn.disabled = true;
        if (idx === q.answerIndex) btn.classList.add("is-correct");
        if (idx === state.selectedOptionIndex && !isCorrect) {
          btn.classList.add("is-incorrect");
        }
      });
    } else {
      const userRaw = identificationInput.value;
      identificationInput.disabled = true;
      userAnswerLabel = userRaw.trim();
      correctAnswerLabel = q.answer;
      isCorrect =
        normalizeText(userRaw, q.caseSensitive) ===
        normalizeText(q.answer, q.caseSensitive);
    }

    if (isCorrect) {
      state.score += 1;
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
    feedbackRationale.textContent = q.rationale;
    feedbackDrawer.classList.remove("is-hidden");
    updateTopStats();
    nextQuestionBtn.focus();
  }

  // Next Question / Finish
  nextQuestionBtn.addEventListener("click", () => {
    if (state.currentIndex + 1 < state.questions.length) {
      state.currentIndex += 1;
      renderQuestion();
    } else {
      finishRun();
    }
  });

  function finishRun() {
    stopTimer();
    const total = state.questions.length;
    const pct = total > 0 ? Math.round((state.score / total) * 100) : 0;

    document.getElementById("sum-score").textContent = `${state.score} / ${total}`;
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
  }

  document.getElementById("replay-btn").addEventListener("click", () => {
    startGame(state.mode);
  });

  document.getElementById("back-hero-btn").addEventListener("click", () => {
    stopTimer();
    switchView("hero");
  });

  // Ergonomic Keyboard Shortcuts: 1-4 or Q, W, E, R -> A, B, C, D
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

    // Ignore option shortcuts while typing in the identification input
    if (document.activeElement === identificationInput) return;

    if (q.type === "mcq" && !state.isAnswered) {
      const key = event.key.toLowerCase();
      if (Object.prototype.hasOwnProperty.call(KEY_TO_INDEX, key)) {
        event.preventDefault();
        selectOption(KEY_TO_INDEX[key]);
      } else if (event.key === "Enter" && state.selectedOptionIndex !== null) {
        event.preventDefault();
        gradeCurrentQuestion();
      }
    }
  });
});