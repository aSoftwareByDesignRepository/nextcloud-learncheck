# LearnCheck for Nextcloud

Provable training where your data lives: courses, question pools, flashcards, timed exams, assignments, compliance reporting and verifiable certificates inside your own Nextcloud.

LearnCheck is built for organizations that need mandatory training evidence without exporting learner data to an external LMS, and for learners who want phone-friendly practice without a separate content silo.

## Features

- Ordered course paths with lessons, quiz checkpoints and exam gates
- Sequential unlocking, minimum dwell time and explicit completion acknowledgement for compliance lessons
- Six question types: single choice, multiple choice, true/false, free text, numeric and ordering
- Flashcards with spaced repetition, practice quizzes, readiness scoring and weak-spot sessions
- Assignments for users, groups or the whole instance, including availability windows, due dates, recurrence, decline/waiver handling and compliance matrices
- Immutable completion records and signed PDF certificates with QR/public verification links
- Role-aware reports: learner transcript, certificate wallet, pool health, cohort/compliance reports, usage report and GDPR self-export
- Optional gamification: streaks, XP, badges and opt-in pseudonymized leaderboards
- Public practice links that store anonymous attempts in isolated tables and never touch learner state
- Optional author-only AI assistance through the instance's configured Nextcloud AI provider; disabled by default, draft-only, role- and license-gated
- German and English interface

## Clear limits

- LearnCheck is not a full LMS: no SCORM/xAPI, grading book or live multiplayer.
- Exams require connectivity; anonymous public links are practice-only.
- Attempts, responses, completion records and audit ledger entries are append-only.
- Declared databases: MySQL/MariaDB and PostgreSQL.

## Requirements

- Nextcloud 32–35
- PHP 8.2–8.5
- MySQL/MariaDB or PostgreSQL

## Installation

Install from the Nextcloud App Store when published, or copy a release archive into `custom_apps/learncheck` and enable the app:

```bash
php occ app:enable learncheck
```

The app creates its `lrc_*` tables and default role groups during installation/upgrade. Removing the app runs the uninstall repair flow and drops LearnCheck-owned tables and app configuration.

## Roles and access

Instance administrators configure the access door in the app settings. LearnCheck uses the groups `lrc_authors`, `lrc_managers` and `lrc_admins` by default; explicit app administrators can also be assigned without making them Nextcloud administrators.

## Administration

### Access and roles

Use **LearnCheck → Settings → Access** to choose between open instance access and restricted access. Restricted mode can allow selected users and groups without handing out Nextcloud administrator rights. The default role groups are `lrc_authors`, `lrc_managers` and `lrc_admins`; explicit app administrators can be named separately.

### Public practice links

Public links expose practice questions only — never exams, assignments, leaderboards or learner state. Tokens are random 128-bit values and are stored only as hashes. Anonymous answers are written to the isolated `lrc_anonattempt`/`lrc_anonresp` tables, not to learner attempts or responses.

The public perimeter is deliberately rate-limited: question-session starts are capped per client IP (30 per hour by default), answer submission has its own public bucket, submissions require a server-measured minimum elapsed time after the questions are issued, and the browser form carries a hidden honeypot field whose filled submissions are discarded without persistence. Instance administrators can disable the whole surface with the public-shares toggle, inspect start/answer counters in **Settings → General**, revoke individual links as authors, or use the admin mass-revoke action during abuse incidents. Revoked, expired and unknown tokens intentionally return the same 404 shape.

### Privacy and retention

Anonymous public-practice attempts are retained for 12 months by default and can be aged out earlier or later through the anonymous-retention setting. Individual learner answers are append-only while retained and are kept indefinitely by default; administrators can instead choose a 24, 60 or 120 month response-retention horizon. The daily retention job removes answer rows older than that horizon, removes dependent review rows, and detaches question-report references while completion records and certificate proofs remain intact. AI job metadata is purged after 90 days, and daily AI usage buckets are authorization counters rather than a usage history.

### AI assistance

AI assistance is off by default. Enabling it requires the explicit data-protection acknowledgement, an author role, and the relevant feature switches. Per-user and per-instance daily budgets limit cost exposure; draft generation never publishes content without an author reviewing it.

### Companion licensing

Companion license state is managed in the app's License page. Learners remain read-only when a seat assignment or license is removed; administrators can inspect seat usage there instead of editing app configuration directly.

## Companion app and license

The web app is AGPL-licensed and free. The official mobile companion is a licensed add-on for organizations and schools. License management is available inside the app's License page.

## Security

Please do not report vulnerabilities in public issues. See [SECURITY.md](SECURITY.md).

## License

[AGPL-3.0-or-later](LICENSE)
