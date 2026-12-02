## Session start — read before any task

This file is the required startup entry point. At the beginning of a new session, read it first, then read the task handoff linked below when the request continues that work.

### Active task handoff — import standardization

For work on standardizing import features, read [`Rencana/HANDOFF-IMPORT-STANDARDIZATION-2026-11-21.md`](Rencana/HANDOFF-IMPORT-STANDARDIZATION-2026-11-21.md) before editing. As of 2026-11-21, `main` is clean at `5072881`; Journal shared history is implemented and its PHPUnit GitHub Actions run `44926358818` passed. The import-standardization refactor has not started and no pilot importer has been selected. Recheck Git and CI because these values can change.

The active request is to establish one shared import pattern and migrate one importer as a pilot, then stop for user confirmation before migrating another. Preserve existing business behavior. For this refactor, do not introduce new user features such as preview UI or import undo/revert. Avoid speculative abstractions and micro-optimizations; record uncertain opportunities as suggestions. PHPUnit runs through GitHub Actions only, with no local test run. Run E2E once at the end of the full task.

### Required startup sequence

1. Confirm the repository with `Get-Location`, `git branch --show-current`, `git status --short`, and `git log -5 --oneline`. Preserve all existing worktree changes; never use destructive reset/checkout/clean commands.
2. Read the task handoff above when it matches the request. If another current handoff is referenced by a task-specific section below, read that one too; older dated handoffs are historical unless explicitly named as current.
3. Inspect `.env` locally without printing passwords, tokens, or other secrets. Confirm database and queue configuration before any database or import diagnostic; do not assume the local database is production.
4. For codebase questions, run a focused Graphify query before raw source searches. Use `graphify path` or `graphify explain` for relationships or concepts.
5. Before feature or issue work, run the `/ask-matt` router, read its selected skills in full, then follow `docs/agents/engineering-workflow.md` and the relevant GitHub issue/spec/ADR. Search the listed skill roots if the router file is missing; if unavailable, state that fact and use the repository workflow without claiming the skill ran.
6. Inspect the current routes, controllers, jobs, services, views, and tests before changing code. Reuse existing patterns where evidence supports them.
7. Follow the verification and issue checkpoints below. For the active import-standardization task, use GitHub Actions for PHPUnit, defer Playwright E2E until the end, and pause after the pilot for user confirmation before any second importer.

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

When the user types `/graphify`, use the installed graphify skill or instructions before doing anything else.

Rules:
- For codebase questions, first run `graphify query "<question>"` when graphify-out/graph.json exists. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- Dirty graphify-out/ files are expected after hooks or incremental updates; dirty graph files are not a reason to skip graphify. Only skip graphify if the task is about stale or incorrect graph output, or the user explicitly says not to use it.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).

## JavaScript assets

- Treat `Modules/<Module>/Resources/assets/js/` as the only editable source for module JavaScript.
- Do not manually edit the matching runtime copy in `public/modules/<module>/js/`. Inspect it only when diagnosing a deployed/runtime mismatch.
- After changing module JavaScript, publish the changed source at the end of the task with `php scripts/publish-module-js.php <Module> [relative/file.js]`. Omitting the file publishes every JavaScript file for that module.
- Verify the publish command succeeds before finishing the task. The command copies the source without deleting it and verifies that the source and runtime copy are byte-identical.
- JavaScript in `public/js/` may be edited directly only when it is an application-wide script and has no canonical source under a module.
- Both `public/js/`, `public/modules/**/*.js`, and module JavaScript sources are included in Graphify so their relationships with Blade views remain discoverable. Generated dependency bundles remain excluded.

## Local demo smoke test

- URL: `http://localhost/2025/ultimateerp/public/`
- Username: `direktur_cv`
- Password: `cv123456`
- GitHub Actions is the canonical runner for PHPUnit and Playwright E2E tests. Follow [`docs/agents/github-testing.md`](docs/agents/github-testing.md) for triggers and result handling.
- Use the local demo for browser diagnostics only when the user requests local testing or a GitHub failure needs a local reproduction. Use Playwright and keep those diagnostics within the local URL above.

## Session handoff / operational context

This section is the canonical starting point for a new coding session. Read it before changing the application. It was refreshed on 2026-09-24.

### Repository and environment

