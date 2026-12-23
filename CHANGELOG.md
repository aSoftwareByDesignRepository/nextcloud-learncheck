# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.1.6 - 2026-12-23

### Security

- License page attributes are quote-escaped now, closing an attribute injection through user-facing names.

### Added

- Brazilian Portuguese summary and description.

### Changed

- The public-share e2e test revokes its link during cleanup.
- The mutation run mounts the mobile repository read-only.

## 1.1.5 - 2026-12-21

### Fixed

- close the test-v2 audit findings (status truth, resume, a11y, l10n)
- clamp the mobile hero column for long course titles
- close verified concurrency races in progress, completion and prefs
- close authorization and sanitization holes found by the Atlas audit
- resolve every literal used key and mechanize the check
- cohort score bands read attempt projection, not fact table

### Added

- brand icon parity + GDPR export relocation (FM-01/FM-05)
- enrollment-lite hiding + author module preview (FM-07/FM-08)
- content-language true/false labels (FM-04)
- honest module status, resume position, explicit restart (FM-02/FM-03)

### Changed

- settle the dashboard DOM before the focus surgery
- real waits instead of fixed sleeps; WCAG target on the export hint
- changelog for test round V2; companion restart in the contract
- de-flake test-v2 journeys on the shared instance
- attempt lifecycle integration and resume contract entry
- e2e journeys for test-v2 slice + missing session l10n
- refresh license message mirrors
- refresh generated config-transfer and license files

- Resuming an attempt lands on the first unanswered question; the session intro names how many questions are already answered
- Explicit "Start over" on web and companion behind a dialog that names the lost answers; exams cannot be restarted and restarts are capped at 3 per module per rolling 24h
- True/false option labels follow the question's authored content language, including offline packs
- Learners can hide and restore courses without affecting assigned mandatory courses (enrollment-lite)
- Authors and instance admins can preview locked modules read-only, with no progress, dwell or attempt writes
- The GDPR export card moved from Certificates to Settings → Privacy and stays reachable for every signed-in learner
- Instance privacy runbook for user-enumeration settings (ops documentation)

### Added — learning objectives & adaptive practice

- Course-scoped learning objectives with prerequisites, statements and mastery thresholds
- Mastery projection per objective with recency decay, uncertainty and persisted rebuild
- Blueprint validation: coverage, skew, duplicate stems, broken checkpoints — with cached fallback
- Practice session plans (guided/normal/challenge) with module/pool/objective scoping
- Objective map + session plan embedded in companion packs; mobile practice screens
- Recall-first practice with confidence capture, interleaving, diagnostic pretests and misconception heatmaps
- Server-owned study planner projections and evidence-gated calibration insights
- Privacy-preserving study team cards and low-load / pupil-safe practice mode
- Learner-selectable Leitner / FSRS-lite spaced repetition with append-only transition history
- Dual-mode lesson editor (rich/markdown) with protected raw blocks and ACL-aware media streaming
- Versioned acknowledgement statements before completion
- Circle and guest assignment targeting plus obligation escalation, tasks and completion activity
- Configuration transfer packs for test-to-production migration

### Added — first-run usability

- First-run usability pass: honest feedback states, orientation cues and plain-language copy across the learner's first session, on web and companion
- Content-flagging endpoint is now rate-limited per user (429 via the family throttle), closing the A-04 gap
- Session results always show their pass-mark sentence (including "no pass mark set" for legacy attempts); feedback names your own answer next to the correct one; companion sessions start with an intro card and never score stripped online payloads locally
- Course name stays visible mid-session: the web question status line and result heading carry "Course · Question x / n" / "Course · Session complete", and companion Exam/Result headers name their entity instead of bare system words

### Fixed

- Web content-flagging now reaches the real report endpoint (the first-run
  wiring called a route that did not exist and failed with 404), and over-long
  flag reasons are validated instead of overflowing the storage column (500)
- Session-plan/blueprint/mastery endpoints NFR breaches at 5k-question scale
  (shared course-structure scan, lean row reads, removed O(links×questions) mapping)
- Structured logs for validation failures and mastery rebuild start/finish
- Companion sync facts are transactional and append-only; erasure removes sync claims with learner accounts
- Offline sync access is enforced before consuming companion events
- Streak accounting uses user-local activity days, goal completion and timezone-safe team reads
- Completion proofs are never issued for courses without required work
- Web "Report question" now reaches the review queue: it called a nonexistent endpoint (404) and stored free text in a 32-char column (500); failed submits keep the dialog and typed text, and empty reports are rejected

### Security / validation

- Objective + session-plan input boundary hardening (title lengths, unicode/RTL,
  prereq cycles incl. cross-course, revision rules, size/mode/scope validation)

## 1.0.0 — 2026-12-01

Initial release.

- Course paths with lessons, quiz checkpoints, exams, sequential unlocking, dwell evidence and acknowledgement-gated completion
- Six question types, media attachments, CSV import, flashcards, practice sessions, readiness and weak-spot practice
- Assignments with availability windows, recurrence, voluntary decline, waivers, reminders and compliance matrix exports
- Immutable completion records, signed PDF certificates, public verification and audit-pack export
- Privacy-scoped reports, GDPR self-export, formula-safe CSV/ODS exports
- Optional gamification with streaks, XP, badges and triple-gated pseudonym leaderboards
- Hardened anonymous public practice links with isolated storage and retention controls
- Role- and license-gated AI authoring assistance using the instance AI provider
- Companion synchronization API and integration facades for the Check app family
