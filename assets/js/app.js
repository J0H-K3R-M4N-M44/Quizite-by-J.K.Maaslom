document.addEventListener("DOMContentLoaded", () => {
  const client = window.QuiziteClient;
  const runtime = client.getRuntime();
  const capabilities = runtime.capabilities || {};
  const storageLabel = capabilities.storageLabel || "SQLite v1 local store";
  const authoringSupported = capabilities.authoringSupported !== false;
  const backupSupported = capabilities.backupSupported !== false;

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
    flaggedCount: 0,
    selectedOptionIndex: null,
    selectedChoiceId: null,
    isSubmitting: false,
    awaitingIdConfirmation: false,
    confirmIdentification: true,
    examSecondsPerQuestion: DEFAULT_EXAM_SECONDS_PER_QUESTION,
    secondsElapsed: 0,
    remainingSeconds: 0,
    deadlineAt: null,
    examTotalSeconds: null,
    serverClockOffsetMs: 0,
    lastTimerMilestone: null,
    timerId: null,
    isAutoSubmitting: false,
    navFilter: "all",
    resumableAttempt: null,
    pendingSave: null,
    staleConflict: null,
    finishOperationId: null,
    pastRuns: [],
    historyFilters: { bankId: "all", mode: "all", dateFrom: "", dateTo: "" },
    selectedHistoryIds: new Set(),
    pendingDeleteRequest: null,
    pendingRestoreRaw: null,
    pendingRestoreFilename: "",
    pendingRestorePreview: null,
    lastSummaryRun: null,
    selectedDetailRun: null,
    pendingRetrySourceId: null,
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

  function createOperationId(prefix = "op") {
    if (window.crypto && typeof window.crypto.randomUUID === "function") {
      return `${prefix}-${window.crypto.randomUUID()}`;
    }
    return `${prefix}-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
  }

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
    history: document.getElementById("history-view"),
    data: document.getElementById("data-view")
  };

  // Top bar stats
  const statMode = document.getElementById("stat-mode");
  const statProgress = document.getElementById("stat-progress");
  const statScore = document.getElementById("stat-score");
  const statFlagged = document.getElementById("stat-flagged");
  const statTimer = document.getElementById("stat-timer");
  const timerBanner = document.getElementById("timer-banner");
  const timerBannerText = document.getElementById("timer-banner-text");

  // Setup & Hero
  const runtimeModeNotice = document.getElementById("runtime-mode-notice");
  const resumeActiveBanner = document.getElementById("resume-active-banner");
  const resumeActiveDetails = document.getElementById("resume-active-details");
  const resumeActiveBtn = document.getElementById("resume-active-btn");
  const abandonActiveBtn = document.getElementById("abandon-active-btn");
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
  const navFilterBar = document.getElementById("nav-filter-bar");
  const itemNavigator = document.getElementById("item-navigator");
  const qTopic = document.getElementById("q-topic");
  const qType = document.getElementById("q-type");
  const qLockedBadge = document.getElementById("q-locked-badge");
  const flagQuestionBtn = document.getElementById("flag-question-btn");
  const saveStatusBar = document.getElementById("save-status-bar");
  const saveStatusText = document.getElementById("save-status-text");
  const retrySaveBtn = document.getElementById("retry-save-btn");
  const conflictBanner = document.getElementById("conflict-banner");
  const conflictDetails = document.getElementById("conflict-details");
  const conflictKeepConfirmedBtn = document.getElementById("conflict-keep-confirmed-btn");
  const conflictOverwriteBtn = document.getElementById("conflict-overwrite-btn");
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
  const prevQuestionBtn = document.getElementById("prev-question-btn");
  const skipQuestionBtn = document.getElementById("skip-question-btn");
  const finishEarlyBtn = document.getElementById("finish-early-btn");
  const feedbackDrawer = document.getElementById("feedback-drawer");
  const feedbackStatus = document.getElementById("feedback-status");
  const feedbackCorrectAnswer = document.getElementById("feedback-correct-answer");
  const feedbackRationale = document.getElementById("feedback-rationale");
  const nextQuestionBtn = document.getElementById("next-question-btn");

  // Summary
  const summaryEyebrow = document.getElementById("summary-eyebrow");
  const summaryExpiredBanner = document.getElementById("summary-expired-banner");
  const summaryExpiredText = document.getElementById("summary-expired-text");
  const summaryRetryBtn = document.getElementById("summary-retry-btn");
  const summaryExportJsonBtn = document.getElementById("summary-export-json-btn");
  const summaryExportCsvBtn = document.getElementById("summary-export-csv-btn");

  // History & Pinned Result Detail (B13 / B14)
  const historyListPanel = document.getElementById("history-list-panel");
  const historyDetailPanel = document.getElementById("history-detail-panel");
  const historyBankFilter = document.getElementById("history-bank-filter");
  const historyModeFilter = document.getElementById("history-mode-filter");
  const historyDateFrom = document.getElementById("history-date-from");
  const historyDateTo = document.getElementById("history-date-to");
  const historyResetFiltersBtn = document.getElementById("history-reset-filters-btn");
  const historyList = document.getElementById("history-list");
  const historyStatusNote = document.getElementById("history-status-note");
  const refreshHistoryBtn = document.getElementById("refresh-history-btn");
  const clearHistoryBtn = document.getElementById("clear-history-btn");
  const exportJsonBtn = document.getElementById("export-json-btn");
  const exportCsvBtn = document.getElementById("export-csv-btn");
  const viewHistoryBtn = document.getElementById("view-history-btn");

  const backToHistoryListBtn = document.getElementById("back-to-history-list-btn");
  const detailResultHeading = document.getElementById("detail-result-heading");
  const detailResultMeta = document.getElementById("detail-result-meta");
  const detailRetryBtn = document.getElementById("detail-retry-btn");
  const detailExportJsonBtn = document.getElementById("detail-export-json-btn");
  const detailExportCsvBtn = document.getElementById("detail-export-csv-btn");
  const detailScore = document.getElementById("detail-score");
  const detailAccuracy = document.getElementById("detail-accuracy");
  const detailBreakdown = document.getElementById("detail-breakdown");
  const detailTime = document.getElementById("detail-time");
  const detailRetriesBanner = document.getElementById("detail-retries-banner");
  const detailRetriesText = document.getElementById("detail-retries-text");
  const detailItemsList = document.getElementById("detail-items-list");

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

  const abandonModal = document.getElementById("abandon-modal");
  const abandonCancelBtn = document.getElementById("abandon-cancel-btn");
  const abandonConfirmBtn = document.getElementById("abandon-confirm-btn");

  const retryModal = document.getElementById("retry-modal");
  const retryModalSummary = document.getElementById("retry-modal-summary");
  const retryModalExclusions = document.getElementById("retry-modal-exclusions");
  const retryExclusionList = document.getElementById("retry-exclusion-list");
  const retryModalEdits = document.getElementById("retry-modal-edits");
  const retryPolicyNote = document.getElementById("retry-policy-note");
  const retryEditedList = document.getElementById("retry-edited-list");
  const retryCancelBtn = document.getElementById("retry-cancel-btn");
  const retryOpenLibraryBtn = document.getElementById("retry-open-library-btn");
  const retryConfirmBtn = document.getElementById("retry-confirm-btn");

  // Scoped History Deletion (B16 / S21 / T25)
  const historySelectedCount = document.getElementById("history-selected-count");
  const historySelectVisibleBtn = document.getElementById("history-select-visible-btn");
  const historyClearSelectionBtn = document.getElementById("history-clear-selection-btn");
  const deleteSelectedHistoryBtn = document.getElementById("delete-selected-history-btn");
  const deleteFilteredHistoryBtn = document.getElementById("delete-filtered-history-btn");
  const deleteHistoryModal = document.getElementById("delete-history-modal");
  const deleteModalSummary = document.getElementById("delete-modal-summary");
  const deleteModalGuarantee = document.getElementById("delete-modal-guarantee");
  const deleteModalList = document.getElementById("delete-modal-list");
  const deleteModalError = document.getElementById("delete-modal-error");
  const deleteModalErrorText = document.getElementById("delete-modal-error-text");
  const deleteHistoryCancelBtn = document.getElementById("delete-history-cancel-btn");
  const deleteHistoryConfirmBtn = document.getElementById("delete-history-confirm-btn");

  // Backup, Restore & Data Integrity View (B15 / B17)
  const refreshDataStatusBtn = document.getElementById("refresh-data-status-btn");
  const dataStatusNote = document.getElementById("data-status-note");
  const dataBanksCount = document.getElementById("data-banks-count");
  const dataQuestionsCount = document.getElementById("data-questions-count");
  const dataResultsCount = document.getElementById("data-results-count");
  const dataConflictsCount = document.getElementById("data-conflicts-count");
  const downloadBackupBtn = document.getElementById("download-backup-btn");
  const restoreFileInput = document.getElementById("restore-file-input");
  const previewRestoreBtn = document.getElementById("preview-restore-btn");
  const restoreErrorBanner = document.getElementById("restore-error-banner");
  const restoreErrorText = document.getElementById("restore-error-text");
  const restorePreviewBox = document.getElementById("restore-preview-box");
  const restorePreviewMeta = document.getElementById("restore-preview-meta");
  const restorePreviewCounts = document.getElementById("restore-preview-counts");
  const restoreCancelBtn = document.getElementById("restore-cancel-btn");
  const restoreConfirmBtn = document.getElementById("restore-confirm-btn");
  const dataConflictsList = document.getElementById("data-conflicts-list");
  const dataLegacySummariesList = document.getElementById("data-legacy-summaries-list");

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
  if (!backupSupported && downloadBackupBtn) {
    downloadBackupBtn.disabled = true;
  }

  function isTypingElement(el) {
    if (!el) return false;
    const tag = el.tagName;
    return tag === "INPUT" || tag === "TEXTAREA" || tag === "SELECT" || el.isContentEditable;
  }

  function isAnyModalOpen() {
    return (
      !previewModal.classList.contains("is-hidden") ||
      !finishModal.classList.contains("is-hidden") ||
      !abandonModal.classList.contains("is-hidden") ||
      !retryModal.classList.contains("is-hidden") ||
      (deleteHistoryModal && !deleteHistoryModal.classList.contains("is-hidden"))
    );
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
    } else if (viewName === "data") {
      loadWorkspaceDataStatus();
    } else if (viewName === "hero") {
      refreshEligibilityCount();
      checkForActiveAttempt();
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

    // Keep History bank filter in sync while preserving selected value (T20)
    if (historyBankFilter) {
      const prevHistBank = state.historyFilters.bankId || historyBankFilter.value || "all";
      historyBankFilter.replaceChildren();
      const allHistOpt = document.createElement("option");
      allHistOpt.value = "all";
      allHistOpt.textContent = "All Banks";
      historyBankFilter.appendChild(allHistOpt);
      state.banks.forEach((bank) => {
        const opt = document.createElement("option");
        opt.value = bank.id;
        opt.textContent = bank.title;
        historyBankFilter.appendChild(opt);
      });
      if (Array.from(historyBankFilter.options).some((o) => o.value === prevHistBank)) {
        historyBankFilter.value = prevHistBank;
      }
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
  // Timers & Active Study Stage (B08–B12)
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

  function syncServerClock(serverNowIso) {
    if (!serverNowIso) return;
    const serverMs = Date.parse(serverNowIso);
    if (Number.isFinite(serverMs)) {
      state.serverClockOffsetMs = serverMs - Date.now();
    }
  }

  function computeServerNowMs() {
    return Date.now() + (Number.isFinite(state.serverClockOffsetMs) ? state.serverClockOffsetMs : 0);
  }

  function computeExamRemainingSeconds() {
    if (state.mode !== "exam" || !state.deadlineAt) {
      return Math.max(0, state.remainingSeconds);
    }
    const deadlineMs = Date.parse(state.deadlineAt);
    if (!Number.isFinite(deadlineMs)) {
      return Math.max(0, state.remainingSeconds);
    }
    return Math.max(0, Math.floor((deadlineMs - computeServerNowMs()) / 1000));
  }

  function resetTimerStyles() {
    statTimer.classList.remove("is-warning", "is-critical");
    timerBanner.classList.add("is-hidden");
    timerBanner.classList.remove("is-critical");
    state.lastTimerMilestone = null;
  }

  function updateExamTimerVisuals() {
    if (state.mode !== "exam") {
      statTimer.textContent = formatTime(state.secondsElapsed);
      resetTimerStyles();
      return;
    }

    const rem = computeExamRemainingSeconds();
    state.remainingSeconds = rem;
    if (state.examTotalSeconds) {
      state.secondsElapsed = Math.max(0, state.examTotalSeconds - rem);
    }
    statTimer.textContent = `Left ${formatTime(rem)}`;

    // Announce only milestone warnings to screen readers so ticks never drown out the question (T29)
    if (rem <= 5) {
      statTimer.classList.remove("is-warning");
      statTimer.classList.add("is-critical");
      timerBanner.classList.remove("is-hidden");
      timerBanner.classList.add("is-critical");
      if (state.lastTimerMilestone !== "5s") {
        state.lastTimerMilestone = "5s";
        timerBannerText.textContent = `Final seconds: ${rem}s remaining before auto-submit.`;
      }
    } else if (rem <= EXAM_WARNING_THRESHOLD_SEC) {
      statTimer.classList.remove("is-critical");
      statTimer.classList.add("is-warning");
      timerBanner.classList.remove("is-hidden");
      timerBanner.classList.remove("is-critical");
      if (state.lastTimerMilestone !== "15s") {
        state.lastTimerMilestone = "15s";
        timerBannerText.textContent = `Time warning: ${rem}s remaining in Exam Simulation.`;
      }
    } else if (rem <= 60) {
      statTimer.classList.remove("is-critical");
      statTimer.classList.add("is-warning");
      timerBanner.classList.remove("is-hidden");
      timerBanner.classList.remove("is-critical");
      if (state.lastTimerMilestone !== "60s") {
        state.lastTimerMilestone = "60s";
        timerBannerText.textContent = "One minute remaining in Exam Simulation.";
      }
    } else {
      resetTimerStyles();
    }
  }

  function checkExamExpiryTick() {
    if (state.mode !== "exam" || !state.attemptId) return;
    updateExamTimerVisuals();
    if (state.remainingSeconds <= 0 && !state.isAutoSubmitting) {
      state.isAutoSubmitting = true;
      stopTimer();
      // Expiry overrides any open Finish/Abandon confirmation modal (S12 / T12)
      finishModal.classList.add("is-hidden");
      abandonModal.classList.add("is-hidden");
      conflictBanner.classList.add("is-hidden");
      finalizeSession({ autoSubmitted: true });
    }
  }

  function startTimer(questionCount, initialElapsed = 0) {
    stopTimer();
    resetTimerStyles();
    state.secondsElapsed = Math.max(0, initialElapsed);
    state.isAutoSubmitting = false;

    if (state.mode === "exam") {
      if (!state.deadlineAt) {
        const perQuestion = Number(state.examSecondsPerQuestion) || DEFAULT_EXAM_SECONDS_PER_QUESTION;
        const totalSecs = Math.max(15, questionCount * perQuestion);
        state.examTotalSeconds = totalSecs;
        state.deadlineAt = new Date(computeServerNowMs() + Math.max(0, totalSecs - state.secondsElapsed) * 1000).toISOString();
      }
      checkExamExpiryTick();
      state.timerId = setInterval(checkExamExpiryTick, 1000);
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

  document.addEventListener("visibilitychange", () => {
    if (!document.hidden && state.mode === "exam" && state.attemptId) {
      checkExamExpiryTick();
    }
  });

  // Save Status & Stale Conflict UI Helpers (B10 / S15 / T15 / T17 / T29)
  function hideSaveStatus() {
    saveStatusBar.classList.add("is-hidden");
    saveStatusBar.classList.remove("is-saved", "is-failed");
    retrySaveBtn.classList.add("is-hidden");
    saveStatusText.textContent = "";
  }

  function setSaveStatus(kind, message, showRetry = false) {
    saveStatusBar.classList.remove("is-hidden", "is-saved", "is-failed");
    if (kind === "saved") saveStatusBar.classList.add("is-saved");
    if (kind === "failed") saveStatusBar.classList.add("is-failed");
    saveStatusText.textContent = message;
    retrySaveBtn.classList.toggle("is-hidden", !showRetry);
  }

  function clearConflictBanner() {
    state.staleConflict = null;
    conflictBanner.classList.add("is-hidden");
    conflictDetails.textContent = "";
  }

  function showConflictBanner(conflict) {
    state.staleConflict = conflict;
    const confirmedLabel = conflict.confirmedResponse?.label || "(Blank)";
    conflictDetails.textContent =
      `Confirmed in another tab (v${conflict.confirmedVersion}): "${confirmedLabel}". ` +
      `Your unsaved draft: "${conflict.draftLabel}". Choose which answer to keep.`;
    conflictBanner.classList.remove("is-hidden");
  }

  function getConfirmedLabelForQuestion(q) {
    if (!q || !q.isAnswered) return "(Blank)";
    if (q.type === "mcq") {
      const match = (q.choices || []).find((c) => c.id === q.selectedChoiceId);
      if (match) return match.text;
      if (typeof q.selectedIndex === "number" && q.options && q.options[q.selectedIndex]) {
        return q.options[q.selectedIndex];
      }
      return "(Saved choice)";
    }
    return q.answerText || "(Blank)";
  }

  function hydrateAttemptIntoState(data) {
    if (data.preferences) {
      applyPreferencesToUi(data.preferences);
    }
    syncServerClock(data.serverNow);

    state.attemptId = data.attemptId || null;
    state.mode = data.mode || "practice";
    state.bankId = data.bankId || "sp301";
    state.topic = data.topic || "all";
    state.type = data.type || "all";
    state.quickReview = Boolean(data.quickReview);
    state.questions = Array.isArray(data.questions) ? data.questions : [];
    state.score = state.mode === "exam" ? 0 : Number(data.score || 0);
    state.total = Number(data.total || state.questions.length);
    state.answeredCount = Number(data.answeredCount || 0);
    state.flaggedCount = Number(data.flaggedCount ?? state.questions.filter((q) => q.isFlagged).length);
    state.deadlineAt = data.deadlineAt || null;
    state.examTotalSeconds = data.examTotalSeconds ? Number(data.examTotalSeconds) : null;
    state.remainingSeconds = typeof data.remainingSeconds === "number" ? data.remainingSeconds : 0;
    state.navFilter = "all";
    state.pendingSave = null;
    state.staleConflict = null;
    state.finishOperationId = createOperationId("fin");
    state.resumableAttempt = null;
    state.isSubmitting = false;

    const firstUnanswered = state.questions.findIndex((q) => !q.isAnswered);
    state.currentIndex = firstUnanswered >= 0 ? firstUnanswered : 0;

    const modeText = state.quickReview
      ? "Quick Review"
      : state.mode === "exam"
        ? "Exam Sim"
        : "Practice";
    statMode.textContent = state.topic === "missed" ? `Mode: ${modeText} (Missed)` : `Mode: ${modeText}`;

    const initialElapsed = data.startedAt
      ? Math.max(0, Math.floor((computeServerNowMs() - Date.parse(data.startedAt)) / 1000))
      : 0;

    resumeActiveBanner.classList.add("is-hidden");
    hideSaveStatus();
    clearConflictBanner();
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
      if (res && res.ok && res.expiredAttempt && res.expiredAttempt.run) {
        // Exam expired while page was closed: open single finalized result directly (S16 / T19)
        state.resumableAttempt = null;
        resumeActiveBanner.classList.add("is-hidden");
        await loadPastRuns();
        renderSummaryResult(res.expiredAttempt.run, { autoExpiredOnReopen: true });
        return;
      }
      if (res && res.ok && res.activeAttempt && res.activeAttempt.status === "active") {
        const a = res.activeAttempt;
        state.resumableAttempt = a;
        const flagInfo = a.flaggedCount ? ` • ${a.flaggedCount} flagged` : "";
        const deadlineInfo =
          a.mode === "exam" && typeof a.remainingSeconds === "number"
            ? ` • ${formatTime(a.remainingSeconds)} left (fixed deadline)`
            : "";
        resumeActiveDetails.textContent =
          `${a.mode === "exam" ? "Exam Sim" : "Practice"} • ${a.answeredCount} / ${a.total} confirmed${flagInfo}${deadlineInfo}`;
        resumeActiveBanner.classList.remove("is-hidden");
        resumeActiveBtn.onclick = () => hydrateAttemptIntoState(a);
      } else {
        state.resumableAttempt = null;
        resumeActiveBanner.classList.add("is-hidden");
      }
    } catch {
      // Ignore offline/unavailable active attempt check
    }
  }

  // Guarded "Start Over" Modal (S16 / T18 — Cancel preserves active progress)
  function openAbandonModal(triggerEl) {
    state.lastFocusedBeforeModal = triggerEl || document.activeElement;
    abandonModal.classList.remove("is-hidden");
    abandonCancelBtn.focus();
  }

  function closeAbandonModal() {
    abandonModal.classList.add("is-hidden");
    if (state.lastFocusedBeforeModal && typeof state.lastFocusedBeforeModal.focus === "function") {
      state.lastFocusedBeforeModal.focus();
    }
  }

  abandonActiveBtn.addEventListener("click", () => {
    if (!state.resumableAttempt) return;
    openAbandonModal(abandonActiveBtn);
  });
  abandonCancelBtn.addEventListener("click", closeAbandonModal);
  abandonConfirmBtn.addEventListener("click", async () => {
    abandonModal.classList.add("is-hidden");
    const targetId = state.resumableAttempt?.attemptId;
    if (!targetId) return;
    try {
      const res = await client.abandonAttempt(targetId);
      state.resumableAttempt = null;
      resumeActiveBanner.classList.add("is-hidden");
      if (res && res.expired && res.run) {
        await loadPastRuns();
        renderSummaryResult(res.run, { autoExpiredOnReopen: true });
      }
    } catch (err) {
      alert(`Could not discard session: ${err.message}`);
    }
  });

  function updateTopStats() {
    const total = state.total || state.questions.length;
    const current = total > 0 ? Math.min(state.currentIndex + 1, total) : 0;
    const isExam = state.mode === "exam";
    statProgress.textContent = `Item ${current} / ${total}`;

    // Strict live Exam privacy: hide running score during active Exam (S10 / S24 / T10 / T30)
    statScore.classList.toggle("is-hidden", isExam);
    statFlagged.classList.toggle("is-hidden", !isExam);
    if (!isExam) {
      statScore.textContent = `Score: ${state.score}`;
    } else {
      statFlagged.textContent = `Flagged: ${state.flaggedCount}`;
    }
  }

  function updateNavFilterButtons() {
    const isExam = state.mode === "exam";
    navFilterBar.classList.toggle("is-hidden", !isExam);
    if (!isExam) return;

    const total = state.questions.length;
    const unanswered = state.questions.filter((q) => !q.isAnswered).length;
    const flagged = state.questions.filter((q) => q.isFlagged).length;

    navFilterBar.querySelectorAll(".nav-filter-btn").forEach((btn) => {
      const filter = btn.dataset.navFilter;
      const active = filter === state.navFilter;
      btn.classList.toggle("is-active", active);
      btn.setAttribute("aria-pressed", String(active));
      if (filter === "all") btn.textContent = `All (${total})`;
      if (filter === "unanswered") btn.textContent = `Unanswered (${unanswered})`;
      if (filter === "flagged") btn.textContent = `Flagged ⚑ (${flagged})`;
    });
  }

  navFilterBar.addEventListener("click", (event) => {
    const btn = event.target.closest(".nav-filter-btn");
    if (!btn) return;
    state.navFilter = btn.dataset.navFilter || "all";
    renderItemNavigator();
  });

  function renderItemNavigator() {
    updateNavFilterButtons();
    itemNavigator.replaceChildren();
    const isExam = state.mode === "exam";

    state.questions.forEach((q, idx) => {
      if (isExam) {
        if (state.navFilter === "unanswered" && q.isAnswered) return;
        if (state.navFilter === "flagged" && !q.isFlagged) return;
      }

      const pill = document.createElement("button");
      pill.type = "button";
      pill.className = "nav-pill";
      let stateWord = "Unanswered";
      if (idx === state.currentIndex) {
        pill.classList.add("is-current");
        pill.setAttribute("aria-current", "step");
      }
      if (!isExam && q.feedback) {
        if (q.feedback.isCorrect) {
          pill.classList.add("is-correct");
          stateWord = "Correct";
        } else {
          pill.classList.add("is-incorrect");
          stateWord = "Incorrect";
        }
      } else if (q.isAnswered) {
        pill.classList.add("is-answered");
        stateWord = "Saved";
      }
      if (q.isFlagged) {
        pill.classList.add("is-flagged");
        stateWord += ", Flagged";
      }

      pill.textContent = q.isFlagged ? `${idx + 1} ⚑` : String(idx + 1);
      pill.setAttribute("aria-label", `Question ${idx + 1}: ${stateWord}`);
      pill.addEventListener("click", () => {
        state.currentIndex = idx;
        renderQuestion();
      });
      itemNavigator.appendChild(pill);
    });
  }

  function renderFlagButton(q) {
    const flagged = Boolean(q && q.isFlagged);
    flagQuestionBtn.classList.toggle("is-flagged", flagged);
    flagQuestionBtn.setAttribute("aria-pressed", String(flagged));
    flagQuestionBtn.textContent = flagged ? "⚑ Flagged" : "⚑ Flag for Review";
  }

  function renderQuestion() {
    const q = state.questions[state.currentIndex];
    if (!q) return;

    const isExam = state.mode === "exam";
    const pendingForThisItem =
      state.pendingSave && state.pendingSave.attemptItemId === q.attemptItemId ? state.pendingSave : null;
    const conflictForThisItem =
      state.staleConflict && state.staleConflict.attemptItemId === q.attemptItemId ? state.staleConflict : null;

    if (pendingForThisItem) {
      state.selectedOptionIndex = pendingForThisItem.draftIndex;
      state.selectedChoiceId = pendingForThisItem.draftChoiceId;
    } else if (conflictForThisItem) {
      state.selectedOptionIndex = conflictForThisItem.draftIndex;
      state.selectedChoiceId = conflictForThisItem.draftChoiceId;
    } else {
      state.selectedOptionIndex = typeof q.selectedIndex === "number" ? q.selectedIndex : null;
      state.selectedChoiceId = q.selectedChoiceId || null;
    }

    state.isSubmitting = false;
    state.awaitingIdConfirmation = false;

    renderItemNavigator();
    renderFlagButton(q);

    qTopic.textContent = q.topic || "General";
    qType.textContent = q.type === "mcq" ? "Multiple Choice" : "Identification";
    qLockedBadge.classList.toggle("is-hidden", !q.isLocked);
    qPrompt.textContent = q.prompt;

    confirmBanner.classList.add("is-hidden");
    feedbackDrawer.classList.add("is-hidden");
    feedbackDrawer.classList.remove("is-wrong");

    if (conflictForThisItem) {
      showConflictBanner(conflictForThisItem);
    } else {
      conflictBanner.classList.add("is-hidden");
    }

    if (pendingForThisItem) {
      const prevLabel = getConfirmedLabelForQuestion(q);
      setSaveStatus(
        "failed",
        `Answer not saved (${pendingForThisItem.errorMessage || "local service unreachable"}). ` +
          `Your draft is retained; confirmed value remains: ${prevLabel}.`,
        true
      );
    } else if (q.isAnswered) {
      const revLabel = q.responseVersion ? ` (v${q.responseVersion})` : "";
      setSaveStatus("saved", `Saved locally${revLabel}`, false);
    } else {
      hideSaveStatus();
    }

    const locked = Boolean(q.isLocked);
    submitAnswerBtn.classList.toggle("is-hidden", locked);
    submitAnswerBtn.disabled = locked;
    submitAnswerBtn.textContent = isExam
      ? q.isAnswered
        ? "Update Saved Answer"
        : "Save Answer"
      : "Check Answer";

    prevQuestionBtn.classList.toggle("is-hidden", !isExam || state.currentIndex === 0);
    skipQuestionBtn.textContent = isExam
      ? state.currentIndex + 1 < state.questions.length
        ? "Next →"
        : "Review Unanswered"
      : "Skip for Now";

    if (q.type === "mcq") {
      optionsContainer.classList.remove("is-hidden");
      identificationContainer.classList.add("is-hidden");
      optionsContainer.replaceChildren();

      const choices =
        Array.isArray(q.choices) && q.choices.length > 0
          ? q.choices
          : (q.options || []).map((text, idx) => ({ id: null, text, idx }));

      choices.forEach((choice, idx) => {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "option-card";
        btn.dataset.index = String(idx);
        if (choice.id) btn.dataset.choiceId = choice.id;
        btn.disabled = locked;

        const isSelected =
          (choice.id && choice.id === state.selectedChoiceId) || idx === state.selectedOptionIndex;
        btn.setAttribute("role", "radio");
        btn.setAttribute("aria-checked", String(Boolean(isSelected)));
        if (isSelected) btn.classList.add("is-selected");

        // Never highlight keys in Exam mode (S10 / S24)
        if (!isExam && locked && q.feedback) {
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
      const draftVal = pendingForThisItem
        ? pendingForThisItem.draftText
        : conflictForThisItem
          ? conflictForThisItem.draftText
          : q.answerText || "";
      identificationInput.value = draftVal || "";
      identificationInput.disabled = locked;
      idRuleHint.textContent = q.caseSensitive
        ? "Strict case-sensitive matching (exact capitalization required unless an alias matches)"
        : "Case-insensitive matching (outer/repeated spaces normalized)";
      if (!locked) identificationInput.focus();
    }

    if (!isExam && locked && q.feedback) {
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
    if (state.mode === "exam") return;
    if (fb.isCorrect) {
      feedbackStatus.textContent = "✓ Correct (Locked)";
      feedbackDrawer.classList.remove("is-wrong");
    } else {
      feedbackStatus.textContent = "✕ Incorrect (Locked)";
      feedbackDrawer.classList.add("is-wrong");
    }
    const aliasText =
      Array.isArray(fb.acceptedAliases) && fb.acceptedAliases.length > 0
        ? ` (Aliases: ${fb.acceptedAliases.join(", ")})`
        : "";
    feedbackCorrectAnswer.textContent = `Answer: ${fb.correctAnswer || ""}${aliasText}`;
    feedbackRationale.textContent = fb.rationale || "";
    feedbackDrawer.classList.remove("is-hidden");
  }

  flagQuestionBtn.addEventListener("click", async () => {
    const q = state.questions[state.currentIndex];
    if (!q || !state.attemptId) return;
    const nextFlag = !q.isFlagged;
    flagQuestionBtn.disabled = true;
    try {
      const res = await client.toggleFlag({
        attemptId: state.attemptId,
        attemptItemId: q.attemptItemId,
        questionId: q.id,
        isFlagged: nextFlag,
        operationId: createOperationId("flg")
      });
      syncServerClock(res.serverNow);
      q.isFlagged = Boolean(res.isFlagged);
      state.flaggedCount = Number(res.flaggedCount ?? state.questions.filter((item) => item.isFlagged).length);
      renderFlagButton(q);
      renderItemNavigator();
      updateTopStats();
    } catch (error) {
      if ((error.code === "ATTEMPT_EXPIRED" || error.code === "ATTEMPT_CLOSED") && error.data?.run) {
        handleServerClosedError(error.data.run, error.code === "ATTEMPT_EXPIRED");
        return;
      }
      setSaveStatus("failed", `Flag not saved (${error.message}). Try again.`, false);
    } finally {
      flagQuestionBtn.disabled = false;
    }
  });

  function buildAnswerSubmitPayload(q, override = {}) {
    const opId = override.operationId || createOperationId("ans");
    const expectedVersion =
      typeof override.expectedVersion === "number"
        ? override.expectedVersion
        : Number(q.responseVersion || 0);

    if (q.type === "mcq") {
      const chosenObj = (q.choices || []).find((c, i) =>
        state.selectedChoiceId ? c.id === state.selectedChoiceId : i === state.selectedOptionIndex
      );
      return {
        payload: {
          attemptId: state.attemptId,
          attemptItemId: q.attemptItemId,
          questionId: q.id,
          choiceId: state.selectedChoiceId,
          selectedIndex: state.selectedOptionIndex,
          expectedVersion,
          operationId: opId
        },
        draftLabel: chosenObj ? chosenObj.text : "(Selected option)",
        draftIndex: state.selectedOptionIndex,
        draftChoiceId: state.selectedChoiceId,
        draftText: null
      };
    }

    const rawValue = identificationInput.value.trim();
    return {
      payload: {
        attemptId: state.attemptId,
        attemptItemId: q.attemptItemId,
        questionId: q.id,
        answerText: rawValue,
        expectedVersion,
        operationId: opId
      },
      draftLabel: rawValue,
      draftIndex: null,
      draftChoiceId: null,
      draftText: rawValue
    };
  }

  answerForm.addEventListener("submit", (event) => {
    event.preventDefault();
    const q = state.questions[state.currentIndex];
    if (!q || q.isLocked || state.isSubmitting) return;

    if (q.type === "mcq") {
      if (state.selectedOptionIndex === null) return;
      const built = buildAnswerSubmitPayload(q);
      submitGradeRequest(built);
    } else {
      const rawValue = identificationInput.value.trim();
      if (!rawValue) {
        identificationInput.focus();
        return;
      }
      // Practice mode locks immediately, so confirm typed identification when preference is enabled
      if (state.mode !== "exam" && state.confirmIdentification && !state.awaitingIdConfirmation) {
        state.awaitingIdConfirmation = true;
        confirmText.textContent = `Check "${rawValue}" as your final answer?`;
        confirmBanner.classList.remove("is-hidden");
        confirmYesBtn.focus();
        return;
      }
      const built = buildAnswerSubmitPayload(q);
      submitGradeRequest(built);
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
    const built = buildAnswerSubmitPayload(q);
    submitGradeRequest(built);
  });

  confirmEditBtn.addEventListener("click", () => {
    state.awaitingIdConfirmation = false;
    confirmBanner.classList.add("is-hidden");
    identificationInput.focus();
  });

  retrySaveBtn.addEventListener("click", () => {
    if (!state.pendingSave || state.isSubmitting) return;
    // Reuse the EXACT same operationId so a lost-reply commit recovers cleanly without double-writing (T16)
    submitGradeRequest(state.pendingSave);
  });

  conflictKeepConfirmedBtn.addEventListener("click", () => {
    const conflict = state.staleConflict;
    const q = state.questions[state.currentIndex];
    if (!conflict || !q || q.attemptItemId !== conflict.attemptItemId) {
      clearConflictBanner();
      return;
    }
    q.responseVersion = Number(conflict.confirmedVersion || 0);
    q.isAnswered = q.responseVersion > 0;
    if (q.type === "mcq") {
      q.selectedChoiceId = conflict.confirmedResponse?.choiceId || null;
      q.selectedIndex = (q.choices || []).findIndex((c) => c.id === q.selectedChoiceId);
      if (q.selectedIndex < 0) q.selectedIndex = null;
    } else {
      q.answerText = conflict.confirmedResponse?.answerText || "";
    }
    state.pendingSave = null;
    clearConflictBanner();
    renderQuestion();
  });

  conflictOverwriteBtn.addEventListener("click", () => {
    const conflict = state.staleConflict;
    const q = state.questions[state.currentIndex];
    if (!conflict || !q || q.attemptItemId !== conflict.attemptItemId) {
      clearConflictBanner();
      return;
    }
    q.responseVersion = Number(conflict.confirmedVersion || 0);
    const retryPayload = Object.assign({}, conflict.payload, {
      expectedVersion: q.responseVersion,
      operationId: createOperationId("ovr")
    });
    clearConflictBanner();
    submitGradeRequest({
      payload: retryPayload,
      draftLabel: conflict.draftLabel,
      draftIndex: conflict.draftIndex,
      draftChoiceId: conflict.draftChoiceId,
      draftText: conflict.draftText
    });
  });

  function handleServerClosedError(runRecord, wasExpired) {
    stopTimer();
    resetTimerStyles();
    finishModal.classList.add("is-hidden");
    abandonModal.classList.add("is-hidden");
    clearConflictBanner();
    state.pendingSave = null;
    state.attemptId = null;
    loadPastRuns();
    renderSummaryResult(runRecord, { autoSubmitted: wasExpired });
  }

  async function submitGradeRequest(built) {
    const q = state.questions[state.currentIndex];
    if (!q) return;

    const payload = built.payload || built;
    const isExam = state.mode === "exam";

    state.isSubmitting = true;
    state.awaitingIdConfirmation = false;
    confirmBanner.classList.add("is-hidden");
    submitAnswerBtn.disabled = true;
    setSaveStatus("saving", "Saving...", false);

    try {
      const result = await client.gradeAnswer(payload);
      syncServerClock(result.serverNow);

      q.isAnswered = true;
      q.isLocked = Boolean(result.isLocked);
      q.responseVersion = Number(result.version || (q.responseVersion || 0) + 1);
      q.savedAt = result.savedAt || null;

      if (q.type === "mcq") {
        q.selectedChoiceId = result.selectedChoiceId || built.draftChoiceId || state.selectedChoiceId;
        const foundIdx = (q.choices || []).findIndex((c) => c.id === q.selectedChoiceId);
        q.selectedIndex = foundIdx >= 0 ? foundIdx : built.draftIndex ?? state.selectedOptionIndex;
      } else {
        q.answerText = result.userAnswer || built.draftText || identificationInput.value.trim();
      }

      if (!isExam) {
        q.feedback = {
          isCorrect: Boolean(result.isCorrect),
          userAnswer: result.userAnswer || "",
          correctAnswer: result.correctAnswer || "",
          acceptedAliases: Array.isArray(result.acceptedAliases) ? result.acceptedAliases : [],
          correctChoiceId: result.correctChoiceId || null,
          rationale: result.rationale || ""
        };
        state.score = Number(result.score ?? state.score);
      }

      state.total = Number(result.total ?? state.total);
      state.answeredCount = Number(result.answeredCount ?? state.answeredCount + 1);
      state.flaggedCount = Number(result.flaggedCount ?? state.flaggedCount);
      state.pendingSave = null;
      clearConflictBanner();

      renderQuestion();
      if (!isExam) {
        nextQuestionBtn.focus();
      }
    } catch (error) {
      if ((error.code === "ATTEMPT_EXPIRED" || error.code === "ATTEMPT_CLOSED") && error.data?.run) {
        handleServerClosedError(error.data.run, error.code === "ATTEMPT_EXPIRED");
        return;
      }

      if (error.code === "STALE_VERSION" && error.data) {
        showConflictBanner({
          attemptItemId: q.attemptItemId,
          confirmedVersion: Number(error.data.confirmedVersion || 0),
          confirmedResponse: error.data.confirmedResponse || {},
          payload,
          draftLabel: built.draftLabel || "(Draft)",
          draftIndex: built.draftIndex,
          draftChoiceId: built.draftChoiceId,
          draftText: built.draftText
        });
        setSaveStatus("failed", "Answer not saved — newer confirmed answer found in another tab.", false);
        submitAnswerBtn.disabled = false;
        return;
      }

      if (error.code === "RESPONSE_LOCKED") {
        q.isLocked = true;
        renderQuestion();
        return;
      }

      // Network / local service failure: keep unsaved input visible & offer Retry Save (B10 / S15 / T15)
      state.pendingSave = {
        attemptItemId: q.attemptItemId,
        payload,
        draftLabel: built.draftLabel || "",
        draftIndex: built.draftIndex,
        draftChoiceId: built.draftChoiceId,
        draftText: built.draftText,
        errorMessage: error.message
      };
      const prevLabel = getConfirmedLabelForQuestion(q);
      setSaveStatus(
        "failed",
        `Answer not saved (${error.message}). Keep this page open and click Retry Save. Confirmed value remains: ${prevLabel}.`,
        true
      );
      submitAnswerBtn.disabled = false;
    } finally {
      state.isSubmitting = false;
    }
  }

  function advanceToNextQuestion(skipMode = false) {
    const total = state.questions.length;
    if (total === 0) return;

    if (state.mode === "exam") {
      if (state.currentIndex + 1 < total) {
        state.currentIndex += 1;
        renderQuestion();
        return;
      }
      const firstBlank = state.questions.findIndex((q) => !q.isAnswered);
      if (firstBlank >= 0) {
        state.currentIndex = firstBlank;
        renderQuestion();
        return;
      }
      openFinishModal(skipQuestionBtn);
      return;
    }

    for (let step = 1; step <= total; step += 1) {
      const candidate = (state.currentIndex + step) % total;
      if (!state.questions[candidate].isAnswered) {
        state.currentIndex = candidate;
        renderQuestion();
        return;
      }
    }

    if (skipMode) {
      openFinishModal(skipQuestionBtn);
    } else if (state.currentIndex + 1 < total) {
      state.currentIndex += 1;
      renderQuestion();
    } else {
      openFinishModal(nextQuestionBtn);
    }
  }

  prevQuestionBtn.addEventListener("click", () => {
    if (state.currentIndex > 0) {
      state.currentIndex -= 1;
      renderQuestion();
    }
  });
  nextQuestionBtn.addEventListener("click", () => advanceToNextQuestion(false));
  skipQuestionBtn.addEventListener("click", () => advanceToNextQuestion(true));

  // Finish Confirmation Modal (S12 / T12)
  function openFinishModal(triggerEl) {
    state.lastFocusedBeforeModal = triggerEl || document.activeElement;
    const total = state.questions.length;
    const answered = state.questions.filter((q) => q.isAnswered).length;
    const flagged = state.questions.filter((q) => q.isFlagged).length;
    const blanks = Math.max(0, total - answered);
    const flagNote = state.mode === "exam" && flagged > 0 ? ` (${flagged} flagged for review)` : "";
    finishModalMessage.textContent =
      blanks > 0
        ? `You have answered ${answered} of ${total} items (${blanks} blank item${blanks === 1 ? "" : "s"} will count as missed)${flagNote}. Are you sure you want to finish now?`
        : `All ${total} items are answered (0 blanks)${flagNote}. Ready to finalize and save your result?`;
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

  function renderSummaryResult(runRecord, opts = {}) {
    const total = runRecord ? Number(runRecord.total || 0) : state.total;
    const correct = runRecord ? Number(runRecord.correctCount ?? runRecord.score ?? 0) : state.score;
    const wrong = runRecord ? Number(runRecord.wrongCount ?? 0) : 0;
    const blank = runRecord
      ? Number(runRecord.blankCount ?? Math.max(0, total - correct - wrong))
      : Math.max(0, total - correct);
    const pct =
      runRecord && typeof runRecord.accuracy === "number"
        ? runRecord.accuracy
        : total > 0
          ? Math.round((correct / total) * 100)
          : 0;
    const elapsed = runRecord && typeof runRecord.secondsElapsed === "number"
      ? runRecord.secondsElapsed
      : state.secondsElapsed;
    const missedItems = runRecord && Array.isArray(runRecord.missed) ? runRecord.missed : [];
    const wasExpired = Boolean(
      opts.autoSubmitted || opts.autoExpiredOnReopen || (runRecord && runRecord.closeReason === "expired")
    );

    state.lastSummaryRun = runRecord || null;
    const hasSummaryMissed = Boolean(runRecord && runRecord.attemptId && missedItems.length > 0);
    summaryRetryBtn.classList.toggle("is-hidden", !hasSummaryMissed);
    summaryExportJsonBtn.classList.toggle("is-hidden", !(runRecord && runRecord.attemptId));
    summaryExportCsvBtn.classList.toggle("is-hidden", !(runRecord && runRecord.attemptId));

    summaryEyebrow.textContent = wasExpired ? "Exam Time Expired" : "Run Complete";
    if (wasExpired) {
      summaryExpiredText.textContent = opts.autoExpiredOnReopen
        ? "Your previous Exam Simulation reached its deadline while closed. Its single finalized result is shown below."
        : "Time is up! Your confirmed Exam Simulation answers were automatically finalized and saved.";
      summaryExpiredBanner.classList.remove("is-hidden");
    } else {
      summaryExpiredBanner.classList.add("is-hidden");
      summaryExpiredText.textContent = "";
    }

    document.getElementById("sum-score").textContent = `${correct} / ${total}`;
    document.getElementById("sum-accuracy").textContent = `${pct}%`;
    document.getElementById("sum-breakdown").textContent = `${correct}C · ${wrong}W · ${blank}B`;
    document.getElementById("sum-time").textContent = formatTime(elapsed);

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
        statusTag.className = `status-pill ${item.status === "wrong" ? "is-wrong" : ""}`;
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
  }

  async function finalizeSession(options = {}) {
    if (state.isSubmitting && options.autoSubmitted !== true) return;
    stopTimer();
    resetTimerStyles();

    const closeReason = options.autoSubmitted ? "expired" : "manual";
    const opId = state.finishOperationId || createOperationId("fin");
    state.finishOperationId = opId;

    let runRecord = null;
    try {
      const response = await client.finishRun({
        attemptId: state.attemptId,
        mode: state.mode,
        topic: state.topic,
        score: state.score,
        total: state.total,
        secondsElapsed: state.secondsElapsed,
        closeReason,
        operationId: opId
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
    state.pendingSave = null;
    clearConflictBanner();
    renderSummaryResult(runRecord, { autoSubmitted: Boolean(options.autoSubmitted) });
  }

  // ---------------------------------------------------------------------------
  // History Filters, Pinned Result Detail, Retry Preview & Summary Exports (B13 / B14)
  // ---------------------------------------------------------------------------

  function readHistoryFiltersFromUi() {
    state.historyFilters = {
      bankId: historyBankFilter ? historyBankFilter.value || "all" : "all",
      mode: historyModeFilter ? historyModeFilter.value || "all" : "all",
      dateFrom: historyDateFrom ? historyDateFrom.value || "" : "",
      dateTo: historyDateTo ? historyDateTo.value || "" : ""
    };
    return state.historyFilters;
  }

  function applyHistoryFiltersToUi() {
    if (historyBankFilter) historyBankFilter.value = state.historyFilters.bankId || "all";
    if (historyModeFilter) historyModeFilter.value = state.historyFilters.mode || "all";
    if (historyDateFrom) historyDateFrom.value = state.historyFilters.dateFrom || "";
    if (historyDateTo) historyDateTo.value = state.historyFilters.dateTo || "";
  }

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

  async function runSummaryExport(format, params = {}) {
    try {
      const res = await client.exportSummary({ format, params });
      if (res && res.ok) {
        triggerDownload(res.filename, res.mimeType, res.content);
        if (historyStatusNote && !views.history.classList.contains("is-hidden")) {
          historyStatusNote.textContent = `Downloaded ${res.filename} (summary-only report; not a restorable backup).`;
        }
      }
    } catch (err) {
      alert(`Could not export summary (${format.toUpperCase()}): ${err.message}`);
    }
  }

  function updateHistorySelectionControls() {
    const visibleIds = new Set(
      (state.pastRuns || []).map((r) => (r && r.attemptId ? String(r.attemptId) : "")).filter(Boolean)
    );
    // Keep only selections that still exist in visible runs
    Array.from(state.selectedHistoryIds).forEach((id) => {
      if (!visibleIds.has(id)) {
        state.selectedHistoryIds.delete(id);
      }
    });
    const count = state.selectedHistoryIds.size;
    if (historySelectedCount) {
      historySelectedCount.textContent = `${count} selected`;
    }
    if (deleteSelectedHistoryBtn) {
      deleteSelectedHistoryBtn.disabled = count === 0;
    }
    if (deleteFilteredHistoryBtn) {
      deleteFilteredHistoryBtn.disabled = visibleIds.size === 0;
    }
  }

  function renderHistoryList(runs) {
    historyList.replaceChildren();
    if (!Array.isArray(runs) || runs.length === 0) {
      state.selectedHistoryIds.clear();
      updateHistorySelectionControls();
      const emptyNote = document.createElement("p");
      emptyNote.className = "helper-note";
      const hasFilters =
        state.historyFilters.bankId !== "all" ||
        state.historyFilters.mode !== "all" ||
        state.historyFilters.dateFrom !== "" ||
        state.historyFilters.dateTo !== "";
      emptyNote.textContent = hasFilters
        ? "No saved runs match your active history filters."
        : "No completed runs saved yet.";
      historyList.appendChild(emptyNote);
      return;
    }

    runs.forEach((run) => {
      const total = Number(run.total || 0);
      const score = Number(run.score || 0);
      const pct =
        typeof run.accuracy === "number"
          ? run.accuracy
          : total > 0
            ? Math.round((score / total) * 100)
            : 0;
      const modeLabel = run.mode === "exam" ? "Exam Sim" : "Practice";
      const retryTag = run.isRetry ? " (Retry)" : "";
      const bankLabel = run.bankTitle || run.bankId || "SP 301";
      const topicLabel =
        run.topic === "missed"
          ? "Missed Items Retry"
          : run.topic && run.topic !== "all"
            ? run.topic
            : "All Topics";
      const timeLabel = formatTime(Number(run.secondsElapsed || 0));
      const dateLabel = formatDateLabel(run.recordedAt);
      const missedItems = Array.isArray(run.missed) ? run.missed : [];

      const card = document.createElement("article");
      card.className = "history-item";
      if (run.attemptId && state.selectedHistoryIds.has(String(run.attemptId))) {
        card.classList.add("is-selected");
      }

      const head = document.createElement("div");
      head.className = "history-item-head";

      if (run.attemptId) {
        const selectLabel = document.createElement("label");
        selectLabel.className = "history-select-label";
        const cb = document.createElement("input");
        cb.type = "checkbox";
        cb.className = "history-select-checkbox";
        cb.value = String(run.attemptId);
        cb.checked = state.selectedHistoryIds.has(String(run.attemptId));
        cb.setAttribute("aria-label", `Select ${modeLabel} result ${score}/${total} from ${dateLabel}`);
        cb.addEventListener("change", () => {
          const id = String(run.attemptId);
          if (cb.checked) {
            state.selectedHistoryIds.add(id);
            card.classList.add("is-selected");
          } else {
            state.selectedHistoryIds.delete(id);
            card.classList.remove("is-selected");
          }
          updateHistorySelectionControls();
        });
        const scoreTitle = document.createElement("strong");
        scoreTitle.textContent = `${modeLabel}${retryTag} • ${score} / ${total} (${pct}%)`;
        selectLabel.append(cb, scoreTitle);
        head.appendChild(selectLabel);
      } else {
        const scoreTitle = document.createElement("strong");
        scoreTitle.textContent = `${modeLabel}${retryTag} • ${score} / ${total} (${pct}%)`;
        head.appendChild(scoreTitle);
      }

      const topicBadge = document.createElement("span");
      topicBadge.className = "badge badge-topic";
      topicBadge.textContent = `${bankLabel} · ${topicLabel}`;
      head.appendChild(topicBadge);

      const meta = document.createElement("div");
      meta.className = "history-meta";
      const breakdownText =
        typeof run.blankCount === "number"
          ? ` • ${run.correctCount ?? score} correct, ${run.wrongCount ?? 0} wrong, ${run.blankCount} blank`
          : "";
      const closeLabel = run.closeReason === "expired" ? " • Time Expired" : "";
      meta.textContent = `Time: ${timeLabel} • ${dateLabel}${breakdownText}${closeLabel}`;

      card.append(head, meta);

      if (run.attemptId) {
        const actions = document.createElement("div");
        actions.className = "history-card-actions";

        const detailBtn = document.createElement("button");
        detailBtn.type = "button";
        detailBtn.className = "btn btn-secondary btn-sm";
        detailBtn.textContent = "View Details";
        detailBtn.addEventListener("click", () => openRunDetail(run.attemptId, detailBtn));
        actions.appendChild(detailBtn);

        if (missedItems.length > 0) {
          const retryBtn = document.createElement("button");
          retryBtn.type = "button";
          retryBtn.className = "btn btn-primary btn-sm";
          retryBtn.textContent = `Retry Missed (${missedItems.length})`;
          retryBtn.addEventListener("click", () => openRetryPreviewModal(run.attemptId, retryBtn));
          actions.appendChild(retryBtn);
        }

        const expJson = document.createElement("button");
        expJson.type = "button";
        expJson.className = "btn btn-ghost btn-sm";
        expJson.textContent = "JSON";
        expJson.addEventListener("click", () => runSummaryExport("json", { attemptId: run.attemptId }));
        actions.appendChild(expJson);

        const expCsv = document.createElement("button");
        expCsv.type = "button";
        expCsv.className = "btn btn-ghost btn-sm";
        expCsv.textContent = "CSV";
        expCsv.addEventListener("click", () => runSummaryExport("csv", { attemptId: run.attemptId }));
        actions.appendChild(expCsv);

        card.appendChild(actions);
      }

      historyList.appendChild(card);
    });

    updateHistorySelectionControls();
  }

  async function loadPastRuns() {
    historyDetailPanel.classList.add("is-hidden");
    historyListPanel.classList.remove("is-hidden");
    state.selectedDetailRun = null;

    applyHistoryFiltersToUi();
    const filters = readHistoryFiltersFromUi();
    historyStatusNote.textContent = "Loading saved runs...";
    try {
      const data = await client.getPastRuns(filters);
      state.pastRuns = Array.isArray(data.runs) ? data.runs : [];
      renderHistoryList(state.pastRuns);
      historyStatusNote.textContent = `Showing ${state.pastRuns.length} saved run(s) stored in ${storageLabel}.`;
    } catch (error) {
      historyStatusNote.textContent = `Could not load history: ${error.message}`;
    }
  }

  async function openRunDetail(attemptId) {
    try {
      const res = await client.getRunDetail(attemptId);
      if (!res || !res.ok || !res.run) {
        alert("Could not load attempt details.");
        return;
      }
      const run = res.run;
      state.selectedDetailRun = run;

      const modeLabel = run.mode === "exam" ? "Exam Sim" : "Practice";
      const bankLabel = run.bankTitle || run.bankId || "SP 301";
      const retryNote = run.isRetry ? " • Missed-Item Retry" : "";
      const closeLabel = run.closeReason === "expired" ? " • Expired" : "";
      detailResultHeading.textContent = `${modeLabel}${retryNote} — ${bankLabel}`;
      detailResultMeta.textContent = `Recorded: ${run.recordedAt || ""} • Result ID: ${run.resultId || run.attemptId}${closeLabel}`;

      detailScore.textContent = `${run.score} / ${run.total}`;
      detailAccuracy.textContent = `${run.accuracy}%`;
      detailBreakdown.textContent = `${run.correctCount}C · ${run.wrongCount}W · ${run.blankCount}B`;
      detailTime.textContent = formatTime(Number(run.secondsElapsed || 0));

      const missedCount = Array.isArray(run.missed) ? run.missed.length : 0;
      detailRetryBtn.classList.toggle("is-hidden", missedCount === 0);
      detailRetryBtn.textContent = `Retry Missed (${missedCount})`;

      const retries = Array.isArray(run.retryAttempts) ? run.retryAttempts : [];
      if (retries.length > 0) {
        const parts = retries.map((r) => `${r.score}/${r.total} (${r.accuracy}%)`);
        detailRetriesText.textContent = `Separate missed-item retries recorded from this run: ${parts.join(", ")} (original ${run.score}/${run.total} preserved unchanged).`;
        detailRetriesBanner.classList.remove("is-hidden");
      } else {
        detailRetriesBanner.classList.add("is-hidden");
        detailRetriesText.textContent = "";
      }

      detailItemsList.replaceChildren();
      const items = Array.isArray(run.items) && run.items.length > 0 ? run.items : run.missed || [];
      if (items.length === 0) {
        const li = document.createElement("li");
        li.textContent = "No item-level breakdown stored for this legacy summary.";
        detailItemsList.appendChild(li);
      } else {
        items.forEach((item, idx) => {
          const li = document.createElement("li");
          const statusTag = document.createElement("span");
          const stClass = item.status === "correct" ? "is-correct" : item.status === "wrong" ? "is-wrong" : "";
          statusTag.className = `status-pill ${stClass}`.trim();
          statusTag.textContent =
            item.status === "correct" ? "Correct" : item.status === "blank" ? "Blank" : "Wrong";

          const revTag = document.createElement("span");
          revTag.className = "helper-note";
          revTag.textContent = ` #${idx + 1} · r${item.revisionNumber || 1}${item.isFlagged ? " · ⚑ Flagged" : ""} · ${item.topic || ""}`;

          const promptStrong = document.createElement("strong");
          promptStrong.textContent = String(item.prompt ?? "");

          const userEm = document.createElement("em");
          userEm.textContent = String(item.userAnswer ?? "(Blank)");

          const correctStrong = document.createElement("strong");
          correctStrong.textContent = String(item.correctAnswer ?? "");

          li.append(
            statusTag,
            revTag,
            document.createElement("br"),
            promptStrong,
            document.createElement("br"),
            document.createTextNode("Your answer: "),
            userEm,
            document.createTextNode(" • Pinned Key: "),
            correctStrong
          );
          if (item.rationale) {
            const ratDiv = document.createElement("div");
            ratDiv.className = "helper-note";
            ratDiv.textContent = String(item.rationale);
            li.appendChild(ratDiv);
          }
          detailItemsList.appendChild(li);
        });
      }

      historyListPanel.classList.add("is-hidden");
      historyDetailPanel.classList.remove("is-hidden");
      detailResultHeading.focus();
    } catch (error) {
      alert(`Could not load result detail: ${error.message}`);
    }
  }

  backToHistoryListBtn.addEventListener("click", () => {
    // Return to filtered history list with active filters preserved intact (T20)
    historyDetailPanel.classList.add("is-hidden");
    historyListPanel.classList.remove("is-hidden");
    applyHistoryFiltersToUi();
    document.getElementById("history-heading").focus();
  });

  [historyBankFilter, historyModeFilter, historyDateFrom, historyDateTo].forEach((el) => {
    if (el) {
      el.addEventListener("change", () => {
        readHistoryFiltersFromUi();
        loadPastRuns();
      });
    }
  });

  historyResetFiltersBtn.addEventListener("click", () => {
    state.historyFilters = { bankId: "all", mode: "all", dateFrom: "", dateTo: "" };
    applyHistoryFiltersToUi();
    loadPastRuns();
  });

  // Missed-Item Retry Preview Modal (B13 / S18 / T21 / D05)
  function closeRetryModal() {
    retryModal.classList.add("is-hidden");
    state.pendingRetrySourceId = null;
    if (state.lastFocusedBeforeModal && typeof state.lastFocusedBeforeModal.focus === "function") {
      state.lastFocusedBeforeModal.focus();
    }
  }

  async function openRetryPreviewModal(sourceAttemptId, triggerEl) {
    state.lastFocusedBeforeModal = triggerEl || document.activeElement;
    try {
      const plan = await client.previewRetry({ sourceAttemptId });
      if (!plan || !plan.ok) {
        alert(`Could not prepare retry: ${(plan && plan.error) || "Unknown error"}`);
        return;
      }

      state.pendingRetrySourceId = sourceAttemptId;
      const eligible = Number(plan.eligibleCount || 0);
      const excluded = Number(plan.excludedCount || 0);
      const edited = Number(plan.editedCount || 0);

      if (eligible > 0) {
        retryModalSummary.textContent =
          `Ready to start a separate ${eligible}-item Practice retry. Your original result stays unchanged in History.`;
      } else {
        retryModalSummary.textContent =
          "No missed items from this attempt are currently eligible to retry. Open Library to unarchive or add questions.";
      }

      retryExclusionList.replaceChildren();
      if (excluded > 0 && Array.isArray(plan.excludedItems)) {
        plan.excludedItems.forEach((ex) => {
          const li = document.createElement("li");
          li.textContent = `${ex.prompt || "(Question)"} — ${ex.reasonLabel || ex.reason}`;
          retryExclusionList.appendChild(li);
        });
        retryModalExclusions.classList.remove("is-hidden");
      } else {
        retryModalExclusions.classList.add("is-hidden");
      }

      retryEditedList.replaceChildren();
      if (edited > 0 && Array.isArray(plan.editedItems)) {
        retryPolicyNote.textContent =
          plan.revisionPolicyDescription ||
          "Edited items use their current published revision for retry while History preserves the original revision.";
        plan.editedItems.forEach((ed) => {
          const li = document.createElement("li");
          li.textContent = `${ed.prompt || "(Question)"} (r${ed.sourceRevisionNumber} → r${ed.currentRevisionNumber})`;
          retryEditedList.appendChild(li);
        });
        retryModalEdits.classList.remove("is-hidden");
      } else {
        retryModalEdits.classList.add("is-hidden");
      }

      retryConfirmBtn.classList.toggle("is-hidden", eligible === 0);
      retryConfirmBtn.textContent = `Start ${eligible}-Item Retry`;
      retryOpenLibraryBtn.classList.toggle("is-hidden", eligible > 0);

      retryModal.classList.remove("is-hidden");
      if (eligible > 0) {
        retryConfirmBtn.focus();
      } else {
        retryOpenLibraryBtn.focus();
      }
    } catch (error) {
      alert(`Could not prepare missed-item retry: ${error.message}`);
    }
  }

  retryCancelBtn.addEventListener("click", closeRetryModal);
  retryOpenLibraryBtn.addEventListener("click", () => {
    retryModal.classList.add("is-hidden");
    state.pendingRetrySourceId = null;
    switchView("library");
  });
  retryConfirmBtn.addEventListener("click", () => {
    const sourceId = state.pendingRetrySourceId;
    retryModal.classList.add("is-hidden");
    state.pendingRetrySourceId = null;
    if (!sourceId) return;
    executeStartRequest({
      mode: "practice",
      sourceAttemptId: sourceId
    });
  });

  summaryRetryBtn.addEventListener("click", () => {
    if (state.lastSummaryRun && state.lastSummaryRun.attemptId) {
      openRetryPreviewModal(state.lastSummaryRun.attemptId, summaryRetryBtn);
    }
  });
  summaryExportJsonBtn.addEventListener("click", () => {
    if (state.lastSummaryRun && state.lastSummaryRun.attemptId) {
      runSummaryExport("json", { attemptId: state.lastSummaryRun.attemptId });
    }
  });
  summaryExportCsvBtn.addEventListener("click", () => {
    if (state.lastSummaryRun && state.lastSummaryRun.attemptId) {
      runSummaryExport("csv", { attemptId: state.lastSummaryRun.attemptId });
    }
  });

  detailRetryBtn.addEventListener("click", () => {
    if (state.selectedDetailRun && state.selectedDetailRun.attemptId) {
      openRetryPreviewModal(state.selectedDetailRun.attemptId, detailRetryBtn);
    }
  });
  detailExportJsonBtn.addEventListener("click", () => {
    if (state.selectedDetailRun && state.selectedDetailRun.attemptId) {
      runSummaryExport("json", { attemptId: state.selectedDetailRun.attemptId });
    }
  });
  detailExportCsvBtn.addEventListener("click", () => {
    if (state.selectedDetailRun && state.selectedDetailRun.attemptId) {
      runSummaryExport("csv", { attemptId: state.selectedDetailRun.attemptId });
    }
  });

  // ---------------------------------------------------------------------------
  // Confirmed Scoped History Deletion (B16 / S21 / R17 / T25)
  // ---------------------------------------------------------------------------

  function closeDeleteHistoryModal() {
    if (deleteHistoryModal) {
      deleteHistoryModal.classList.add("is-hidden");
    }
    if (deleteModalError) {
      deleteModalError.classList.add("is-hidden");
      deleteModalErrorText.textContent = "";
    }
    state.pendingDeleteRequest = null;
    if (state.lastFocusedBeforeModal && typeof state.lastFocusedBeforeModal.focus === "function") {
      state.lastFocusedBeforeModal.focus();
    }
  }

  async function openDeleteHistoryModal(requestPayload, triggerEl) {
    state.lastFocusedBeforeModal = triggerEl || document.activeElement;
    if (deleteModalError) {
      deleteModalError.classList.add("is-hidden");
      deleteModalErrorText.textContent = "";
    }
    try {
      const preview = await client.previewDeleteHistory(requestPayload);
      if (!preview || !preview.ok) {
        historyStatusNote.textContent = (preview && preview.error) || "Could not preview deletion scope.";
        return;
      }
      const affected = Number(preview.affectedCount || 0);
      if (affected === 0) {
        historyStatusNote.textContent = "No saved runs match that deletion scope.";
        return;
      }

      state.pendingDeleteRequest = Object.assign({}, requestPayload, {
        attemptIds: Array.isArray(preview.affectedAttemptIds) ? preview.affectedAttemptIds : requestPayload.attemptIds,
        returnFilters: readHistoryFiltersFromUi()
      });

      deleteModalSummary.textContent =
        `Scope: ${preview.scopeLabel || requestPayload.scope}. Permanently delete ${affected} saved result${affected === 1 ? "" : "s"}? ${Number(preview.remainingCount || 0)} other saved result(s) will remain.`;
      deleteModalGuarantee.textContent =
        preview.preservedGuarantee ||
        "Question banks, authored questions, revisions, active sessions, and unselected runs will not be modified.";

      deleteModalList.replaceChildren();
      const previewRuns = Array.isArray(preview.affectedRuns) ? preview.affectedRuns : [];
      previewRuns.slice(0, 10).forEach((run) => {
        const li = document.createElement("li");
        const modeLabel = run.mode === "exam" ? "Exam Sim" : "Practice";
        li.textContent = `${modeLabel} • ${run.bankTitle || run.bankId || "SP 301"} • ${run.score}/${run.total} (${run.accuracy}%) • ${formatDateLabel(run.recordedAt)}`;
        deleteModalList.appendChild(li);
      });
      if (previewRuns.length > 10) {
        const moreLi = document.createElement("li");
        moreLi.textContent = `...and ${previewRuns.length - 10} more matching result(s).`;
        deleteModalList.appendChild(moreLi);
      }

      deleteHistoryConfirmBtn.disabled = false;
      deleteHistoryConfirmBtn.textContent = `Delete ${affected} Result${affected === 1 ? "" : "s"}`;
      deleteHistoryModal.classList.remove("is-hidden");
      // Always focus safe Cancel action first (S21/S23/T25)
      deleteHistoryCancelBtn.focus();
    } catch (error) {
      historyStatusNote.textContent = `Could not prepare history deletion: ${error.message}`;
    }
  }

  if (historySelectVisibleBtn) {
    historySelectVisibleBtn.addEventListener("click", () => {
      (state.pastRuns || []).forEach((run) => {
        if (run && run.attemptId) state.selectedHistoryIds.add(String(run.attemptId));
      });
      renderHistoryList(state.pastRuns);
    });
  }

  if (historyClearSelectionBtn) {
    historyClearSelectionBtn.addEventListener("click", () => {
      state.selectedHistoryIds.clear();
      renderHistoryList(state.pastRuns);
    });
  }

  if (deleteSelectedHistoryBtn) {
    deleteSelectedHistoryBtn.addEventListener("click", () => {
      const ids = Array.from(state.selectedHistoryIds);
      if (ids.length === 0) return;
      openDeleteHistoryModal({ scope: "selected", attemptIds: ids }, deleteSelectedHistoryBtn);
    });
  }

  if (deleteFilteredHistoryBtn) {
    deleteFilteredHistoryBtn.addEventListener("click", () => {
      openDeleteHistoryModal({ scope: "filtered", filters: readHistoryFiltersFromUi() }, deleteFilteredHistoryBtn);
    });
  }

  clearHistoryBtn.addEventListener("click", () => {
    openDeleteHistoryModal({ scope: "all" }, clearHistoryBtn);
  });

  if (deleteHistoryCancelBtn) {
    deleteHistoryCancelBtn.addEventListener("click", closeDeleteHistoryModal);
  }

  if (deleteHistoryConfirmBtn) {
    deleteHistoryConfirmBtn.addEventListener("click", async () => {
      if (!state.pendingDeleteRequest) return;
      const req = state.pendingDeleteRequest;
      deleteHistoryConfirmBtn.disabled = true;
      deleteModalError.classList.add("is-hidden");
      deleteModalErrorText.textContent = "";

      try {
        const res = await client.deleteHistory(req);
        if (!res || !res.ok) {
          throw new Error((res && res.error) || "History deletion failed.");
        }
        (res.deletedAttemptIds || []).forEach((id) => state.selectedHistoryIds.delete(String(id)));
        state.pastRuns = Array.isArray(res.runs) ? res.runs : [];
        closeDeleteHistoryModal();
        renderHistoryList(state.pastRuns);
        const delCount = Number(res.deletedCount || 0);
        historyStatusNote.textContent = `Deleted ${delCount} saved result${delCount === 1 ? "" : "s"}. Banks, questions, and unselected runs remain intact.`;
      } catch (error) {
        // Never report success or remove UI rows on failure (T25)
        deleteModalErrorText.textContent = `Deletion failed: ${error.message}`;
        deleteModalError.classList.remove("is-hidden");
        deleteHistoryConfirmBtn.disabled = false;
      }
    });
  }

  // ---------------------------------------------------------------------------
  // Backup, Safe Staged Restore & Migration Data Inspector (B15 / B17)
  // ---------------------------------------------------------------------------

  function clearRestorePreviewUi() {
    state.pendingRestoreRaw = null;
    state.pendingRestoreFilename = "";
    state.pendingRestorePreview = null;
    if (restorePreviewBox) restorePreviewBox.classList.add("is-hidden");
    if (restoreErrorBanner) restoreErrorBanner.classList.add("is-hidden");
    if (restoreErrorText) restoreErrorText.textContent = "";
  }

  async function loadWorkspaceDataStatus(overrideStatusText = null) {
    if (!dataStatusNote) return;
    if (typeof overrideStatusText !== "string" || overrideStatusText === "") {
      dataStatusNote.textContent = "Loading workspace recovery status...";
    }
    try {
      const status = await client.getDataStatus();
      const counts = status.counts || {};
      dataBanksCount.textContent = String(counts.banks ?? 0);
      dataQuestionsCount.textContent = `${counts.questions ?? 0} / ${counts.questionRevisions ?? 0}`;
      dataResultsCount.textContent = String(counts.closedResults ?? 0);
      dataConflictsCount.textContent = String(counts.openConflicts ?? 0);

      if (typeof overrideStatusText === "string" && overrideStatusText !== "") {
        dataStatusNote.textContent = overrideStatusText;
      } else {
        dataStatusNote.textContent = backupSupported
          ? `Schema v${status.schemaVersion || "1"} • Storage: ${status.storageDriver || storageLabel} • Active sessions: ${counts.activeAttempts ?? 0}.`
          : `Static preview mode (${storageLabel}). Full versioned workspace backup/restore requires PHP Host mode.`;
      }

      // Render reconciliation conflicts read-only (B17)
      dataConflictsList.replaceChildren();
      const conflicts = Array.isArray(status.conflicts) ? status.conflicts : [];
      if (conflicts.length === 0) {
        const li = document.createElement("li");
        li.textContent = "No reconciliation conflicts recorded.";
        dataConflictsList.appendChild(li);
      } else {
        conflicts.forEach((c) => {
          const li = document.createElement("li");
          const title = document.createElement("strong");
          title.textContent = `${c.conflictType} (${c.status})`;
          const detailP = document.createElement("div");
          detailP.className = "helper-note";
          detailP.textContent = `${c.sourceA} [${c.sourceAKey}] vs ${c.sourceB} [${c.sourceBKey}]`;
          li.append(title, detailP);
          if (c.details && c.details.resolutionNote) {
            const noteP = document.createElement("div");
            noteP.className = "helper-note";
            noteP.textContent = String(c.details.resolutionNote);
            li.appendChild(noteP);
          }
          dataConflictsList.appendChild(li);
        });
      }

      // Render imported legacy summaries read-only (B17)
      dataLegacySummariesList.replaceChildren();
      const legacy = Array.isArray(status.legacySummaries) ? status.legacySummaries : [];
      if (legacy.length === 0) {
        const li = document.createElement("li");
        li.textContent = "No legacy summary-only runs imported.";
        dataLegacySummariesList.appendChild(li);
      } else {
        legacy.forEach((item) => {
          const li = document.createElement("li");
          const title = document.createElement("strong");
          title.textContent = `${item.mode === "exam" ? "Exam" : "Practice"} • ${item.score}/${item.total} (${item.accuracy}%) • ${item.topic}`;
          const metaP = document.createElement("div");
          metaP.className = "helper-note";
          metaP.textContent = `Source: ${item.sourceName} (${item.sourceRecordKey}) • Recorded: ${formatDateLabel(item.recordedAt)}`;
          const noteP = document.createElement("div");
          noteP.className = "helper-note";
          noteP.textContent = item.itemAnswersNote || "Individual item answers unknown (summary-only import).";
          li.append(title, metaP, noteP);
          dataLegacySummariesList.appendChild(li);
        });
      }
    } catch (error) {
      dataStatusNote.textContent = `Could not load workspace data status: ${error.message}`;
    }
  }

  if (refreshDataStatusBtn) {
    refreshDataStatusBtn.addEventListener("click", () => loadWorkspaceDataStatus());
  }

  if (downloadBackupBtn) {
    downloadBackupBtn.addEventListener("click", async () => {
      downloadBackupBtn.disabled = true;
      dataStatusNote.textContent = "Building versioned workspace backup...";
      try {
        const res = await client.exportWorkspaceBackup();
        if (res && res.ok) {
          triggerDownload(res.filename, res.mimeType, res.content);
          dataStatusNote.textContent = `Downloaded ${res.filename} (versioned restorable backup; credentials excluded).`;
        }
      } catch (error) {
        dataStatusNote.textContent = `Backup export failed: ${error.message}`;
      } finally {
        downloadBackupBtn.disabled = !backupSupported;
      }
    });
  }

  if (restoreFileInput) {
    restoreFileInput.addEventListener("change", () => {
      clearRestorePreviewUi();
    });
  }

  if (previewRestoreBtn) {
    previewRestoreBtn.addEventListener("click", async () => {
      clearRestorePreviewUi();
      const file = restoreFileInput && restoreFileInput.files ? restoreFileInput.files[0] : null;
      if (!file) {
        restoreErrorText.textContent = "Choose a backup file first before previewing.";
        restoreErrorBanner.classList.remove("is-hidden");
        return;
      }

      previewRestoreBtn.disabled = true;
      dataStatusNote.textContent = `Validating ${file.name} without modifying active workspace...`;
      try {
        const rawContent = await file.text();
        const res = await client.previewBackupRestore({ rawContent, filename: file.name });
        if (!res || !res.ok || !res.preview) {
          restoreErrorText.textContent =
            (res && res.error) || "Backup validation failed. Active workspace was not modified.";
          restoreErrorBanner.classList.remove("is-hidden");
          dataStatusNote.textContent = "Backup rejected — active workspace remains untouched.";
          return;
        }

        const p = res.preview;
        const c = p.counts || {};
        state.pendingRestoreRaw = rawContent;
        state.pendingRestoreFilename = file.name;
        state.pendingRestorePreview = p;

        restorePreviewMeta.textContent =
          `Format: ${p.formatType} (schema v${p.schemaVersion}) • Exported: ${formatDateLabel(p.exportedAt)} • Checksum: ${String(p.integritySha256 || "").slice(0, 12)}… • Credentials excluded: Yes`;
        restorePreviewCounts.textContent =
          `Contents: ${c.banks ?? 0} bank(s), ${c.questions ?? 0} question(s) (${c.questionRevisions ?? 0} revision(s)), ${c.activeAttempts ?? 0} active session(s), ${c.closedResults ?? 0} saved result(s), ${c.reconciliationConflicts ?? 0} conflict record(s), ${c.legacySummaries ?? 0} legacy summary record(s).`;

        restorePreviewBox.classList.remove("is-hidden");
        restoreConfirmBtn.disabled = !backupSupported;
        restoreCancelBtn.focus();
        dataStatusNote.textContent = "Backup validated. Review contents below and confirm or cancel.";
      } catch (error) {
        restoreErrorText.textContent = `Could not inspect backup file: ${error.message}`;
        restoreErrorBanner.classList.remove("is-hidden");
      } finally {
        previewRestoreBtn.disabled = false;
      }
    });
  }

  if (restoreCancelBtn) {
    restoreCancelBtn.addEventListener("click", () => {
      clearRestorePreviewUi();
      dataStatusNote.textContent = "Restore cancelled. Active workspace was not modified.";
    });
  }

  if (restoreConfirmBtn) {
    restoreConfirmBtn.addEventListener("click", async () => {
      if (!state.pendingRestoreRaw) return;
      restoreConfirmBtn.disabled = true;
      restoreErrorBanner.classList.add("is-hidden");
      dataStatusNote.textContent = "Staging and verifying workspace restore...";
      try {
        const res = await client.restoreWorkspaceBackup({
          rawContent: state.pendingRestoreRaw,
          filename: state.pendingRestoreFilename
        });
        if (!res || !res.ok || !res.restored) {
          restoreErrorText.textContent =
            (res && res.error) || "Workspace restore failed. Active workspace was preserved.";
          restoreErrorBanner.classList.remove("is-hidden");
          restoreConfirmBtn.disabled = false;
          dataStatusNote.textContent = "Restore aborted — active workspace remains untouched.";
          return;
        }

        clearRestorePreviewUi();
        if (restoreFileInput) restoreFileInput.value = "";
        const restoreSuccessMsg = res.preRestoreBackupCreated
          ? "Workspace restored and verified. A safety snapshot of the previous workspace was saved."
          : "Workspace restored and verified successfully.";
        dataStatusNote.textContent = restoreSuccessMsg;

        await loadPreferences();
        await loadLibraryBanks();
        await refreshEligibilityCount();
        await checkForActiveAttempt();
        await loadWorkspaceDataStatus(restoreSuccessMsg);
      } catch (error) {
        restoreErrorText.textContent = `Restore failed: ${error.message}`;
        restoreErrorBanner.classList.remove("is-hidden");
        restoreConfirmBtn.disabled = false;
      }
    });
  }

  exportJsonBtn.addEventListener("click", () => runSummaryExport("json", readHistoryFiltersFromUi()));
  exportCsvBtn.addEventListener("click", () => runSummaryExport("csv", readHistoryFiltersFromUi()));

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
      if (!abandonModal.classList.contains("is-hidden")) {
        event.preventDefault();
        closeAbandonModal();
        return;
      }
      if (!retryModal.classList.contains("is-hidden")) {
        event.preventDefault();
        closeRetryModal();
        return;
      }
      if (deleteHistoryModal && !deleteHistoryModal.classList.contains("is-hidden")) {
        event.preventDefault();
        closeDeleteHistoryModal();
        return;
      }
    }

    if (isAnyModalOpen() || isTypingElement(document.activeElement)) return;
    if (views.stage.classList.contains("is-hidden")) return;

    const q = state.questions[state.currentIndex];
    if (!q || state.isSubmitting) return;

    const key = event.key.toLowerCase();
    if (key === "f") {
      event.preventDefault();
      flagQuestionBtn.click();
      return;
    }

    if (q.isLocked) return;

    if (q.type === "mcq") {
      if (Object.prototype.hasOwnProperty.call(KEY_TO_INDEX, key)) {
        const idx = KEY_TO_INDEX[key];
        const choices = q.choices || [];
        if (idx < choices.length) {
          event.preventDefault();
          selectOption(idx, choices[idx].id || null);
        }
      } else if (event.key === "Enter" && state.selectedOptionIndex !== null) {
        event.preventDefault();
        submitGradeRequest(buildAnswerSubmitPayload(q));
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