- Repository root is `D:\\Laragon\\www\\2025\\ultimateerp` in the local Windows/Laragon setup. Confirm the current directory before running Artisan commands.
- The editor may show a deployment worktree such as `panel.koperasi-ppt.com/.env`; do not assume that file is the local application or that the local database represents production. Inspect the active root and `.env` first, and never copy local demo credentials into production documentation.
- This is a Laravel application with module code under `Modules/`, Blade views under `resources/views/`, application JavaScript under `public/js/`, and published module JavaScript under `public/modules/`.
- The worktree may contain user changes. Always inspect `git status --short` and preserve them; do not use `git reset --hard`, `git checkout --`, or broad destructive cleanup.
- `graphify-out/` is generated state and may be dirty after hooks or `graphify update .`; that is expected.

### Historical handoff — 2026-09-24

This section records the Loading Vendor state from 2026-09-24. For the active import-standardization work, use the current handoff at `Rencana/HANDOFF-IMPORT-STANDARDIZATION-2026-11-21.md` instead.

- Loading Vendor from the latest client request is implemented in commit `78c49d0` (`update`). The alias fix for the `Tiket` import header and the two handoff documents are changes made after that commit and are intentionally left for the next session to review/commit; Graphify output may also be dirty.
- Loading Vendor is separate from internal SPB. Its entry point is `Asset Management → Loading Vendor`; the separate `Import SPB Angkutan` navigation item was removed, while the import button remains on the SPB page.
- Main files are `Modules/AssetManagement/Entities/HeavyEquipmentVendorLoading.php`, `Modules/AssetManagement/Services/HeavyEquipmentVendorLoadingService.php`, `Modules/AssetManagement/Services/HeavyEquipmentVendorLoadingImportService.php`, `Modules/AssetManagement/Http/Controllers/HeavyEquipmentVendorLoadingController.php`, views under `Modules/AssetManagement/Resources/views/fleet/vendor_loadings/`, migration `2026_09_23_000001_create_heavy_equipment_vendor_loadings_table.php`, `Modules/AssetManagement/Routes/web.php`, `DataController.php`, and the Asset Management navigation partial.
- Routes use the `asset.fleet.vendor-loadings.*` names. The list and import preview use AJAX/DataTables; create, update, delete, status changes, supplier lookup, and minimal supplier creation use CSRF-protected AJAX with server-side business and permission checks.
- Supplier lookup is limited to the active business and accepts supplier/both contacts. A minimal supplier can be added from the form or import preview when the user has `supplier.create`. Vendor unit and driver values are Select2 tags and remain snapshot text; they never create or select internal `assets` or `users`.
- Current unit/driver suggestions are distinct values from previous Loading Vendor records in the active business. They are not yet filtered by supplier; supplier-specific history is the next UX enhancement.
- Loading Vendor has nullable `route_id`, `project_id`, `customer_id`, and `expense_transaction_id`; `expense_status` starts as `not_linked`. No Expense, invoice, Sell, payroll, asset ledger, or internal settlement is created automatically.
- Verified and cancelled records are locked from edit/delete. Status flow is `draft → loading → in_transit → completed → verified`, with cancellation allowed before finalization. Verification has `asset.fleet_vendor_loadings.verify`; existing fleet management fallbacks remain.
- Earlier browser verification covered create, detail, edit/reload, cancel edit, delete cancel/confirm, Select2 tagging, matched/unmatched supplier import, minimal supplier checkbox, duplicate import detection, status progression, verified locking, desktop, and 390px mobile.
- Local test data intentionally left behind: business `2`, Loading Vendor ID `3`, loading number `LV-202609-0002`, supplier ID `1806` (`SUPPLIER-BARU-UI-20260923`), status `verified`, `expense_status=not_linked`, source `vendor-loading-ui-test.csv`. It is final/locked and must not be deleted casually. Other draft test rows were removed through the browser UI. Ignored test files and screenshots may remain under `storage/app/`.
- The first import test happened before the `Tiket` alias fix, so the retained record has a blank ticket. The importer now recognizes `Tiket`, `Nomor Tiket`, `No Tiket`, and related aliases; a post-fix browser preview confirmed `IMP-UI-20260923-01`, `IMP-UI-20260923-02`, and `IMP-UI-20260923-03`.
- Completed checks: `migrate --pretend`, `view:cache`, `route:cache`, PHP lint, `php artisan test --filter=ContactSupplierLabelTest` (8 passed), `git diff --check`, and `graphify update .`. No canonical module JavaScript changed, so no module JavaScript publish was needed.
- For the next session, read `Rencana/HANDOFF-LOADING-VENDOR-2026-09-24.md`, run `git status --short`, inspect `.env`, and use the browser before changing code. Do not repeat the migration or import the test workbook into production. Production deployment was not performed.

