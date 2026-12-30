/**
 * Uniform Quizite API client adapter.
 * Decouples app.js from hosting transport across php-host, cf-static, and future Option D backends.
 */
(function initQuiziteClient(globalScope) {
  "use strict";

  const DEFAULT_RUNTIME = Object.freeze({
    target: "php-host",
    mode: "php",
    endpoints: Object.freeze({
      start: "api/start.php",
      grade: "api/grade.php",
      preferences: "api/preferences.php",
      finish: "api/finish.php",
      banks: "api/banks.php",
      questions: "api/questions.php",
      backup: "api/backup.php"
    }),
    staticDataUrl: "data/questions.json",
    staticEngineScript: "assets/js/static-engine.js",
    capabilities: Object.freeze({
      serverAuthoritative: true,
      keysHiddenFromClient: true,
      authoringSupported: true,
      backupSupported: true,
      storageLabel: "SQLite v1 local store (outside public web files)",
      notice: ""
    })
  });

  function resolveRuntime() {
    const raw = globalScope.QUIZITE_RUNTIME || {};
    return {
      target: raw.target || DEFAULT_RUNTIME.target,
      mode: raw.mode || DEFAULT_RUNTIME.mode,
      endpoints: Object.assign({}, DEFAULT_RUNTIME.endpoints, raw.endpoints || {}),
      staticDataUrl: raw.staticDataUrl || DEFAULT_RUNTIME.staticDataUrl,
      staticEngineScript: raw.staticEngineScript || DEFAULT_RUNTIME.staticEngineScript,
      capabilities: Object.assign({}, DEFAULT_RUNTIME.capabilities, raw.capabilities || {})
    };
  }

  let staticEnginePromise = null;

  function loadScriptOnce(src) {
    return new Promise((resolve, reject) => {
      if (typeof document === "undefined") {
        reject(new Error("Static engine loader requires a browser DOM."));
        return;
      }

      const existing = document.querySelector(`script[data-quizite-engine="${src}"]`);
      if (existing) {
        if (globalScope.QuiziteStaticEngine) {
          resolve();
          return;
        }
        existing.addEventListener("load", () => resolve(), { once: true });
        existing.addEventListener("error", () => reject(new Error(`Failed to load ${src}.`)), { once: true });
        return;
      }

      const script = document.createElement("script");
      script.src = src;
      script.async = false;
      script.dataset.quiziteEngine = src;
      script.onload = () => resolve();
      script.onerror = () => reject(new Error(`Failed to load static runtime script: ${src}`));
      document.head.appendChild(script);
    });
  }

  async function getStaticEngine(runtime) {
    if (!staticEnginePromise) {
      staticEnginePromise = (async () => {
        if (!globalScope.QuiziteStaticEngine) {
          await loadScriptOnce(runtime.staticEngineScript);
        }
        if (!globalScope.QuiziteStaticEngine || typeof globalScope.QuiziteStaticEngine.create !== "function") {
          throw new Error("Static engine failed to initialize.");
        }
        return globalScope.QuiziteStaticEngine.create(runtime);
      })().catch((err) => {
        staticEnginePromise = null;
        throw err;
      });
    }
    return staticEnginePromise;
  }

  function buildQuery(params) {
    const search = new URLSearchParams();
    Object.entries(params || {}).forEach(([k, v]) => {
      if (typeof v !== "undefined" && v !== null && String(v) !== "") {
        search.set(k, String(v));
      }
    });
    const qs = search.toString();
    return qs ? `?${qs}` : "";
  }

  async function requestJson(url, options, allowStructuredFailure = false) {
    const response = await fetch(url, options);
    const data = await response.json().catch(() => null);
    if (allowStructuredFailure && data && typeof data === "object") {
      return data;
    }
    if (!response.ok || !data || data.ok === false) {
      const message =
        data && typeof data.error === "string" && data.error.trim() !== ""
          ? data.error
          : `Request failed (${response.status})`;
      const err = new Error(message);
      err.status = response.status;
      if (data && typeof data === "object") {
        err.data = data;
        err.code = data.code || null;
        err.fieldErrors = data.fieldErrors || null;
      }
      throw err;
    }
    return data;
  }

  function postOptions(payload) {
    return {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        Accept: "application/json"
      },
      body: JSON.stringify(payload || {})
    };
  }

  function createHttpTransport(runtime) {
    const ep = runtime.endpoints;
    return {
      getPreferences() {
        return requestJson(ep.preferences, { method: "GET", headers: { Accept: "application/json" } });
      },
      savePreferences(patch) {
        return requestJson(ep.preferences, postOptions(patch));
      },
      listBanks(filters) {
        return requestJson(ep.banks + buildQuery(filters), { method: "GET", headers: { Accept: "application/json" } });
      },
      createBank(payload) {
        return requestJson(ep.banks, postOptions(payload), true);
      },
      listQuestions(params) {
        return requestJson(ep.questions + buildQuery(params), { method: "GET", headers: { Accept: "application/json" } });
      },
      saveQuestionDraft(payload) {
        return requestJson(ep.questions, postOptions(Object.assign({}, payload, { action: "save_draft" })), true);
      },
      publishQuestion(payload) {
        return requestJson(ep.questions, postOptions(Object.assign({}, payload, { action: "publish" })), true);
      },
      archiveQuestion(payload) {
        return requestJson(ep.questions, postOptions(payload));
      },
      previewQuestion(payload) {
        return requestJson(ep.questions, postOptions(Object.assign({}, payload, { action: "preview" })));
      },
      checkEligibility(filters) {
        return requestJson(
          ep.start + buildQuery(Object.assign({}, filters, { preview: 1 })),
          { method: "GET", headers: { Accept: "application/json" } }
        );
      },
      getActiveAttempt(attemptId) {
        return requestJson(
          ep.start + buildQuery(attemptId ? { attemptId } : {}),
          { method: "GET", headers: { Accept: "application/json" } }
        );
      },
      abandonAttempt(attemptId) {
        return requestJson(ep.start, postOptions({ action: "abandon", attemptId }));
      },
      startRun(payload) {
        return requestJson(ep.start, postOptions(payload), true);
      },
      gradeAnswer(payload) {
        return requestJson(ep.grade, postOptions(payload));
      },
      toggleFlag(payload) {
        return requestJson(ep.grade, postOptions(Object.assign({}, payload, { action: "flag" })));
      },
      finishRun(payload) {
        return requestJson(ep.finish, postOptions(payload));
      },
      getPastRuns(filters) {
        return requestJson(ep.finish + buildQuery(filters), { method: "GET", headers: { Accept: "application/json" } });
      },
      getRunDetail(attemptId) {
        return requestJson(ep.finish + buildQuery({ attemptId }), { method: "GET", headers: { Accept: "application/json" } });
      },
      previewRetry(params) {
        return requestJson(
          ep.start + buildQuery(Object.assign({}, params, { retryPreview: 1 })),
          { method: "GET", headers: { Accept: "application/json" } }
        );
      },
      async exportSummary(opts) {
        const format = opts && opts.format === "csv" ? "csv" : "json";
        const queryParams = Object.assign({}, (opts && opts.params) || {}, { export: format });
        const url = ep.finish + buildQuery(queryParams);
        const response = await fetch(url, {
          method: "GET",
          headers: { Accept: format === "csv" ? "text/csv" : "application/json" }
        });
        if (!response.ok) {
          throw new Error(`Summary export failed (${response.status})`);
        }
        const content = await response.text();
        const slug = queryParams.attemptId ? String(queryParams.attemptId).replace(/[^a-zA-Z0-9_-]/g, "") : "history";
        return {
          ok: true,
          format,
          mimeType: format === "csv" ? "text/csv;charset=utf-8" : "application/json;charset=utf-8",
          filename: `quizite-summary-only-${slug || "runs"}.${format}`,
          content
        };
      },
      previewDeleteHistory(payload) {
        return requestJson(ep.finish, postOptions(Object.assign({}, payload, { action: "delete_preview" })));
      },
      deleteHistory(payload) {
        return requestJson(ep.finish, postOptions(Object.assign({}, payload, { action: "delete_selected" })));
      },
      getDataStatus() {
        return requestJson(ep.backup + buildQuery({ action: "status" }), {
          method: "GET",
          headers: { Accept: "application/json" }
        });
      },
      async exportWorkspaceBackup() {
        const url = ep.backup + buildQuery({ action: "export" });
        const response = await fetch(url, {
          method: "GET",
          headers: { Accept: "application/json" }
        });
        if (!response.ok) {
          throw new Error(`Workspace backup download failed (${response.status})`);
        }
        const content = await response.text();
        const stamp = new Date().toISOString().replace(/[-:]/g, "").slice(0, 15);
        return {
          ok: true,
          mimeType: "application/json;charset=utf-8",
          filename: `quizite-workspace-backup-v1-${stamp}.json`,
          content
        };
      },
      previewBackupRestore(payload) {
        return requestJson(
          ep.backup,
          postOptions(Object.assign({}, payload, { action: "preview" })),
          true
        );
      },
      restoreWorkspaceBackup(payload) {
        return requestJson(
          ep.backup,
          postOptions(Object.assign({}, payload, { action: "restore" })),
          true
        );
      },
      clearPastRuns() {
        return requestJson(ep.finish, postOptions({ action: "clear" }));
      }
    };
  }

  function createClient() {
    const runtime = resolveRuntime();
    const httpTransport = createHttpTransport(runtime);

    async function invoke(methodName, arg) {
      if (runtime.mode === "static") {
        const engine = await getStaticEngine(runtime);
        return engine[methodName](arg);
      }
      return httpTransport[methodName](arg);
    }

    return {
      getRuntime() {
        return runtime;
      },
      getPreferences() {
        return invoke("getPreferences");
      },
      savePreferences(patch) {
        return invoke("savePreferences", patch);
      },
      listBanks(filters) {
        return invoke("listBanks", filters);
      },
      createBank(payload) {
        return invoke("createBank", payload);
      },
      listQuestions(params) {
        return invoke("listQuestions", params);
      },
      saveQuestionDraft(payload) {
        return invoke("saveQuestionDraft", payload);
      },
      publishQuestion(payload) {
        return invoke("publishQuestion", payload);
      },
      archiveQuestion(payload) {
        return invoke("archiveQuestion", payload);
      },
      previewQuestion(payload) {
        return invoke("previewQuestion", payload);
      },
      checkEligibility(filters) {
        return invoke("checkEligibility", filters);
      },
      getActiveAttempt(attemptId) {
        return invoke("getActiveAttempt", attemptId);
      },
      abandonAttempt(attemptId) {
        return invoke("abandonAttempt", attemptId);
      },
      startRun(payload) {
        return invoke("startRun", payload);
      },
      gradeAnswer(payload) {
        return invoke("gradeAnswer", payload);
      },
      toggleFlag(payload) {
        return invoke("toggleFlag", payload);
      },
      finishRun(payload) {
        return invoke("finishRun", payload);
      },
      getPastRuns(filters) {
        return invoke("getPastRuns", filters);
      },
      getRunDetail(attemptId) {
        return invoke("getRunDetail", attemptId);
      },
      previewRetry(params) {
        return invoke("previewRetry", params);
      },
      exportSummary(opts) {
        return invoke("exportSummary", opts);
      },
      previewDeleteHistory(payload) {
        return invoke("previewDeleteHistory", payload);
      },
      deleteHistory(payload) {
        return invoke("deleteHistory", payload);
      },
      getDataStatus() {
        return invoke("getDataStatus");
      },
      exportWorkspaceBackup() {
        return invoke("exportWorkspaceBackup");
      },
      previewBackupRestore(payload) {
        return invoke("previewBackupRestore", payload);
      },
      restoreWorkspaceBackup(payload) {
        return invoke("restoreWorkspaceBackup", payload);
      },
      clearPastRuns() {
        return invoke("clearPastRuns");
      }
    };
  }

  globalScope.QuiziteClient = createClient();
})(typeof window !== "undefined" ? window : globalThis);
