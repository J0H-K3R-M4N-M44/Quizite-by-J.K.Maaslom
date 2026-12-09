# Quizite-by-J.K.Maaslom
A beginner-friendly, responsive web-based quiz and practice engine built on XAMPP (HTML5, CSS3, JavaScript, and modular PHP) supporting multiple-choice and identification items, ergonomic keyboard shortcuts, configurable confirmation prompts, and expandable JSON/MySQL storage.

### Short Repository Tagline (GitHub "About" Box)

A beginner-friendly, responsive web-based quiz and practice engine built on XAMPP (HTML5, CSS3, JavaScript, and modular PHP) supporting multiple-choice and identification items, ergonomic keyboard shortcuts, configurable confirmation prompts, and expandable JSON/MySQL storage.

---

### Full `README.md` Repository Description

#### Overview

A lightweight, modular web application designed for building interactive quizzes, exam simulations, and structured study games in a local XAMPP environment. Structured for high code readability and approachability for developers learning full-stack web fundamentals, the project pairs a responsive frontend with clean, separated PHP endpoints and session-backed state—leaving clear extension points for JSON file persistence or MySQL database integration.

#### Key Architectural & UX Features

* **Responsive Push-Drawer Layout:** Uses a CSS Flexbox/Grid shell with custom properties (`--bg-page`, `--bg-surface`, `--accent-primary`, status tokens) that smoothly pushes the main workspace on drawer toggle and adapts cleanly from mobile viewports to desktop screens.
* **Multi-View State Flow:** Organizes the experience around a setup/hero screen, an active question stage, a feedback/rationale drawer, and a post-run performance summary with missed-item review.
* **DOM-Toggled Question Stage:** Keeps multiple-choice option cards and free-text identification inputs mounted in the DOM and toggles visibility cleanly so state, focus, and transitions remain predictable across mixed question types.
* **Ergonomic Keyboard Controls:** Maps `1–4` and `Q, W, E, R` to on-screen `A–D` option cards without interrupting typing inside identification fields, alongside `Enter` submission support.
* **Configurable Identification Grading:** Supports normalized text comparison—case-insensitive by default and case-sensitive when flagged for acronyms, codes, or initialisms—paired with a user-toggleable "Are you sure?" confirmation prompt stored in session preferences.
* **Modular PHP Endpoint Design:** Separates server responsibilities into focused scripts (`start.php`, `grade.php`, `preferences.php`) backed by shared `bootstrap.php` and `helpers.php` utilities so grading logic and session state stay centralized and easy to inspect.

#### Planned Storage & Backend Roadmap

* **Session-First Baseline:** Tracks active runs, scores, elapsed time, and user preferences via PHP sessions (`$_SESSION`) with zero initial database setup required.
* **JSON Bank & Persistence:** Decouples question banks and attempt logs into structured `.json` files for easy editing, version control, and portability.
* **MySQL Integration:** Adds relational tables for question banks, user settings, and historical attempt analytics while preserving the existing frontend and endpoint contract.

#### Suggested GitHub Topics

`php` `javascript` `html5` `css3` `xampp` `quiz-app` `web-development` `session-management` `json` `mysql`
