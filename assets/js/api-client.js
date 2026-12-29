/**
 * Uniform Quizite API client adapter.
 * Keeps app.js decoupled from hosting transport so php-host, cf-static,
 * and any future Option D / REST backend share one UI and contract.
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
      finish: "api/finish.php"
    }),
    staticDataUrl: "data/questions.json",
    staticEngineScript: "assets/js/static-engine.js",
    capabilities: Object.freeze({
      serverAuthoritative: true,
      keysHiddenFromClient: true,
      storageLabel: "server JSON store (with optional MySQL backup)",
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

  async function requestJson(url, options) {
    const response = await fetch(url, options);
    const data = await response.json().catch(() => null);
    if (!response.ok || !data || data.ok === false) {
      const message =
        data && typeof data.error === "string" && data.error.trim() !== ""
          ? data.error
          : `Request failed (${response.status})`;
      throw new Error(message);
    }
    return data;
  }

  function createHttpTransport(runtime) {
    const endpoints = runtime.endpoints;
    return {
      getPreferences() {
        return requestJson(endpoints.preferences, {
          method: "GET",
          headers: { Accept: "application/json" }
        });
      },
      savePreferences(patch) {
        return requestJson(endpoints.preferences, {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json"
          },
          body: JSON.stringify(patch || {})
        });
      },
      startRun(payload) {
        return requestJson(endpoints.start, {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json"
          },
          body: JSON.stringify(payload || {})
        });
      },
      gradeAnswer(payload) {
        return requestJson(endpoints.grade, {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json"
          },
          body: JSON.stringify(payload || {})
        });
      },
      finishRun(payload) {
        return requestJson(endpoints.finish, {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json"
          },
          body: JSON.stringify(payload || {})
        });
      },
      getPastRuns() {
        return requestJson(endpoints.finish, {
          method: "GET",
          headers: { Accept: "application/json" }
        });
      },
      clearPastRuns() {
        return requestJson(endpoints.finish, {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json"
          },
          body: JSON.stringify({ action: "clear" })
        });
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
      startRun(payload) {
        return invoke("startRun", payload);
      },
      gradeAnswer(payload) {
        return invoke("gradeAnswer", payload);
      },
      finishRun(payload) {
        return invoke("finishRun", payload);
      },
      getPastRuns() {
        return invoke("getPastRuns");
      },
      clearPastRuns() {
        return invoke("clearPastRuns");
      }
    };
  }

  globalScope.QuiziteClient = createClient();
})(typeof window !== "undefined" ? window : globalThis);
