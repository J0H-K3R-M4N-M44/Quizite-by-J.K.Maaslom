<?php
session_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>SP 301: Social &amp; Professional Issues — Final Review</title>
  <link rel="stylesheet" href="assets/css/styles.css" />
</head>
<body>
  <div class="app-shell" id="app-shell">
    <!-- Push Sidebar Drawer -->
    <aside class="sidebar-drawer" id="sidebar-drawer" aria-label="Navigation and Preferences">
      <div class="sidebar-header">
        <span class="sidebar-brand">SP 301 Control</span>
        <button type="button" class="icon-btn" id="drawer-close-btn" aria-label="Close sidebar">✕</button>
      </div>

      <nav class="sidebar-section" aria-label="Primary Views">
        <p class="sidebar-label">Views</p>
        <button type="button" class="nav-item is-active" data-nav="hero">🏠 Setup &amp; Hero</button>
        <button type="button" class="nav-item" data-nav="stage">🎯 Active Stage</button>
        <button type="button" class="nav-item" data-nav="summary">📊 Summary</button>
        <button type="button" class="nav-item" data-nav="history">📜 Past Runs</button>
      </nav>

      <div class="sidebar-section">
        <p class="sidebar-label">Topic Filter</p>
        <label class="field-group">
          <span>Module Scope</span>
          <select id="topic-select">
            <option value="all">All Topics (Mixed)</option>
            <option value="Professional Ethics">Module 3: Professional Ethics</option>
            <option value="The Future of Globalization">Chapter 5: Future of Globalization</option>
            <option value="missed">Missed Items Only (Practice)</option>
          </select>
        </label>
      </div>

      <div class="sidebar-section">
        <p class="sidebar-label">User Preferences</p>
        <label class="toggle-row" for="confirm-id-toggle">
          <span>Confirm Identification Answers</span>
          <input type="checkbox" id="confirm-id-toggle" checked />
        </label>
        <p class="helper-note">
          Prompts "Are you sure?" before grading typed identification answers (helpful for case-sensitive acronyms like <code>RA 10173</code>).
        </p>

        <label class="field-group pref-field" for="exam-pace-select">
          <span>Exam Sim Pace</span>
          <select id="exam-pace-select">
            <option value="30">30 sec / item (Speed Drill)</option>
            <option value="45">45 sec / item (Brisk)</option>
            <option value="60" selected>60 sec / item (Standard)</option>
            <option value="90">90 sec / item (Extended)</option>
          </select>
        </label>
      </div>

      <div class="sidebar-footer">
        <p class="shortcut-hint">
          <strong>Shortcuts:</strong><br />
          <code>1–4</code> or <code>Q W E R</code> → Select A–D<br />
          <code>Enter</code> → Submit / Next
        </p>
      </div>
    </aside>

    <!-- Main Workspace (Pushes right when drawer opens) -->
    <div class="main-wrapper">
      <!-- Top Status Bar -->
      <header class="top-bar">
        <div class="top-bar-left">
          <button type="button" class="icon-btn" id="drawer-toggle-btn" aria-expanded="false" aria-controls="sidebar-drawer" aria-label="Toggle menu">
            ☰
          </button>
          <div class="brand-group">
            <span class="brand-badge">SP 301</span>
            <h1 class="brand-title">Final Exam Review</h1>
          </div>
        </div>

        <div class="top-bar-stats" id="status-bar" aria-live="polite">
          <span class="stat-pill" id="stat-mode">Mode: Ready</span>
          <span class="stat-pill" id="stat-progress">Item 0 / 0</span>
          <span class="stat-pill" id="stat-score">Score: 0</span>
          <span class="stat-pill" id="stat-timer">00:00</span>
        </div>
      </header>

      <!-- Main Fluid Container -->
      <main class="container">
        <!-- VIEW 1: HERO / SETUP SCREEN -->
        <section class="view-panel" id="hero-view">
          <div class="hero-card">
            <span class="eyebrow">Social and Professional Issues • Final Term Prep</span>
            <h2>Master Professional Ethics &amp; The Future of Globalization</h2>
            <p class="hero-lead">
              Built around the SP 301 review blueprint with multiple-choice and identification items, instant rationale feedback, ergonomic keyboard controls, and automatic JSON + MySQL run logging.
            </p>

            <div class="mode-grid">
              <div class="mode-card">
                <h3>Exam Simulation</h3>
                <p>Countdown exam mode with low-time warning and auto-submit when time expires.</p>
                <button type="button" class="btn btn-primary" data-start-mode="exam">Start Exam Simulation</button>
              </div>
              <div class="mode-card">
                <h3>Practice &amp; Mastery</h3>
                <p>Untimed study mode with immediate rationales and missed-item review support.</p>
                <button type="button" class="btn btn-secondary" data-start-mode="practice">Start Practice Run</button>
              </div>
            </div>
          </div>
        </section>

        <!-- VIEW 2: QUESTION STAGE -->
        <section class="view-panel is-hidden" id="stage-view">
          <div class="timer-warning is-hidden" id="timer-banner" role="status" aria-live="polite">
            <span id="timer-banner-text">Time running low!</span>
          </div>

          <article class="stage-card" id="question-stage">
            <div class="stage-meta">
              <span class="badge badge-topic" id="q-topic">Professional Ethics</span>
              <span class="badge badge-type" id="q-type">Multiple Choice</span>
            </div>

            <h2 class="question-prompt" id="q-prompt">Loading question...</h2>

            <form id="answer-form" novalidate>
              <!-- Multiple Choice Container -->
              <div class="options-grid" id="options-container" role="radiogroup" aria-labelledby="q-prompt">
                <button type="button" class="option-card" data-index="0" data-key="A">
                  <span class="option-letter">A</span>
                  <span class="option-shortcut">1 / Q</span>
                  <span class="option-text">Option A</span>
                </button>
                <button type="button" class="option-card" data-index="1" data-key="B">
                  <span class="option-letter">B</span>
                  <span class="option-shortcut">2 / W</span>
                  <span class="option-text">Option B</span>
                </button>
                <button type="button" class="option-card" data-index="2" data-key="C">
                  <span class="option-letter">C</span>
                  <span class="option-shortcut">3 / E</span>
                  <span class="option-text">Option C</span>
                </button>
                <button type="button" class="option-card" data-index="3" data-key="D">
                  <span class="option-letter">D</span>
                  <span class="option-shortcut">4 / R</span>
                  <span class="option-text">Option D</span>
                </button>
              </div>

              <!-- Identification Input Container -->
              <div class="id-input-group is-hidden" id="identification-container">
                <label for="identification-input" class="id-label">Type your answer:</label>
                <input
                  type="text"
                  id="identification-input"
                  class="text-input"
                  placeholder="Enter exact term or acronym..."
                  autocomplete="off"
                />
                <p class="id-rule-hint" id="id-rule-hint">Case-insensitive matching</p>
              </div>

              <!-- Inline Confirmation Prompt for Identification -->
              <div class="confirm-banner is-hidden" id="confirm-banner" role="alert">
                <p id="confirm-text">Are you sure you want to submit this answer?</p>
                <div class="confirm-actions">
                  <button type="button" class="btn btn-primary btn-sm" id="confirm-yes-btn">Yes, Submit</button>
                  <button type="button" class="btn btn-ghost btn-sm" id="confirm-edit-btn">Edit Answer</button>
                </div>
              </div>

              <div class="stage-actions">
                <button type="submit" class="btn btn-primary" id="submit-answer-btn">Submit Answer</button>
              </div>
            </form>

            <!-- Feedback & Rationale Drawer -->
            <div class="feedback-drawer is-hidden" id="feedback-drawer" aria-live="polite">
              <div class="feedback-header">
                <strong id="feedback-status">Correct!</strong>
                <span id="feedback-correct-answer"></span>
              </div>
              <p class="feedback-rationale" id="feedback-rationale"></p>
              <button type="button" class="btn btn-primary" id="next-question-btn">Next Question →</button>
            </div>
          </article>
        </section>

        <!-- VIEW 3: SUMMARY SCREEN -->
        <section class="view-panel is-hidden" id="summary-view">
          <div class="summary-card">
            <span class="eyebrow">Run Complete</span>
            <h2>Performance Breakdown</h2>
            <div class="summary-metrics">
              <div class="metric-box">
                <span class="metric-value" id="sum-score">0 / 0</span>
                <span class="metric-label">Total Score</span>
              </div>
              <div class="metric-box">
                <span class="metric-value" id="sum-accuracy">0%</span>
                <span class="metric-label">Accuracy</span>
              </div>
              <div class="metric-box">
                <span class="metric-value" id="sum-time">00:00</span>
                <span class="metric-label">Time Elapsed</span>
              </div>
            </div>

            <div class="missed-section">
              <h3>Review Missed Items</h3>
              <ul class="missed-list" id="missed-list"></ul>
            </div>

            <div class="summary-actions">
              <button type="button" class="btn btn-primary" id="replay-btn">Play Again</button>
              <button type="button" class="btn btn-secondary" id="view-history-btn">View Past Runs</button>
              <button type="button" class="btn btn-ghost" id="back-hero-btn">Back to Setup</button>
            </div>
          </div>
        </section>

        <!-- VIEW 4: PAST RUNS HISTORY -->
        <section class="view-panel is-hidden" id="history-view">
          <div class="summary-card">
            <div class="history-top">
              <div>
                <span class="eyebrow">Saved Attempts</span>
                <h2>Past Runs History</h2>
              </div>
              <div class="history-actions">
                <button type="button" class="btn btn-secondary btn-sm" id="export-json-btn">Export JSON</button>
                <button type="button" class="btn btn-secondary btn-sm" id="export-csv-btn">Export CSV</button>
                <button type="button" class="btn btn-ghost btn-sm" id="refresh-history-btn">Refresh</button>
                <button type="button" class="btn btn-danger btn-sm" id="clear-history-btn">Clear History</button>
              </div>
            </div>
            <p class="helper-note" id="history-status-note">Loaded from JSON primary store with MySQL backup.</p>
            <div class="history-list" id="history-list">
              <p class="helper-note">No runs recorded yet.</p>
            </div>
          </div>
        </section>
      </main>
    </div>
  </div>

  <script src="assets/js/app.js"></script>
</body>
</html>