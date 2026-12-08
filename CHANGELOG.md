# Changelog

## Unreleased

### Added — learning objectives & adaptive practice

- Course-scoped learning objectives with prerequisites, statements and mastery thresholds
- Mastery projection per objective with recency decay, uncertainty and persisted rebuild
- Blueprint validation: coverage, skew, duplicate stems, broken checkpoints — with cached fallback
- Practice session plans (guided/normal/challenge) with module/pool/objective scoping
- Objective map + session plan embedded in companion packs; mobile practice screens

### Fixed

- Session-plan/blueprint/mastery endpoints NFR breaches at 5k-question scale
  (shared course-structure scan, lean row reads, removed O(links×questions) mapping)
- Structured logs for validation failures and mastery rebuild start/finish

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
