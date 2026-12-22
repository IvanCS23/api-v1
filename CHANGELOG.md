# Changelog

## [Unreleased] — 2026-11-19

### Added
- `ARCHITECTURE.md`: target services architecture (modular monolith with a service layer), module map, layer rules, design patterns, and Mermaid diagrams (services architecture and invoice issuance flow).
- `PLAN.md`: analysis of the current architecture (problems P1–P10) and a phased migration plan (Phase 0–5) with per-branch checklist and risks.

### Notes
- Created the `staging` branch from `origin/master` (`e35e6c4`); the local `master` was 17 commits behind.
- Lessons: the codebase already has a service layer (dozens of service classes, a PAC contract, policies, tenant scope); the work is to make the layers consistent and enforced. Four list endpoints (clients, products, employees, quotes) load every row and are the main performance risk.
