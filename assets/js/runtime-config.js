/**
 * Quizite runtime target configuration.
 * The deployment manager (tools/deploy-manager.php) generates a target-specific
 * version of this file inside dist/<target>/assets/js/runtime-config.js.
 * In the repository root, this defaults to the authoritative PHP backend (php-host).
 */
window.QUIZITE_RUNTIME = Object.freeze({
  target: "php-host",
  mode: "php",
  endpoints: Object.freeze({
    start: "api/start.php",
    grade: "api/grade.php",
    preferences: "api/preferences.php",
    finish: "api/finish.php",
    banks: "api/banks.php",
    questions: "api/questions.php"
  }),
  staticDataUrl: "data/questions.json",
  staticEngineScript: "assets/js/static-engine.js",
  capabilities: Object.freeze({
    serverAuthoritative: true,
    keysHiddenFromClient: true,
    authoringSupported: true,
    storageLabel: "SQLite v1 local store (outside public web files)",
    notice: ""
  })
});