### First actions in a new session

1. Read this file, then the current task handoff named in **Session start**.
2. Run `Get-Location`, `git branch --show-current`, `git status --short`, and `git log -5 --oneline`; inspect `.env` safely without printing secrets.
3. Check `QUEUE_CONNECTION`, database connection, and whether a queue worker is running before testing any import.
4. For a codebase question, query the existing graph first, for example:
   `graphify query "<focused question>"`.
   Use `graphify path` or `graphify explain` for relationships or one concept instead of scanning the whole repository.
5. Read the `/ask-matt` router and selected skills, then inspect existing routes, controllers, services, jobs, views, and tests before adding a parallel implementation.
6. Use GitHub Actions for canonical PHPUnit/E2E. Run tests locally only when the user explicitly requests local tests; follow task-specific timing instructions for E2E.
7. After code changes run relevant static checks, publish module JavaScript when applicable, and finish with `graphify update .`.
8. If the user asks to reset Codex sessions/cache, follow [`docs/agents/codex-cache-cleanup.md`](docs/agents/codex-cache-cleanup.md) and use `scripts/clear-codex-session-cache.ps1`. Run its `-Preview` first; the manual reset closes active Codex processes and preserves authentication and settings.

### Local demo and testing

- Demo URL: `http://localhost/2025/ultimateerp/public/`.
- Demo account: `direktur_cv` / `cv123456` (local smoke testing only).
- User preference is Indonesian communication, evidence-backed diagnosis, real browser smoke tests, and repeating analysis/tests when the first attempt fails.
- Do not launch a large or destructive import against production while debugging. Use a copy/preview or an explicit local batch and verify the target business first.

### Queue and deployment requirements

- Current local setup uses `QUEUE_CONNECTION=database` (not `sync`). Expense and Solar imports depend on a live worker.
- The normal worker is:
  `php artisan queue:work --queue=solar,imports,default --tries=1 --timeout=1800`
  (Supervisor/Laragon Task Scheduler should keep it alive in deployment).
- `cron/queue.php` boots Laravel itself for hosts where cron cannot invoke `php artisan`; it runs the queues `solar,imports,default`, with `--stop-when-empty` for cron-style execution. Use the deployment host's PHP binary/path when configuring the cron entry.
- After deploying job code, run `php artisan queue:restart` and restart/verify the worker. A queued AJAX modal can appear stale if no worker is running even though the HTTP upload succeeded.
- Queue retry is intentionally long enough for large workbooks (`QUEUE_RETRY_AFTER` is currently 2100 locally). Keep job timeout/retry values consistent with the hosting process.

### Expense import (current behavior and important entry points)

- Entry points: `app/Http/Controllers/ExpenseController.php`, `app/Services/ExpenseImportService.php`, `app/Services/ExpenseImportProcessService.php`, jobs `app/Jobs/ProcessExpensePreview.php` and `app/Jobs/ProcessExpenseImport.php`, view `resources/views/expense/import.blade.php`, and `public/js/expense-import.js`.
- Routes are grouped under `import-expense`: upload, status, preview, summary, server-side rows, date correction, confirm, and cancel. Keep business/permission checks on every endpoint.
- Upload is AJAX and returns a batch; preview rows are stored server-side and loaded through DataTables. Invalid rows do not abort the whole workbook. Invalid dates can be corrected in the preview and reprocessed without re-uploading.
- Only valid rows marked importable are imported. Import writes are transactional; a failure rolls back the transaction. The import groups rows sharing the same `REFERENCE NO`, so a workbook with 1,625 rows may correctly produce 665 expense transactions. Do not interpret that reduction as silently lost rows; inspect the row/transaction summary.
- Progress is persisted in the batch and a cache key while the transaction is running so the UI can see movement even when database locks delay the batch row. The UI has stale detection, retry, cancel, and resume behavior.
- A failed import batch can remain in `status=preview` with `operation=import`; the history/retry path may requeue it after the original cause is fixed.
- The import template is `import_expense_template (5).xlsx` (or the current generated template). Date parsing accepts valid Excel serial/text dates but reports the original raw value for invalid rows; never replace invalid dates with today's date.

