# Working in this repository

- Make routine, reversible edits autonomously within scope and preserve unrelated work. Publishing, paid operations, irreversible actions, and changes to external services require authorization. Reuse authorization already given. Respect tool permissions and higher-priority instructions.
- Keep general rules here. Put detailed plans, workflows, and agent instructions in separate documents as needed. Use existing project skills and docs. Routine tasks do not require extra agents or orchestration.
- Communicate in Russian by default. Repository rules may be in English and task documents in Russian. Write code comments in English and only for non-obvious behavior. Follow the project's localization conventions and use clear language in the UI.

# Engineering

- Inspect relevant code, contracts, and supported runtime versions. Use this project's settings, layout, and commands. Reuse the output of running development servers and watchers when it is sufficient for verification.
- Write simple code with clear names, predictable contracts, and one clear responsibility per component. Add abstractions to solve concrete problems. Avoid hidden side effects.
- Keep business rules and statuses in one place, separate from the UI. Make focused edits, reuse existing solutions, and remove obsolete code only within scope. Split large template and prompt changes into independent steps.

# State and background work

- Give each operation one source of truth. Caches, notifications, UI timers, and animations can reflect state. Execution and persistence must work independently of them.
- Handle delayed, duplicate, out-of-order, and missing events. Retries and reconciliation must restore consistency without repeating side effects. If completion or billing is uncertain, check the outcome before retrying.

# AI and contracts

- The model interprets requests, formulates tasks, and chooses allowed actions and their order. Code owns identity, authorization, scope, argument validation, execution, state transitions, and persistence.
- Resolve targets using explicit context, validated data, or deterministic rules. Do not guess identifiers or substitute keyword matching for interpretation. Routes and UI context are hints. Clarify ambiguity when it affects a consequential action.
- Document tool inputs, outputs, limits, and failure behavior. Keep feature-specific rules out of shared AI code. Use language-specific prompts only where the product requires them.
- Reject conflicts in fields that govern access, ownership, or execution. Accept compatible additions to optional telemetry. Missing telemetry must not block valid operations. Legacy format support must preserve intent, permissions, and action arguments.

# Data and verification

- Keep secrets, tokens, and environment values out of logs, documents, screenshots, and commits. Identify the database before running checks. Prefer read-only checks on shared or production databases. Create identifiable test records only when needed and authorized.
- Run tests that create or reset schemas only on a verified, isolated database. Avoid bulk deletion of production data. Review migration effects and run migrations separately through the project's procedure.
- Reuse existing UI patterns. Choose the smallest check that proves the result. Verify visual and client-side behavior in a browser, including desktop and mobile for responsive changes. Inspect generated files.
- Tests and reviews should verify real contracts. Avoid tests that mirror implementation and restrictions added solely to simplify tests. Report what was verified, what failed, and what remains unchecked.

# Deployment

- Follow the project's deployment procedure. Record required manual steps in a shared checklist such as POST_DEPLOY.md and preserve relevant pending entries.
- For each step, give its order, prerequisites, stop conditions, exact command, whether it changes data, expected result, and whether it recurs. Include only current manual steps for implemented changes. Remove completed entries and keep deferred work in persistent documentation.
