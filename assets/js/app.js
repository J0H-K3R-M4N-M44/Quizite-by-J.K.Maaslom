document.addEventListener("DOMContentLoaded", () => {
  const client = window.QuiziteClient;
  const runtime = client.getRuntime();
  const capabilities = runtime.capabilities || {};
  const storageLabel = capabilities.storageLabel || "SQLite v1 local store";
  const authoringSupported = capabilities.authoringSupported !== false;

  const DEFAULT_EXAM_SECONDS_PER_QUESTION = 60;
  const EXAM_WARNING_THRESHOLD_SEC = 15;
  const LETTERS = ["A", "B", "C", "D", "E", "F"];
  const SHORTCUT_HINTS = ["1 / Q", "2 / W", "3 / E", "4 / R"];

  const state = {
    attemptId: null,
    mode: "practice",
    bankId: "sp301",
    topic: "all",
    type: "all",
    quickReview: false,
    questions: [],
    currentIndex: 0,
    score: 0,
    total: 0,
    answeredCount: 0,
    selectedOptionIndex: null,
    selectedChoiceId: null,
    isSubmitting: false,
    awaitingIdConfirmation: false,
    confirmIdentification: true,
    examSecondsPerQuestion: DEFAULT_EXAM_SECONDS_PER_QUESTION,
    secondsElapsed: 0,
    remainingSeconds: 0,
    timerId: null,
    isAutoSubmitting: false,
    pastRuns: [],
    pendingStartRequest: null,
    // Library & Editor state
    banks: [],
    subjects: [],
    selectedBankId: null,
    bankQuestions: [],
    editingQuestionUid: "",
    editorChoices: ["", "", "", ""],
    editorCorrectIndex: 0,
    lastFocusedBeforeModal: null
  };

  // Shell & Sidebar
  const appShell = document.getElementById("app-shell");
  const drawerToggleBtn = document.getElementById("drawer-toggle-btn");
  const drawerCloseBtn = document.getElementById("drawer-close-btn");
  const confirmIdToggle = document.getElementById("confirm-id-toggle");
  const examPaceSelect = document.getElementById("exam-pace-select");
  const topicSelect = document.getElementById("topic-select");

  const views = {
    hero: document.getElementById("hero-view"),
    library: document.getElementById("library-view"),
    stage: document.getElementById("stage-view"),
    summary: document.getElementById("summary-view"),
    history: document.getElementById("history-view")
  };

  // Top bar stats
  const statMode = document.getElementById("stat-mode");
  const statProgress = document.getElementById("stat-progress");
  const statScore = document.getElementById("stat-score");
  const statTimer = document.getElementById("stat-timer");
  const timerBanner = document.getElementById("timer-banner");
  const timerBannerText = document.getElementById("timer-banner-text");

  // Setup & Hero
  const runtimeModeNotice = document.getElementById("runtime-mode-notice");
  const resumeActiveBanner = document.getElementById("resume-active-banner");
  const resumeActiveDetails = document.getElementById("resume-active-details");
  const resumeActiveBtn = document.getElementById("resume-active-btn");
  const setupBankSelect = document.getElementById("setup-bank-select");
  const setupTypeSelect = document.getElementById("setup-type-select");
  const setupCountSelect = document.getElementById("setup-count-select");
  const setupEligiblePill = document.getElementById("setup-eligible-pill");
  const quickReviewBtn = document.getElementById("quick-review-btn");
  const openLibraryFromHeroBtn = document.getElementById("open-library-from-hero-btn");
  const setupAlertBanner = document.getElementById("setup-alert-banner");
  const setupAlertText = document.getElementById("setup-alert-text");
  const setupUseAvailableBtn = document.getElementById("setup-use-available-btn");
  const setupResetFiltersBtn = document.getElementById("setup-reset-filters-btn");

  // Library & Question Editor
  const toggleNewBankBtn = document.getElementById("toggle-new-bank-btn");
  const refreshLibraryBtn = document.getElementById("refresh-library-btn");
  const libraryStatusNote = document.getElementById("library-status-note");
  const newBankForm = document.getElementById("new-bank-form");
  const newBankTitle = document.getElementById("new-bank-title");
  const newBankSubject = document.getElementById("new-bank-subject");
  const newBankDesc = document.getElementById("new-bank-desc");
  const errBankTitle = document.getElementById("err-bank-title");
  const errBankSubject = document.getElementById("err-bank-subject");
  const cancelNewBankBtn = document.getElementById("cancel-new-bank-btn");

  const bankListPanel = document.getElementById("bank-list-panel");
  const librarySubjectFilter = document.getElementById("library-subject-filter");
  const librarySearchInput = document.getElementById("library-search-input");
  const bankListEl = document.getElementById("bank-list");

  const bankDetailPanel = document.getElementById("bank-detail-panel");
  const backToBanksBtn = document.getElementById("back-to-banks-btn");
  const detailBankTitle = document.getElementById("detail-bank-title");
  const detailBankMeta = document.getElementById("detail-bank-meta");
  const addQuestionBtn = document.getElementById("add-question-btn");
  const studyThisBankBtn = document.getElementById("study-this-bank-btn");
  const detailStatusFilter = document.getElementById("detail-status-filter");
  const detailTypeFilter = document.getElementById("detail-type-filter");
  const bankQuestionListEl = document.getElementById("bank-question-list");

  const questionEditorForm = document.getElementById("question-editor-form");
  const editorHeading = document.getElementById("editor-heading");
  const editorRevisionBadge = document.getElementById("editor-revision-badge");
  const editorErrorSummary = document.getElementById("editor-error-summary");
  const editorTypeSelect = document.getElementById("editor-type-select");
  const editorTopicInput = document.getElementById("editor-topic-input");
  const editorPromptInput = document.getElementById("editor-prompt-input");
  const editorMcqSection = document.getElementById("editor-mcq-section");
  const editorChoicesList = document.getElementById("editor-choices-list");
  const editorAddChoiceBtn = document.getElementById("editor-add-choice-btn");
  const editorIdSection = document.getElementById("editor-id-section");
  const editorIdAnswer = document.getElementById("editor-id-answer");
  const editorIdAliases = document.getElementById("editor-id-aliases");
  const editorIdCaseSensitive = document.getElementById("editor-id-case-sensitive");
  const editorRationaleInput = document.getElementById("editor-rationale-input");
  const editorSaveDraftBtn = document.getElementById("editor-save-draft-btn");
  const editorPreviewBtn = document.getElementById("editor-preview-btn");
  const editorCancelBtn = document.getElementById("editor-cancel-btn");
  const fieldErrorEls = {
    prompt: document.getElementById("err-prompt"),
    options: document.getElementById("err-options"),
    correctChoice: document.getElementById("err-correctChoice"),
    answer: document.getElementById("err-answer")
  };

  // Active Stage
  const itemNavigator = document.getElementById("item-navigator");
  const qTopic = document.getElementById("q-topic");
  const qType = document.getElementById("q-type");
  const qLockedBadge = document.getElementById("q-locked-badge");
  const qPrompt = document.getElementById("q-prompt");
  const optionsContainer = document.getElementById("options-container");
  const identificationContainer = document.getElementById("identification-container");
  const identificationInput = document.getElementById("identification-input");
  const idRuleHint = document.getElementById("id-rule-hint");
  const confirmBanner = document.getElementById("confirm-banner");
  const confirmText = document.getElementById("confirm-text");
  const confirmYesBtn = document.getElementById("confirm-yes-btn");
  const confirmEditBtn = document.getElementById("confirm-edit-btn");
  const answerForm = document.getElementById("answer-form");
  const submitAnswerBtn = document.getElementById("submit-answer-btn");
  const skipQuestionBtn = document.getElementById("skip-question-btn");
  const finishEarlyBtn = document.getElementById("finish-early-btn");
  const feedbackDrawer = document.getElementById("feedback-drawer");
  const feedbackStatus = document.getElementById("feedback-status");
  const feedbackCorrectAnswer = document.getElementById("feedback-correct-answer");
  const feedbackRationale = document.getElementById("feedback-rationale");
  const nextQuestionBtn = document.getElementById("next-question-btn");

  // History
  const historyList = document.getElementById("history-list");
  const historyStatusNote = document.getElementById("history-status-note");
  const refreshHistoryBtn = document.getElementById("refresh-history-btn");
  const clearHistoryBtn = document.getElementById("clear-history-btn");
  const exportJsonBtn = document.getElementById("export-json-btn");
  const exportCsvBtn = document.getElementById("export-csv-btn");
  const viewHistoryBtn = document.getElementById("view-history-btn");

  // Modals
  const previewModal = document.getElementById("preview-modal");
  const previewCloseBtn = document.getElementById("preview-close-btn");
  const previewDoneBtn = document.getElementById("preview-done-btn");
  const previewTopic = document.getElementById("preview-topic");
  const previewType = document.getElementById("preview-type");
  const previewPrompt = document.getElementById("preview-prompt");
  const previewBody = document.getElementById("preview-body");
  const previewRationale = document.getElementById("preview-rationale");

  const finishModal = document.getElementById("finish-modal");
  const finishModalMessage = document.getElementById("finish-modal-message");
  const finishCancelBtn = document.getElementById("finish-cancel-btn");
  const finishConfirmBtn = document.getElementById("finish-confirm-btn");

  // Init runtime notices
  if (runtimeModeNotice && capabilities.notice) {
    runtimeModeNotice.textContent = capabilities.notice;
    runtimeModeNotice.classList.remove("is-hidden");
  }
  if (historyStatusNote) {
    historyStatusNote.textContent = `Using ${storageLabel}.`;
  }
  if (!authoringSupported) {
    toggleNewBankBtn.disabled = true;
    addQuestionBtn.disabled = true;
  }

  function isTypingElement(el) {
    if (!el) return false;
    const tag = el.tagName;
    return tag === "INPUT" || tag === "TEXTAREA" || tag === "SELECT" || el.isContentEditable;
  }

  function isAnyModalOpen() {
    return !previewModal.classList.contains("is-hidden") || !finishModal.classList.contains("is-hidden");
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
      if (window.innerWidth <= 640) setDrawerOpen(false);
    });
  });

  openLibraryFromHeroBtn.addEventListener("click", () => switchView("library"));

  function switchView(viewName) {
    Object.entries(views).forEach(([key, el]) => {
      if (el) el.classList.toggle("is-hidden", key !== viewName);
    });
    document.querySelectorAll("[data-nav]").forEach((btn) => {
      btn.classList.toggle("is-active", btn.dataset.nav === viewName);
    });

    if (viewName === "history") {
      loadPastRuns();
    } else if (viewName === "library") {
      loadLibraryBanks();
    } else if (viewName === "hero") {
      refreshEligibilityCount();
    }

    const activePanel = views[viewName];
    const heading = activePanel ? activePanel.querySelector("h2[tabindex='-1']") : null;
    if (heading) heading.focus();
  }

  // ---------------------------------------------------------------------------
  // Preferences
  // ---------------------------------------------------------------------------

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
      // Keep defaults
    }
  }

  confirmIdToggle.addEventListener("change", async () => {
    const prev = state.confirmIdentification;
    const next = confirmIdToggle.checked;
    state.confirmIdentification = next;
    confirmIdToggle.disabled = true;
    try {
      const data = await client.savePreferences({ confirmIdentification: next });
      if (data.preferences) applyPreferencesToUi(data.preferences);
    } catch (err) {
      state.confirmIdentification = prev;
      confirmIdToggle.checked = prev;
      alert(`Could not save preference: ${err.message}`);
    } finally {
      confirmIdToggle.disabled = false;
    }
  });

  examPaceSelect.addEventListener("change", async () => {
    const prev = state.examSecondsPerQuestion;
    const next = Number(examPaceSelect.value) || DEFAULT_EXAM_SECONDS_PER_QUESTION;
    state.examSecondsPerQuestion = next;
    examPaceSelect.disabled = true;
    try {
      const data = await client.savePreferences({ examSecondsPerQuestion: next });
      if (data.preferences) applyPreferencesToUi(data.preferences);
    } catch (err) {
      state.examSecondsPerQuestion = prev;
      examPaceSelect.value = String(prev);
      alert(`Could not save Exam Sim pace: ${err.message}`);
    } finally {
      examPaceSelect.disabled = false;
    }
  });

  // ---------------------------------------------------------------------------
  // Study Setup & Eligibility (B08 / S07)
  // ---------------------------------------------------------------------------

  function clearSetupAlert() {
    setupAlertBanner.classList.add("is-hidden");
    setupUseAvailableBtn.classList.add("is-hidden");
    state.pendingStartRequest = null;
  }

  function populateSetupBankAndTopics() {
    const currentBank = setupBankSelect.value || "sp301";
    setupBankSelect.replaceChildren();

    state.banks.forEach((bank) => {
      const opt = document.createElement("option");
      opt.value = bank.id;
      opt.textContent = `${bank.title} (${bank.publishedCount} eligible)`;
      setupBankSelect.appendChild(opt);
    });
    if (state.banks.length > 1) {
      const allOpt = document.createElement("option");
      allOpt.value = "all";
      allOpt.textContent = "All Banks (Combined)";
      setupBankSelect.appendChild(allOpt);
    }

    if (Array.from(setupBankSelect.options).some((o) => o.value === currentBank)) {
      setupBankSelect.value = currentBank;
    }

    populateTopicFilterForBank(setupBankSelect.value);
  }

  function populateTopicFilterForBank(bankId) {
    const prevTopic = topicSelect.value || "all";
    topicSelect.replaceChildren();

    const allOpt = document.createElement("option");
    allOpt.value = "all";
    allOpt.textContent = "All Topics (Mixed)";
    topicSelect.appendChild(allOpt);

    const topicsSet = new Set();
    state.banks.forEach((b) => {
      if (bankId === "all" || b.id === bankId) {
        (b.topics || []).forEach((t) => topicsSet.add(t));
      }
    });
    Array.from(topicsSet)
      .sort()
      .forEach((t) => {
        const opt = document.createElement("option");
        opt.value = t;
        opt.textContent = t;
        topicSelect.appendChild(opt);
      });

    const missedOpt = document.createElement("option");
    missedOpt.value = "missed";
    missedOpt.textContent = "Missed Items Only (Practice)";
    topicSelect.appendChild(missedOpt);

    if (Array.from(topicSelect.options).some((o) => o.value === prevTopic)) {
      topicSelect.value = prevTopic;
    } else {
      topicSelect.value = "all";
    }
  }

  async function refreshEligibilityCount() {
    clearSetupAlert();
    try {
      const res = await client.checkEligibility({
        bankId: setupBankSelect.value || "sp301",
        topic: topicSelect.value || "all",
        type: setupTypeSelect.value || "all"
      });
      const count = Number(res.eligibleCount || 0);
      setupEligiblePill.textContent = `Eligible published items: ${count}`;
    } catch {
      setupEligiblePill.textContent = "Eligible items: unavailable";
    }
  }

  setupBankSelect.addEventListener("change", () => {
    populateTopicFilterForBank(setupBankSelect.value);
    refreshEligibilityCount();
  });
  topicSelect.addEventListener("change", refreshEligibilityCount);
  setupTypeSelect.addEventListener("change", refreshEligibilityCount);
  setupCountSelect.addEventListener("change", clearSetupAlert);

  setupResetFiltersBtn.addEventListener("click", () => {
    setupBankSelect.value = state.banks.some((b) => b.id === "sp301") ? "sp301" : setupBankSelect.options[0]?.value || "sp301";
    populateTopicFilterForBank(setupBankSelect.value);
    topicSelect.value = "all";
    setupTypeSelect.value = "all";
    setupCountSelect.value = "all";
    clearSetupAlert();
    refreshEligibilityCount();
  });

  setupUseAvailableBtn.addEventListener("click", () => {
    if (!state.pendingStartRequest) return;
    const req = Object.assign({}, state.pendingStartRequest, { confirmInsufficient: true });
    clearSetupAlert();
    executeStartRequest(req);
  });

  quickReviewBtn.addEventListener("click", () => {
    executeStartRequest({
      mode: "practice",
      bankId: setupBankSelect.value || "sp301",
      topic: topicSelect.value || "all",
      type: setupTypeSelect.value || "all",
      quickReview: true
    });
  });

  document.querySelectorAll("[data-start-mode]").forEach((btn) => {
    btn.addEventListener("click", () => {
      executeStartRequest({
        mode: btn.dataset.startMode,
        bankId: setupBankSelect.value || "sp301",
        topic: topicSelect.value || "all",
        type: setupTypeSelect.value || "all",
        count: setupCountSelect.value || "all"
      });
    });
  });

  // ---------------------------------------------------------------------------
  // Library & Question Editor (B07 / S02–S06)
  // ---------------------------------------------------------------------------

  function showLibraryNotice(message) {
    if (!message) {
      libraryStatusNote.classList.add("is-hidden");
      libraryStatusNote.textContent = "";
      return;
    }
    libraryStatusNote.textContent = message;
    libraryStatusNote.classList.remove("is-hidden");
  }

  async function loadLibraryBanks() {
    try {
      const data = await client.listBanks({
        subject: librarySubjectFilter.value || "all",
        search: librarySearchInput.value.trim()
      });
      if (!data || !data.ok) return;
      state.banks = Array.isArray(data.banks) ? data.banks : [];
      state.subjects = Array.isArray(data.subjects) ? data.subjects : [];
      populateSubjectFilter();
      populateSetupBankAndTopics();
      renderBankList();
      if (!authoringSupported) {
        showLibraryNotice("Static Preview Mode: Viewing SP 301 read-only. Use PHP Host (SQLite v1) to create banks, edit drafts, and publish revisions.");
      }
    } catch (err) {
      showLibraryNotice(`Could not load banks: ${err.message}`);
    }
  }

  function populateSubjectFilter() {
    const prev = librarySubjectFilter.value || "all";
    librarySubjectFilter.replaceChildren();

    const optAll = document.createElement("option");
    optAll.value = "all";
    optAll.textContent = "All Subjects";
    librarySubjectFilter.appendChild(optAll);

    const optStandalone = document.createElement("option");
    optStandalone.value = "__standalone__";
    optStandalone.textContent = "Standalone (No Subject)";
    librarySubjectFilter.appendChild(optStandalone);

    state.subjects.forEach((subj) => {
      const opt = document.createElement("option");
      opt.value = subj;
      opt.textContent = subj;
      librarySubjectFilter.appendChild(opt);
    });

    if (Array.from(librarySubjectFilter.options).some((o) => o.value === prev)) {
      librarySubjectFilter.value = prev;
    }
  }

  function renderBankList() {
    bankListEl.replaceChildren();
    if (state.banks.length === 0) {
      const empty = document.createElement("div");
      empty.className = "inline-alert";
      const p = document.createElement("p");
      p.textContent = "No banks match your filter.";
      const resetBtn = document.createElement("button");
      resetBtn.type = "button";
      resetBtn.className = "btn btn-ghost btn-sm";
      resetBtn.textContent = "Clear Search";
      resetBtn.addEventListener("click", () => {
        librarySubjectFilter.value = "all";
        librarySearchInput.value = "";
        loadLibraryBanks();
      });
      empty.append(p, resetBtn);
      bankListEl.appendChild(empty);
      return;
    }

    state.banks.forEach((bank) => {
      const card = document.createElement("article");
      card.className = "bank-card";

      const title = document.createElement("h3");
      title.textContent = bank.title;

      const meta = document.createElement("p");
      meta.className = "helper-note";
      meta.textContent = bank.subject ? `Subject: ${bank.subject}` : "Standalone bank (no subject)";

      const stats = document.createElement("div");
      stats.className = "bank-stats";
      const pubPill = document.createElement("span");
      pubPill.className = "status-pill is-published";
      pubPill.textContent = `${bank.publishedCount} Published (${bank.mcqCount} MCQ, ${bank.identificationCount} ID)`;
      stats.appendChild(pubPill);

      if (bank.draftCount > 0) {
        const draftPill = document.createElement("span");
        draftPill.className = "status-pill is-draft";
        draftPill.textContent = `${bank.draftCount} Draft`;
        stats.appendChild(draftPill);
      }
      if (bank.archivedCount > 0) {
        const archPill = document.createElement("span");
        archPill.className = "status-pill is-archived";
        archPill.textContent = `${bank.archivedCount} Archived`;
        stats.appendChild(archPill);
      }

      const actions = document.createElement("div");
      actions.className = "editor-actions";

      const openBtn = document.createElement("button");
      openBtn.type = "button";
      openBtn.className = "btn btn-secondary btn-sm";
      openBtn.textContent = "Open Bank";
      openBtn.addEventListener("click", () => openBankDetail(bank.id));

      const studyBtn = document.createElement("button");
      studyBtn.type = "button";
      studyBtn.className = "btn btn-primary btn-sm";
      studyBtn.textContent = "Study";
      studyBtn.disabled = bank.publishedCount === 0;
      studyBtn.addEventListener("click", () => {
        setupBankSelect.value = bank.id;
        populateTopicFilterForBank(bank.id);
        switchView("hero");
      });

      actions.append(openBtn, studyBtn);
      card.append(title, meta, stats, actions);
      bankListEl.appendChild(card);
    });
  }

  toggleNewBankBtn.addEventListener("click", () => {
    newBankForm.classList.toggle("is-hidden");
    if (!newBankForm.classList.contains("is-hidden")) {
      errBankTitle.textContent = "";
      errBankSubject.textContent = "";
      newBankTitle.focus();
    }
  });

  cancelNewBankBtn.addEventListener("click", () => {
    newBankForm.classList.add("is-hidden");
    newBankForm.reset();
    toggleNewBankBtn.focus();
  });

  newBankForm.addEventListener("submit", async (e) => {
    e.preventDefault();
    errBankTitle.textContent = "";
    errBankSubject.textContent = "";
    try {
      const res = await client.createBank({
        title: newBankTitle.value,
        subject: newBankSubject.value,
        description: newBankDesc.value
      });
      if (!res.ok) {
        if (res.fieldErrors?.title) errBankTitle.textContent = res.fieldErrors.title;
        if (res.fieldErrors?.subject) errBankSubject.textContent = res.fieldErrors.subject;
        showLibraryNotice(res.error || "Could not create bank.");
        if (res.fieldErrors?.title) newBankTitle.focus();
        return;
      }
      newBankForm.reset();
      newBankForm.classList.add("is-hidden");
      showLibraryNotice(`Bank "${res.bank.title}" created.`);
      await loadLibraryBanks();
    } catch (err) {
      showLibraryNotice(`Error creating bank: ${err.message}`);
    }
  });

  librarySubjectFilter.addEventListener("change", loadLibraryBanks);
  librarySearchInput.addEventListener("input", loadLibraryBanks);
  refreshLibraryBtn.addEventListener("click", loadLibraryBanks);

  async function openBankDetail(bankId) {
    state.selectedBankId = bankId;
    const bank = state.banks.find((b) => b.id === bankId);
    detailBankTitle.textContent = bank ? bank.title : bankId;
    detailBankMeta.textContent = bank
      ? `${bank.subject ? `Subject: ${bank.subject} • ` : "Standalone • "}${bank.publishedCount} published, ${bank.draftCount} draft, ${bank.archivedCount} archived`
      : "";

    bankListPanel.classList.add("is-hidden");
    questionEditorForm.classList.add("is-hidden");
    bankDetailPanel.classList.remove("is-hidden");
    await loadBankQuestions();
  }

  backToBanksBtn.addEventListener("click", async () => {
    bankDetailPanel.classList.add("is-hidden");
    questionEditorForm.classList.add("is-hidden");
    bankListPanel.classList.remove("is-hidden");
    await loadLibraryBanks();
  });

  studyThisBankBtn.addEventListener("click", () => {
    if (!state.selectedBankId) return;
    setupBankSelect.value = state.selectedBankId;
    populateTopicFilterForBank(state.selectedBankId);
    switchView("hero");
  });

  detailStatusFilter.addEventListener("change", loadBankQuestions);
  detailTypeFilter.addEventListener("change", loadBankQuestions);

  async function loadBankQuestions() {
    if (!state.selectedBankId) return;
    try {
      const data = await client.listQuestions({
        bankId: state.selectedBankId,
        status: detailStatusFilter.value || "all",
        type: detailTypeFilter.value || "all"
      });
      state.bankQuestions = Array.isArray(data.questions) ? data.questions : [];
      renderBankQuestions();
    } catch (err) {
      showLibraryNotice(`Could not load questions: ${err.message}`);
    }
  }

  function renderBankQuestions() {
    bankQuestionListEl.replaceChildren();
    if (state.bankQuestions.length === 0) {
      const p = document.createElement("p");
      p.className = "helper-note";
      p.textContent = "No questions match these filters. Click '+ Add Question' to create one.";
      bankQuestionListEl.appendChild(p);
      return;
    }

    state.bankQuestions.forEach((q) => {
      const row = document.createElement("article");
      row.className = "question-manage-item";

      const head = document.createElement("div");
      head.className = "question-manage-head";

      const badges = document.createElement("div");
      badges.className = "question-manage-badges";

      const stPill = document.createElement("span");
      stPill.className = `status-pill is-${q.status}`;
      stPill.textContent = q.status.charAt(0).toUpperCase() + q.status.slice(1);

      const typeBadge = document.createElement("span");
      typeBadge.className = "badge badge-type";
      typeBadge.textContent = q.type === "mcq" ? "Multiple Choice" : "Identification";

      const revBadge = document.createElement("span");
      revBadge.className = "stat-pill";
      revBadge.textContent = `r${q.revisionNumber || 1} • ${q.topic || "General"}`;

      badges.append(stPill, typeBadge, revBadge);

      if (q.type === "identification") {
        const csBadge = document.createElement("span");
        csBadge.className = "stat-pill";
        csBadge.textContent = q.caseSensitive ? "Strict Case" : "Case-Insensitive";
        badges.appendChild(csBadge);
      }

      const actions = document.createElement("div");
      actions.className = "history-actions";

      const prevBtn = document.createElement("button");
      prevBtn.type = "button";
      prevBtn.className = "btn btn-ghost btn-sm";
      prevBtn.textContent = "Preview";
      prevBtn.addEventListener("click", () => openPreviewModal(q, prevBtn));
      actions.appendChild(prevBtn);

      if (authoringSupported) {
        const editBtn = document.createElement("button");
        editBtn.type = "button";
        editBtn.className = "btn btn-secondary btn-sm";
        editBtn.textContent = "Edit";
        editBtn.addEventListener("click", () => openQuestionEditor(q));
        actions.appendChild(editBtn);

        const archBtn = document.createElement("button");
        archBtn.type = "button";
        archBtn.className = "btn btn-ghost btn-sm";
        const isArchived = q.status === "archived";
        archBtn.textContent = isArchived ? "Restore" : "Archive";
        archBtn.addEventListener("click", async () => {
          try {
            await client.archiveQuestion({
              action: isArchived ? "unarchive" : "archive",
              bankId: state.selectedBankId,
              questionUid: q.questionUid
            });
            showLibraryNotice(isArchived ? "Question restored to library." : "Question archived (excluded from future runs; past results preserved).");
            await loadLibraryBanks();
            await openBankDetail(state.selectedBankId);
          } catch (err) {
            showLibraryNotice(`Action failed: ${err.message}`);
          }
        });
        actions.appendChild(archBtn);
      }

      head.append(badges, actions);

      const promptEl = document.createElement("div");
      promptEl.className = "question-manage-prompt";
      promptEl.textContent = q.prompt || "(Untitled draft)";

      row.append(head, promptEl);
      bankQuestionListEl.appendChild(row);
    });
  }

  // Question Editor helpers
  function clearEditorErrors() {
    editorErrorSummary.classList.add("is-hidden");
    editorErrorSummary.textContent = "";
    Object.values(fieldErrorEls).forEach((el) => {
      if (el) el.textContent = "";
    });
  }

  function syncEditorFormatVisibility() {
    const isId = editorTypeSelect.value === "identification";
    editorMcqSection.classList.toggle("is-hidden", isId);
    editorIdSection.classList.toggle("is-hidden", !isId);
  }

  function renderEditorChoices() {
    editorChoicesList.replaceChildren();
    state.editorChoices.forEach((choiceText, idx) => {
      const row = document.createElement("div");
      row.className = "editor-choice-row";

      const radioLabel = document.createElement("label");
      radioLabel.className = "editor-radio-label";
      const radio = document.createElement("input");
      radio.type = "radio";
      radio.name = "editor-correct-choice";
      radio.value = String(idx);
      radio.checked = state.editorCorrectIndex === idx;
      radio.addEventListener("change", () => {
        state.editorCorrectIndex = idx;
      });
      radioLabel.append(radio, document.createTextNode(`Key ${LETTERS[idx] || idx + 1}`));

      const input = document.createElement("input");
      input.type = "text";
      input.className = "text-input";
      input.placeholder = `Choice ${LETTERS[idx] || idx + 1}`;
      input.value = choiceText;
      input.addEventListener("input", () => {
        state.editorChoices[idx] = input.value;
      });

      row.append(radioLabel, input);

      if (state.editorChoices.length > 2) {
        const removeBtn = document.createElement("button");
        removeBtn.type = "button";
        removeBtn.className = "btn btn-ghost btn-sm";
        removeBtn.textContent = "Remove";
        removeBtn.addEventListener("click", () => {
          state.editorChoices.splice(idx, 1);
          if (state.editorCorrectIndex >= state.editorChoices.length) {
            state.editorCorrectIndex = 0;
          }
          renderEditorChoices();
        });
        row.appendChild(removeBtn);
      }

      editorChoicesList.appendChild(row);
    });
  }

  function openQuestionEditor(existingQuestion = null) {
    clearEditorErrors();
    state.editingQuestionUid = existingQuestion ? existingQuestion.questionUid : "";
    editorHeading.textContent = existingQuestion
      ? `Edit Question (${existingQuestion.status === "published" ? "Creates New Revision" : "Draft"})`
      : "New Question";
    editorRevisionBadge.textContent = existingQuestion
      ? `${existingQuestion.status} • r${existingQuestion.revisionNumber || 1}`
      : "New Draft";

    editorTypeSelect.value = existingQuestion ? existingQuestion.type : "mcq";
    editorTopicInput.value = existingQuestion ? existingQuestion.topic || "" : "";
    editorPromptInput.value = existingQuestion ? existingQuestion.prompt || "" : "";
    editorRationaleInput.value = existingQuestion ? existingQuestion.rationale || "" : "";

    if (existingQuestion && existingQuestion.type === "mcq") {
      state.editorChoices = (existingQuestion.options || ["", ""]).slice();
      while (state.editorChoices.length < 2) state.editorChoices.push("");
      state.editorCorrectIndex = Number(existingQuestion.answerIndex || 0);
    } else {
      state.editorChoices = ["", "", "", ""];
      state.editorCorrectIndex = 0;
    }

    editorIdAnswer.value = existingQuestion && existingQuestion.type === "identification" ? existingQuestion.answer || "" : "";
    editorIdAliases.value =
      existingQuestion && existingQuestion.type === "identification" && Array.isArray(existingQuestion.aliases)
        ? existingQuestion.aliases.join("\n")
        : "";
    editorIdCaseSensitive.checked = Boolean(existingQuestion && existingQuestion.type === "identification" && existingQuestion.caseSensitive);

    syncEditorFormatVisibility();
    renderEditorChoices();

    bankDetailPanel.classList.add("is-hidden");
    questionEditorForm.classList.remove("is-hidden");
    editorHeading.focus();
  }

  addQuestionBtn.addEventListener("click", () => openQuestionEditor(null));
  editorTypeSelect.addEventListener("change", syncEditorFormatVisibility);

  editorAddChoiceBtn.addEventListener("click", () => {
    if (state.editorChoices.length >= 6) return;
    state.editorChoices.push("");
    renderEditorChoices();
  });

  function collectEditorPayload() {
    return {
      bankId: state.selectedBankId,
      questionUid: state.editingQuestionUid,
      type: editorTypeSelect.value,
      topic: editorTopicInput.value,
      prompt: editorPromptInput.value,
      rationale: editorRationaleInput.value,
      options: state.editorChoices.slice(),
      answerIndex: state.editorCorrectIndex,
      answer: editorIdAnswer.value,
      aliases: editorIdAliases.value,
      caseSensitive: editorIdCaseSensitive.checked
    };
  }

  function applyEditorValidationErrors(res) {
    clearEditorErrors();
    editorErrorSummary.textContent = res.error || "Please fix the highlighted fields.";
    editorErrorSummary.classList.remove("is-hidden");

    const errs = res.fieldErrors || {};
    let firstInvalidEl = null;
    if (errs.prompt) {
      fieldErrorEls.prompt.textContent = errs.prompt;
      firstInvalidEl = firstInvalidEl || editorPromptInput;
    }
    if (errs.options) {
      fieldErrorEls.options.textContent = errs.options;
      firstInvalidEl = firstInvalidEl || editorChoicesList.querySelector("input[type='text']");
    }
    if (errs.correctChoice) {
      fieldErrorEls.correctChoice.textContent = errs.correctChoice;
      firstInvalidEl = firstInvalidEl || editorChoicesList.querySelector("input[type='radio']");
    }
    if (errs.answer) {
      fieldErrorEls.answer.textContent = errs.answer;
      firstInvalidEl = firstInvalidEl || editorIdAnswer;
    }
    if (firstInvalidEl) firstInvalidEl.focus();
  }

  editorSaveDraftBtn.addEventListener("click", async () => {
    clearEditorErrors();
    try {
      const res = await client.saveQuestionDraft(collectEditorPayload());
      if (!res.ok) {
        applyEditorValidationErrors(res);
        return;
      }
      showLibraryNotice("Draft saved (kept editable and excluded from study sessions until published).");
      await loadLibraryBanks();
      await openBankDetail(state.selectedBankId);
    } catch (err) {
      showLibraryNotice(`Could not save draft: ${err.message}`);
    }
  });

  questionEditorForm.addEventListener("submit", async (e) => {
    e.preventDefault();
    clearEditorErrors();
    try {
      const res = await client.publishQuestion(collectEditorPayload());
      if (!res.ok) {
        applyEditorValidationErrors(res);
        return;
      }
      const revNum = res.question?.revisionNumber || 1;
      showLibraryNotice(`Question published as revision r${revNum} and eligible for study.`);
      await loadLibraryBanks();
      await openBankDetail(state.selectedBankId);
    } catch (err) {
      showLibraryNotice(`Could not publish question: ${err.message}`);
    }
  });

  editorPreviewBtn.addEventListener("click", async () => {
    try {
      const res = await client.previewQuestion(collectEditorPayload());
      if (res.ok && res.preview) {
        openPreviewModal(res.preview, editorPreviewBtn);
      }
    } catch (err) {
      showLibraryNotice(`Preview failed: ${err.message}`);
    }
  });

  editorCancelBtn.addEventListener("click", () => {
    questionEditorForm.classList.add("is-hidden");
    bankDetailPanel.classList.remove("is-hidden");
    addQuestionBtn.focus();
  });

  // Preview Modal (S03 — creates zero attempts)
  function openPreviewModal(previewData, triggerEl) {
    state.lastFocusedBeforeModal = triggerEl || document.activeElement;
    previewTopic.textContent = previewData.topic || "General";
    previewType.textContent = previewData.type === "identification" ? "Identification" : "Multiple Choice";
    previewPrompt.textContent = previewData.prompt || "(Untitled draft prompt)";

    previewBody.replaceChildren();
    if (previewData.type === "mcq") {
      const ul = document.createElement("ul");
      ul.className = "preview-options-list";
      const opts = Array.isArray(previewData.options) ? previewData.options : [];
      if (opts.length === 0) {
        const li = document.createElement("li");
        li.textContent = "(No choices entered yet)";
        ul.appendChild(li);
      } else {
        opts.forEach((optText, i) => {
          const li = document.createElement("li");
          li.textContent = `${LETTERS[i] || i + 1}. ${optText}`;
          ul.appendChild(li);
        });
      }
      previewBody.appendChild(ul);
    } else {
      const hint = document.createElement("p");
      hint.className = "helper-note";
      hint.textContent = previewData.caseSensitive
        ? "Typed answer field • Strict case-sensitive matching"
        : "Typed answer field • Case-insensitive matching";
      previewBody.appendChild(hint);
    }

    previewRationale.textContent = previewData.rationale ? `Rationale (shown after check): ${previewData.rationale}` : "";
    previewModal.classList.remove("is-hidden");
    previewDoneBtn.focus();
  }

  function closePreviewModal() {
    previewModal.classList.add("is-hidden");
    if (state.lastFocusedBeforeModal && typeof state.lastFocusedBeforeModal.focus === "function") {
      state.lastFocusedBeforeModal.focus();
    }
  }

  previewCloseBtn.addEventListener("click", closePreviewModal);
  previewDoneBtn.addEventListener("click", closePreviewModal);

  // ---------------------------------------------------------------------------
  // Timers & Active Study Stage (B08 / B09)
  // ---------------------------------------------------------------------------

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

  function startTimer(questionCount, initialElapsed = 0) {
    stopTimer();
    resetTimerStyles();
    state.secondsElapsed = Math.max(0, initialElapsed);
    state.isAutoSubmitting = false;

    if (state.mode === "exam") {
      const perQuestion = Number(state.examSecondsPerQuestion) || DEFAULT_EXAM_SECONDS_PER_QUESTION;
      state.remainingSeconds = Math.max(15, questionCount * perQuestion - state.secondsElapsed);
      updateExamTimerVisuals();

      state.timerId = setInterval(() => {
        state.secondsElapsed += 1;
        state.remainingSeconds = Math.max(0, state.remainingSeconds - 1);
        updateExamTimerVisuals();

        if (state.remainingSeconds <= 0 && !state.isAutoSubmitting) {
          state.isAutoSubmitting = true;
          stopTimer();
          closeFinishModal();
          finalizeSession({ autoSubmitted: true });
        }
      }, 1000);
    } else {
      state.remainingSeconds = 0;
      statTimer.textContent = formatTime(state.secondsElapsed);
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

  function hydrateAttemptIntoState(data) {
    if (data.preferences) {
      applyPreferencesToUi(data.preferences);
    }
    state.attemptId = data.attemptId || null;
    state.mode = data.mode || "practice";
    state.bankId = data.bankId || "sp301";
    state.topic = data.topic || "all";
    state.type = data.type || "all";
    state.quickReview = Boolean(data.quickReview);
    state.questions = Array.isArray(data.questions) ? data.questions : [];
    state.score = Number(data.score || 0);
    state.total = Number(data.total || state.questions.length);
    state.answeredCount = Number(data.answeredCount || 0);
    state.isSubmitting = false;

    // Focus first unanswered item (or item 0 if all answered)
    const firstUnanswered = state.questions.findIndex((q) => !q.isAnswered);
    state.currentIndex = firstUnanswered >= 0 ? firstUnanswered : 0;

    const modeText = state.quickReview
      ? "Quick Review"
      : state.mode === "exam"
        ? "Exam Sim"
        : "Practice";
    statMode.textContent = state.topic === "missed" ? `Mode: ${modeText} (Missed)` : `Mode: ${modeText}`;

    const initialElapsed = data.startedAt
      ? Math.max(0, Math.floor((Date.now() - new Date(data.startedAt).getTime()) / 1000))
      : 0;

    resumeActiveBanner.classList.add("is-hidden");
    updateTopStats();
    startTimer(state.total, Number.isFinite(initialElapsed) ? initialElapsed : 0);
    switchView("stage");
    renderQuestion();
  }

  async function executeStartRequest(requestPayload) {
    clearSetupAlert();
    try {
      const data = await client.startRun(requestPayload);
      if (!data.ok) {
        if (data.code === "INSUFFICIENT_ITEMS") {
          state.pendingStartRequest = requestPayload;
          setupAlertText.textContent = data.error;
          setupUseAvailableBtn.textContent = `Use ${data.eligibleCount} Eligible`;
          setupUseAvailableBtn.classList.remove("is-hidden");
          setupAlertBanner.classList.remove("is-hidden");
          setupUseAvailableBtn.focus();
          return;
        }
        if (data.code === "ZERO_MATCHES") {
          setupAlertText.textContent = data.error;
          setupUseAvailableBtn.classList.add("is-hidden");
          setupAlertBanner.classList.remove("is-hidden");
          setupResetFiltersBtn.focus();
          return;
        }
        alert(`Unable to start run: ${data.error || "Unknown error"}`);
        return;
      }

      if (!Array.isArray(data.questions) || data.questions.length === 0) {
        alert("No questions returned for this run.");
        return;
      }

      hydrateAttemptIntoState(data);
    } catch (error) {
      alert(`Unable to start run: ${error.message}`);
    }
  }

  async function checkForActiveAttempt() {
    try {
      const res = await client.getActiveAttempt();
      if (res && res.ok && res.activeAttempt && res.activeAttempt.status === "active") {
        const a = res.activeAttempt;
        resumeActiveDetails.textContent = `${a.mode === "exam" ? "Exam Sim" : "Practice"} • ${a.answeredCount} / ${a.total} answered (exact frozen selection & shuffled order preserved)`;
        resumeActiveBanner.classList.remove("is-hidden");
        resumeActiveBtn.onclick = () => hydrateAttemptIntoState(a);
      }
    } catch {
      // Ignore offline/unavailable active attempt check
    }
  }

  function updateTopStats() {
    const total = state.total || state.questions.length;
    const current = total > 0 ? Math.min(state.currentIndex + 1, total) : 0;
    statProgress.textContent = `Item ${current} / ${total}`;
    statScore.textContent = `Score: ${state.score}`;
  }

  function renderItemNavigator() {
    itemNavigator.replaceChildren();
    state.questions.forEach((q, idx) => {
      const pill = document.createElement("button");
      pill.type = "button";
      pill.className = "nav-pill";
      let stateWord = "Unanswered";
      if (idx === state.currentIndex) {
        pill.classList.add("is-current");
        pill.setAttribute("aria-current", "step");
      }
      if (q.feedback) {
        if (q.feedback.isCorrect) {
          pill.classList.add("is-correct");
          stateWord = "Correct";
        } else {
          pill.classList.add("is-incorrect");
          stateWord = "Incorrect";
        }
      } else if (q.isAnswered) {
        pill.classList.add("is-answered");
        stateWord = "Answered";
      }

      pill.textContent = String(idx + 1);
      pill.setAttribute("aria-label", `Question ${idx + 1}: ${stateWord}`);
      pill.addEventListener("click", () => {
        state.currentIndex = idx;
        renderQuestion();
      });
      itemNavigator.appendChild(pill);
    });
  }

  function renderQuestion() {
    const q = state.questions[state.currentIndex];
    if (!q) return;

    state.selectedOptionIndex = typeof q.selectedIndex === "number" ? q.selectedIndex : null;
    state.selectedChoiceId = q.selectedChoiceId || null;
    state.isSubmitting = false;
    state.awaitingIdConfirmation = false;

    renderItemNavigator();

    qTopic.textContent = q.topic || "General";
    qType.textContent = q.type === "mcq" ? "Multiple Choice" : "Identification";
    qLockedBadge.classList.toggle("is-hidden", !q.isLocked);
    qPrompt.textContent = q.prompt;

    confirmBanner.classList.add("is-hidden");
    feedbackDrawer.classList.add("is-hidden");
    feedbackDrawer.classList.remove("is-wrong");

    const locked = Boolean(q.isLocked);
    submitAnswerBtn.classList.toggle("is-hidden", locked);
    submitAnswerBtn.disabled = locked;
    submitAnswerBtn.textContent = state.mode === "exam" ? "Submit Answer" : "Check Answer";

    if (q.type === "mcq") {
      optionsContainer.classList.remove("is-hidden");
      identificationContainer.classList.add("is-hidden");
      optionsContainer.replaceChildren();

      const choices = Array.isArray(q.choices) && q.choices.length > 0
        ? q.choices
        : (q.options || []).map((text, idx) => ({ id: null, text, idx }));

      choices.forEach((choice, idx) => {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "option-card";
        btn.dataset.index = String(idx);
        if (choice.id) btn.dataset.choiceId = choice.id;
        btn.disabled = locked;

        const isSelected = (choice.id && choice.id === state.selectedChoiceId) || idx === state.selectedOptionIndex;
        btn.setAttribute("role", "radio");
        btn.setAttribute("aria-checked", String(Boolean(isSelected)));
        if (isSelected) btn.classList.add("is-selected");

        if (locked && q.feedback) {
          const isRightChoice =
            (choice.id && choice.id === q.feedback.correctChoiceId) ||
            choice.text === q.feedback.correctAnswer;
          if (isRightChoice) btn.classList.add("is-correct");
          if (isSelected && !q.feedback.isCorrect) btn.classList.add("is-incorrect");
        }

        const letterSpan = document.createElement("span");
        letterSpan.className = "option-letter";
        letterSpan.textContent = LETTERS[idx] || String(idx + 1);

        const shortcutSpan = document.createElement("span");
        shortcutSpan.className = "option-shortcut";
        shortcutSpan.textContent = SHORTCUT_HINTS[idx] || "";

        const textSpan = document.createElement("span");
        textSpan.className = "option-text";
        textSpan.textContent = choice.text;

        btn.append(letterSpan, shortcutSpan, textSpan);
        btn.addEventListener("click", () => selectOption(idx, choice.id || null));
        optionsContainer.appendChild(btn);
      });
    } else {
      optionsContainer.classList.add("is-hidden");
      identificationContainer.classList.remove("is-hidden");
      identificationInput.value = q.answerText || "";
      identificationInput.disabled = locked;
      idRuleHint.textContent = q.caseSensitive
        ? "Strict case-sensitive matching (exact capitalization required unless an alias matches)"
        : "Case-insensitive matching (outer/repeated spaces normalized)";
      if (!locked) identificationInput.focus();
    }

    if (locked && q.feedback) {
      showFeedbackDrawer(q.feedback);
    }

    updateTopStats();
  }

  function selectOption(index, choiceId) {
    const q = state.questions[state.currentIndex];
    if (!q || q.isLocked || state.isSubmitting) return;
    state.selectedOptionIndex = index;
    state.selectedChoiceId = choiceId;
    optionsContainer.querySelectorAll(".option-card").forEach((btn, idx) => {
      const active = idx === index;
      btn.classList.toggle("is-selected", active);
      btn.setAttribute("aria-checked", String(active));
    });
  }

  function showFeedbackDrawer(fb) {
    if (fb.isCorrect) {
      feedbackStatus.textContent = "✓ Correct (Locked)";
      feedbackDrawer.classList.remove("is-wrong");
    } else {
      feedbackStatus.textContent = "✕ Incorrect (Locked)";
      feedbackDrawer.classList.add("is-wrong");
    }
    const aliasText = Array.isArray(fb.acceptedAliases) && fb.acceptedAliases.length > 0
      ? ` (Aliases: ${fb.acceptedAliases.join(", ")})`
      : "";
    feedbackCorrectAnswer.textContent = `Answer: ${fb.correctAnswer || ""}${aliasText}`;
    feedbackRationale.textContent = fb.rationale || "";
    feedbackDrawer.classList.remove("is-hidden");
  }

  answerForm.addEventListener("submit", (event) => {
    event.preventDefault();
    const q = state.questions[state.currentIndex];
    if (!q || q.isLocked || state.isSubmitting) return;

    if (q.type === "mcq") {
      if (state.selectedOptionIndex === null) return;
      submitGradeRequest({
        attemptId: state.attemptId,
        attemptItemId: q.attemptItemId,
        questionId: q.id,
        choiceId: state.selectedChoiceId,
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
        confirmText.textContent = `Check "${rawValue}" as your final answer?`;
        confirmBanner.classList.remove("is-hidden");
        confirmYesBtn.focus();
        return;
      }
      submitGradeRequest({
        attemptId: state.attemptId,
        attemptItemId: q.attemptItemId,
        questionId: q.id,
        answerText: rawValue
      });
    }
  });

  confirmYesBtn.addEventListener("click", () => {
    const q = state.questions[state.currentIndex];
    if (!q || q.isLocked || state.isSubmitting) return;
    const rawValue = identificationInput.value.trim();
    if (!rawValue) {
      identificationInput.focus();
      return;
    }
    submitGradeRequest({
      attemptId: state.attemptId,
      attemptItemId: q.attemptItemId,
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

      q.isAnswered = true;
      q.isLocked = Boolean(result.isLocked);
      if (q.type === "mcq") {
        q.selectedIndex = state.selectedOptionIndex;
        q.selectedChoiceId = result.selectedChoiceId || state.selectedChoiceId;
      } else {
        q.answerText = result.userAnswer || identificationInput.value.trim();
      }

      q.feedback = {
        isCorrect: Boolean(result.isCorrect),
        userAnswer: result.userAnswer || "",
        correctAnswer: result.correctAnswer || "",
        acceptedAliases: Array.isArray(result.acceptedAliases) ? result.acceptedAliases : [],
        correctChoiceId: result.correctChoiceId || null,
        rationale: result.rationale || ""
      };

      state.score = Number(result.score ?? state.score);
      state.total = Number(result.total ?? state.total);
      state.answeredCount = Number(result.answeredCount ?? state.answeredCount + 1);

      renderQuestion();
      nextQuestionBtn.focus();
    } catch (error) {
      alert(`Grading error: ${error.message}`);
      submitAnswerBtn.disabled = false;
    } finally {
      state.isSubmitting = false;
    }
  }

  function advanceToNextQuestion(skipMode = false) {
    const total = state.questions.length;
    if (total === 0) return;

    // Look for next unanswered item after current index, wrapping around
    for (let step = 1; step <= total; step += 1) {
      const candidate = (state.currentIndex + step) % total;
      if (!state.questions[candidate].isAnswered) {
        state.currentIndex = candidate;
        renderQuestion();
        return;
      }
    }

    if (skipMode) {
      // All items are answered; offer finish dialog
      openFinishModal(skipQuestionBtn);
    } else if (state.currentIndex + 1 < total) {
      state.currentIndex += 1;
      renderQuestion();
    } else {
      openFinishModal(nextQuestionBtn);
    }
  }

  nextQuestionBtn.addEventListener("click", () => advanceToNextQuestion(false));
  skipQuestionBtn.addEventListener("click", () => advanceToNextQuestion(true));

  // Finish Confirmation Modal (S12)
  function openFinishModal(triggerEl) {
    state.lastFocusedBeforeModal = triggerEl || document.activeElement;
    const total = state.questions.length;
    const answered = state.questions.filter((q) => q.isAnswered).length;
    const blanks = Math.max(0, total - answered);
    finishModalMessage.textContent =
      blanks > 0
        ? `You have answered ${answered} of ${total} items (${blanks} blank item${blanks === 1 ? "" : "s"} will count as missed). Are you sure you want to finish now?`
        : `All ${total} items are answered (0 blanks). Ready to finalize and save your result?`;
    finishModal.classList.remove("is-hidden");
    finishCancelBtn.focus();
  }

  function closeFinishModal() {
    finishModal.classList.add("is-hidden");
    if (state.lastFocusedBeforeModal && typeof state.lastFocusedBeforeModal.focus === "function") {
      state.lastFocusedBeforeModal.focus();
    }
  }

  finishEarlyBtn.addEventListener("click", () => openFinishModal(finishEarlyBtn));
  finishCancelBtn.addEventListener("click", closeFinishModal);
  finishConfirmBtn.addEventListener("click", () => {
    finishModal.classList.add("is-hidden");
    finalizeSession({ autoSubmitted: false });
  });

  async function finalizeSession(options = {}) {
    stopTimer();
    resetTimerStyles();

    const closeReason = options.autoSubmitted ? "expired" : "manual";
    let runRecord = null;

    try {
      const response = await client.finishRun({
        attemptId: state.attemptId,
        mode: state.mode,
        topic: state.topic,
        score: state.score,
        total: state.total,
        secondsElapsed: state.secondsElapsed,
        closeReason
      });
      runRecord = response.run || null;
      if (Array.isArray(response.runs)) {
        state.pastRuns = response.runs;
        renderHistoryList(response.runs);
      }
    } catch (err) {
      alert(`Note: could not save run to storage (${err.message}).`);
    }

    state.attemptId = null;

    const total = runRecord ? Number(runRecord.total || 0) : state.total;
    const correct = runRecord ? Number(runRecord.correctCount ?? runRecord.score ?? 0) : state.score;
    const wrong = runRecord ? Number(runRecord.wrongCount ?? 0) : 0;
    const blank = runRecord ? Number(runRecord.blankCount ?? Math.max(0, total - correct - wrong)) : Math.max(0, total - correct);
    const pct = runRecord && typeof runRecord.accuracy === "number"
      ? runRecord.accuracy
      : total > 0
        ? Math.round((correct / total) * 100)
        : 0;
    const missedItems = runRecord && Array.isArray(runRecord.missed) ? runRecord.missed : [];

    document.getElementById("sum-score").textContent = `${correct} / ${total}`;
    document.getElementById("sum-accuracy").textContent = `${pct}%`;
    document.getElementById("sum-breakdown").textContent = `${correct}C · ${wrong}W · ${blank}B`;
    document.getElementById("sum-time").textContent = formatTime(state.secondsElapsed);

    const missedList = document.getElementById("missed-list");
    missedList.replaceChildren();

    if (missedItems.length === 0) {
      const cleanItem = document.createElement("li");
      cleanItem.textContent = "Zero missed or blank items—clean sweep!";
      missedList.appendChild(cleanItem);
    } else {
      missedItems.forEach((item) => {
        const li = document.createElement("li");
        const statusTag = document.createElement("span");
        statusTag.className = "status-pill";
        statusTag.textContent = item.status === "blank" ? "Blank" : "Wrong";

        const promptStrong = document.createElement("strong");
        promptStrong.textContent = ` ${String(item.prompt ?? "")}`;
        const userEm = document.createElement("em");
        userEm.textContent = String(item.userAnswer ?? "(Blank)");
        const correctStrong = document.createElement("strong");
        correctStrong.textContent = String(item.correctAnswer ?? "");

        li.append(
          statusTag,
          promptStrong,
          document.createElement("br"),
          document.createTextNode("Your answer: "),
          userEm,
          document.createTextNode(" • Correct: "),
          correctStrong
        );
        if (item.rationale) {
          const ratP = document.createElement("div");
          ratP.className = "helper-note";
          ratP.textContent = String(item.rationale);
          li.appendChild(ratP);
        }
        missedList.appendChild(li);
      });
    }

    switchView("summary");

    if (options.autoSubmitted) {
      alert("Time is up! Your Exam Simulation run was automatically submitted and saved.");
    }
  }

  // ---------------------------------------------------------------------------
  // History & Exports
  // ---------------------------------------------------------------------------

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
      const breakdownText =
        typeof run.blankCount === "number"
          ? ` • ${run.correctCount ?? score} correct, ${run.wrongCount ?? 0} wrong, ${run.blankCount} blank`
          : "";
      meta.textContent = `Time: ${timeLabel} • ${dateLabel}${breakdownText}`;

      card.append(head, meta);

      if (missedItems.length > 0) {
        const details = document.createElement("details");
        details.className = "history-missed-details";
        const summary = document.createElement("summary");
        summary.textContent = `Review Items (${missedItems.length})`;
        const ul = document.createElement("ul");

        missedItems.forEach((m) => {
          const li = document.createElement("li");
          const promptStrong = document.createElement("strong");
          promptStrong.textContent = String(m.prompt ?? "");
          const userEm = document.createElement("em");
          userEm.textContent = String(m.userAnswer ?? "(Blank)");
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
    const confirmed = window.confirm(`Clear all saved past runs from ${storageLabel}? This cannot be undone.`);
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
    return `"${String(value ?? "").replace(/"/g, '""')}"`;
  }

  exportJsonBtn.addEventListener("click", () => {
    const payload = JSON.stringify(
      { exportType: "quizite-summary", restorableBackup: false, runs: state.pastRuns },
      null,
      2
    );
    triggerDownload("quizite-summary-runs.json", "application/json;charset=utf-8", payload);
  });

  exportCsvBtn.addEventListener("click", () => {
    const headers = [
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
      "secondsElapsed"
    ];
    const rows = state.pastRuns.map((run) => {
      const total = Number(run.total || 0);
      const score = Number(run.score || 0);
      const pct = typeof run.accuracy === "number" ? run.accuracy : total > 0 ? Math.round((score / total) * 100) : 0;
      return [
        escapeCsvCell(run.recordedAt || ""),
        escapeCsvCell(run.mode || "practice"),
        escapeCsvCell(run.bankId || "sp301"),
        escapeCsvCell(run.topic || "all"),
        escapeCsvCell(score),
        escapeCsvCell(total),
        escapeCsvCell(run.correctCount ?? score),
        escapeCsvCell(run.wrongCount ?? 0),
        escapeCsvCell(run.blankCount ?? 0),
        escapeCsvCell(pct),
        escapeCsvCell(Number(run.secondsElapsed || 0))
      ].join(",");
    });
    triggerDownload("quizite-summary-runs.csv", "text/csv;charset=utf-8", [headers.join(","), ...rows].join("\n"));
  });

  refreshHistoryBtn.addEventListener("click", loadPastRuns);
  viewHistoryBtn.addEventListener("click", () => switchView("history"));

  document.getElementById("replay-btn").addEventListener("click", () => {
    executeStartRequest({
      mode: state.mode,
      bankId: state.bankId,
      topic: state.topic,
      type: state.type,
      quickReview: state.quickReview
    });
  });

  document.getElementById("back-hero-btn").addEventListener("click", () => {
    stopTimer();
    resetTimerStyles();
    switchView("hero");
  });

  // ---------------------------------------------------------------------------
  // Keyboard Accessibility & Shortcut Guards (S23 / T28)
  // ---------------------------------------------------------------------------

  const KEY_TO_INDEX = { "1": 0, q: 0, "2": 1, w: 1, "3": 2, e: 2, "4": 3, r: 3 };

  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape") {
      if (!previewModal.classList.contains("is-hidden")) {
        event.preventDefault();
        closePreviewModal();
        return;
      }
      if (!finishModal.classList.contains("is-hidden")) {
        event.preventDefault();
        closeFinishModal();
        return;
      }
    }

    if (isAnyModalOpen() || isTypingElement(document.activeElement)) return;
    if (views.stage.classList.contains("is-hidden")) return;

    const q = state.questions[state.currentIndex];
    if (!q || q.isLocked || state.isSubmitting) return;

    if (q.type === "mcq") {
      const key = event.key.toLowerCase();
      if (Object.prototype.hasOwnProperty.call(KEY_TO_INDEX, key)) {
        const idx = KEY_TO_INDEX[key];
        const choices = q.choices || [];
        if (idx < choices.length) {
          event.preventDefault();
          selectOption(idx, choices[idx].id || null);
        }
      } else if (event.key === "Enter" && state.selectedOptionIndex !== null) {
        event.preventDefault();
        submitGradeRequest({
          attemptId: state.attemptId,
          attemptItemId: q.attemptItemId,
          questionId: q.id,
          choiceId: state.selectedChoiceId,
          selectedIndex: state.selectedOptionIndex
        });
      }
    }
  });

  // Initial load sequence
  (async function boot() {
    await loadPreferences();
    await loadLibraryBanks();
    await refreshEligibilityCount();
    await checkForActiveAttempt();
  })();
});