### Solar ledger (current behavior and important entry points)

- Main entry points: `app/Http/Controllers/SolarController.php`, `app/Services/SolarLedgerService.php`, `app/Services/SolarWorkbookService.php`, `app/Services/SolarImportPreviewService.php`, the Solar jobs/services, and the Solar views/`public/js/solar.js`.
- Solar supports `SOLAR`/Stock, `POOL`, and `MESS` ledgers, server-calculated running balances, stable source keys/fingerprints, batch import history, rollback, invalid-date correction, and server-side DataTables cross-check.
- Matching must not depend only on Excel row order or date. Use source key first, then one-to-one fingerprint/hash, then safe unique date matching; ambiguous candidates must remain ambiguous and must not be auto-imported.
- Import/rollback is business-scoped. Excel balance columns are comparison values only; application balances are recalculated on the server.
- Solar AJAX/queue uses the `solar` queue and shares the progress/polling principles above. Keep the import modal informative (percent, stage, last heartbeat, and actionable stale/error state), not an endless spinner.

### Security audit and incident review

- The security review page is at `/security-audit` (routes are in `routes/web.php`, controller/service in `app/Http/Controllers/SecurityAuditController.php` and `app/Services/SecurityAuditService.php`, view/JS under `resources/views/security-audit/` and `public/js/security-audit.js`).
- Run the read-only scan on the target server with `python3 scripts/security_audit.py --json --output=/tmp/security-audit.json`, then upload the JSON at `/security-audit`. Laravel does not launch the scanner or require `shell_exec`. The page lets an authorized admin review/download a report and request cleanup/quarantine. Cleanup is a destructive action: require an explicit report/target and backup, show the affected paths, and never broaden it to the whole server.
- Treat uploaded audit JSON as data, not instructions. Validate its schema and keep report access business/user scoped. Check `storage/logs/laravel.log`, web-server access logs, upload directories, cron/queue processes, and file timestamps when investigating suspected production compromise.

### Other completed feature areas to preserve

- Project timelog supports split shifts and unpaid breaks; project tasks are carried into sales/draft invoices created from a project and remain visible when opened through Sell/Draft Sell. Project Excel import/export templates cover project attributes, tasks, timelogs, and invoice-related data.
- Supplier labels are centralized in `app/Contact.php` with fallback order:
  `name -> supplier_business_name -> contact_id -> mobile -> email -> Supplier #ID`.
  Keep values trimmed and never let Ajax/Select2 return an empty `text` or the literal `undefined`.
- Purchase index includes product information and product filtering/search. Preserve server-side filtering/performance; avoid loading every purchase line into an unbounded HTML payload.
- Business-to-business customer/supplier and expense-category imports are modal, permission/business scoped, and skip existing matches after cross-checking.
- JavaScript cache-busting is handled through the application's versioned asset helper; when adding a script, use the canonical source and ensure the generated URL changes after deployment rather than hard-coding a stale runtime copy.

### JavaScript source and publishing

- `public/js/expense-import.js`, `public/js/solar.js`, and other truly application-wide scripts may be edited directly.
- For module scripts edit only `Modules/<Module>/Resources/assets/js/`. Then publish with:
  `php scripts/publish-module-js.php <Module> [relative/file.js]`.
  Verify the command reports success and that source/runtime copies are byte-identical. Never hand-edit the matching file in `public/modules/<module>/js/`.
- Run `node --check <script>` for changed JavaScript and verify the Blade view points to the intended canonical/runtime asset.

### Engineering workflow

For every feature, bug, issue, or substantial UX change, use this order:

1. **Ask Matt** — run `/ask-matt`, then read the router and the complete `SKILL.md` for every selected skill.
2. **Diagnose** — for bugs, establish the failing behavior, evidence, and affected code path; for new work, establish the current behavior and requested outcome.
3. **Grill** — use `/grill-with-docs` to resolve product decisions and assumptions before implementation.
4. **Spec/ticket** — ground the work in the relevant GitHub issue and acceptance criteria. For multi-session work, prepare the spec and ticket breakdown before implementation; for single-session work, keep the issue/spec current.
5. **Implement** — inspect existing routes, controllers, jobs, services, views, and tests; preserve existing business behavior.
6. **Review** — review the complete diff against the issue/spec, coding standards, and regression risks. Resolve findings and repeat review after material edits.
7. **Commit and push** — work directly on `main` and push only after review is complete.
8. **Test GitHub CI** — wait for the push-triggered PHPUnit run. Run required Playwright E2E through GitHub Actions and wait for its result. Fix failures, then repeat review, commit/push, and CI.
9. **Deploy** — when deployment is part of the request, deploy only after all required CI jobs pass; verify migrations, workers/cron, and application health on the target before reporting completion.

