---
name: admin9-laravel-quality-review
description: "Use only when explicitly invoked as `$admin9-laravel-quality-review` for an evidence-based Admin9 API Laravel review, remediation plan, scoped fix, or verification."
---

# Admin9 Laravel Quality Review

## Scope and permissions

Default to read-only. A review or plan allows inspection, not edits, generated files, cache changes, or database writes. For a plan, pair supported findings with the smallest change and a way to verify it.

Only implement fixes when explicitly requested. If asked to review, fix and verify, continue without a new approval between steps. Check the current diff, preserve others' changes and limit fixes to the authorized findings or target. Stop at an unclear boundary. Do not infer permission for dependency changes, staging, commits, pushes or deployment.

Authorized test runs may include automatic migrations in a verified isolated, disposable SQLite test database (`phpunit.xml` defaults to `:memory:`). Check for connection overrides and stop if isolation is uncertain. Outside that exception, migrations and destructive database operations require explicit authorization.

Check command side effects first. In particular, **`composer docs:api:check` and `composer check` rewrite both API documents**. Never run them in read-only work. Before MySQL integration tests, consult [Concurrency](references/review-standard-v1.md#concurrency).

For Laravel PHP work, use `laravel-best-practices` and follow the repository instructions for documentation, testing and Pint. For behavior changes, add or update regression coverage. Verify the affected paths first, broadening only as warranted. Do not let a formatter or generator overwrite unrelated work.

## Choose the evidence

Trace the requested behavior through its callers and relevant tests. For a local question, read only matching sections as needed: [JWT isolation](references/review-standard-v1.md#jwt-isolation), [Admin permissions](references/review-standard-v1.md#admin-permissions), [Mitoop responses and queries](references/review-standard-v1.md#mitoop-responses-and-queries), [OpenAPI contracts](references/review-standard-v1.md#openapi-contracts) or [Concurrency](references/review-standard-v1.md#concurrency). For a full review, start with [Broad coverage](references/review-standard-v1.md#broad-coverage).

- **Repository fact**: cite current `path:line` or observed command results. A test assertion describes an expectation, not a passing run. Search relevant alternatives before claiming absence.
- **Project design**: cite the requirement or documented decision. A single implementation is not a mandate.
- **Laravel convention**: use version-matched official documentation via Boost `search-docs` when available. **Third-party behavior**: check documentation or source matching the installed version. This local checklist cannot establish either claim.
- **Reviewer inference**: explain how the facts lead to the impact. Assess behavior and change cost, not directory layout, layer names or personal preference.
- **Unknown**: separate insufficient, conflicting or stale evidence from defects. Say what would resolve a material gap.

## Report

Lead with supported findings in risk order: **P0** immediate critical blocker (e.g. reachable unauthorized sensitive action or imminent data loss), **P1** serious near-term risk to a core flow or invariant, **P2** material but non-urgent regression or maintenance risk, **P3** localized low-impact issue. Do not inflate uncertain severity or derive scores, maturity bands or checklist pass/fail verdicts.

For a focused review, give the trigger, evidence, impact and smallest remedy per finding, then relevant `Unknown` items. If none are substantiated, say so within scope. Skip empty sections. For a broad review, summarize coverage, strengths and priorities. After fixes or verification, report changes, actual checks and results, and remaining risks without extrapolating beyond the paths checked.