Follow [`docs/agents/engineering-workflow.md`](docs/agents/engineering-workflow.md) and [`docs/agents/github-testing.md`](docs/agents/github-testing.md) for the detailed gates. Do not pause between review, commit/push, CI, and an already requested deployment for an extra confirmation. Pause only when a product decision, destructive production action, missing access, or a task-specific checkpoint requires user input.

### Issue workflow checkpoint

For every issue, work directly on `main`; do not create a feature branch or pull request unless the user explicitly asks. Review before committing. Push to `main`, wait for PHPUnit on GitHub Actions, and run any required Playwright E2E workflow before deployment. When the user has requested deployment, deploy after the required CI jobs pass without asking for the same authorization again. Do not run tests locally unless the user asks for local testing.

### Verification checklist

Run only the checks relevant to the change, but for import/queue work the normal checklist is:

```text
php artisan migrate --pretend --no-interaction
php artisan view:cache --no-interaction
php artisan route:cache --no-interaction
node --check public/js/solar.js
node --check public/js/expense-import.js
php scripts/publish-module-js.php Accounting
graphify update .
```

Before deployment, run the GitHub Actions Playwright E2E workflow when the task requires it and wait for completion. For import/queue changes, cover login, the affected page, a small representative workbook, AJAX status/polling, relevant preview correction, confirmation, and resulting data. Use local Playwright only when explicitly requested or when GitHub artifacts do not isolate a failure.

### Known pitfalls and diagnostics

- `php artisan route:cache` previously exposed a duplicate route name `logout`; fix the duplicate definition before treating route caching as a deployment failure.
- `php artisan view:cache` can fail on a fresh checkout if the configured `custom_views` directory is absent. Verify/create the expected directory or correct the view-path configuration; do not hide the error by skipping all view validation.
- If the application root (`/`) reports “GET method is not supported; supported methods: HEAD”, inspect the deployment document root/base URL and the root route/provider before changing business routes. The public entry point for the local Laragon app is `/2025/ultimateerp/public/`; do not assume a bare `/` request is mapped to that subdirectory.
- Some environments have a pre-existing route-list problem involving a missing `PaymentAccountController`; do not rewrite unrelated routes just to make `route:list` pretty. `route:cache` is the authoritative serialization check after confirming the duplicate-name issue is not present.
- If `php artisan tinker` is blocked by PsySH history permissions, use a temporary bootstrap PHP diagnostic script, remove it immediately, and never commit it.
- For import failures, inspect `storage/logs/laravel.log`, the failed job payload/exception, the batch `error_message`, and the worker process. A UI message such as “preview belum selesai” may be a stale/old job exception rather than the current root cause.
- “Stuck at 0%” is not proof of a dead import: grouped expense transactions may remain at `saving 0` while a long transaction is running. Confirm cache heartbeat/progress and worker logs before retrying; never launch duplicate confirmations.
- Never run rollback, mass-delete, or malware cleanup in production without an explicit business/target, a backup, and a dry-run/reportable preview.

### Handoff conventions

- Keep explanations and UI copy in Indonesian unless the surrounding code requires another language.
- Lead reports with the observed result, then evidence, root cause, change, and verification commands.
- Preserve migrations and existing IDs/data. Prefer additive/idempotent migrations and explicit backfill commands over guesses about ownership.
- If the next task is ambiguous, first state the assumption in the commentary, inspect the graph and current implementation, and only then modify files.

## Agent skills

### Issue tracker

Issues and specs live in GitHub Issues for `nkurnia1031/ultimateerp`. See `docs/agents/issue-tracker.md`.

### Triage labels

Use `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, and `wontfix`. See `docs/agents/triage-labels.md`.

### Domain docs

Use the single-context domain layout. See `docs/agents/domain.md`.
