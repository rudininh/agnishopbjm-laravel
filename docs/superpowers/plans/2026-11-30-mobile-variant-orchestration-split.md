# Mobile Variant Orchestration Split Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Complete Task 6 of `2026-11-30-mobile-three-marketplace-variant-editor.md` in four reviewable units: durable attempts, Agni source, target fan-out, and HTTP recovery.

**Architecture:** A small attempt service owns the immutable before-HTTP marker and no-replay rule. The existing run service coordinates one step at a time, records opening stock before Agni writes, then sends Gita and TikTok independently. The final task exposes correction and recovery through authenticated HTTP while keeping GET database-only.

**Tech Stack:** Laravel 11, PHP 8.2, PostgreSQL/SQLite tests, PHPUnit 10, account-aware Shopee/TikTok gateways.

## Global Constraints

- Parent product metadata is never edited. SKU and variation values are shared across accounts; price/image values may differ by account.
- Stock Master is the inventory source. For new variants, record opening stock exactly once before the first marketplace POST; a rejected Agni mutation leaves that baris unlinked.
- Fixed order: Shopee Agni, Shopee Gita, TikTok Agni. Missing target parent is skipped; missing target variant is added. Other target failures do not roll back verified accounts.
- A durable attempt row is inserted before every marketplace POST. An uncertain result is verified by GET and is never re-POSTed. A proven pre-POST failure may be corrected explicitly.
- GET run/source is database-only; no marketplace HTTP, token refresh, or run mutation. All HTTP endpoints require Sanctum.
- Tests use fake marketplace HTTP; no live writes.

---

## File Map

| File | Responsibility |
| --- | --- |
| `backend/app/Services/MobileVariantAttemptService.php` | One mutation attempt, safe result classification, and no-replay. |
| `backend/app/Services/MobileVariantRunService.php` | One-step source and destination orchestration. |
| `backend/app/Services/MobileVariantTiktokGateway.php` | TikTok preflight before attempt marker. |
| `backend/app/Http/Controllers/MobileVariantController.php` | Authenticated step/correct endpoints. |
| `backend/routes/api.php` | New POST routes. |
| `backend/tests/Feature/MobileVariantAttemptTest.php` | Durable attempt and ambiguous response cases. |
| `backend/tests/Feature/MobileVariantSourceRunTest.php` | Stock Master and Shopee Agni sequence. |
| `backend/tests/Feature/MobileVariantTargetRunTest.php` | Gita/TikTok continuation and partial outcomes. |
| `backend/tests/Feature/MobileVariantRunApiTest.php` | HTTP validation, correction, reload, and safe snapshots. |

### Task 1: Durable mutation attempt lifecycle

**Files:** Create `MobileVariantAttemptService.php`, `backend/tests/Feature/MobileVariantAttemptTest.php`; modify `MobileVariantTiktokGateway.php` only to move fallible preflight GETs out of the no-argument send closure.

**Interfaces:** `MobileVariantAttemptService::dispatch(string $runId, string $accountKey, string $kind, int $sequence, callable $prepare, callable $verify): array`. `$prepare()` performs all fallible read/preflight work and returns a no-argument closure that makes exactly one POST. `$verify()` performs GET-only readback. Return `{outcome: verified|rejected|submitted_unverified|not_sent, result: array}`. `reconcile(string $runId, string $accountKey, string $kind, int $sequence, callable $verify): array` never POSTs.

- [ ] **Step 1: Write failing tests.** Cover preflight exception with zero attempt rows; one accepted POST and readback; explicit rejection; timeout after marker followed by GET-only reconcile; repeat dispatch of an unresolved attempt never calls `$prepare` or POST; two callers contending for one attempt produce one row/POST. In TikTok gateway test, ensure ownership preflight occurs in `prepareSubmission`, before the returned closure is invoked.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantAttemptTest.php tests/Feature/MobileVariantTiktokGatewayTest.php`.
- [ ] **Step 3: Implement.** Use `mobile_variant_attempts` unique `(run_id,account_key,mutation_kind,sequence)` plus a run-row lock and an in-progress owner token/lease; if the current schema lacks claim columns, add a focused follow-up migration. Call `$prepare` before inserting attempt. A preflight exception returns `not_sent` without an attempt row. Insert the attempt transactionally before invoking the returned closure. Never invoke it again for an existing attempted row. After timeout, call `$verify` only; on inconclusive readback keep `submitted_unverified`.

```php
$send = $prepare(); // All fallible pre-POST GETs happen here.
DB::transaction(fn () => DB::table('mobile_variant_attempts')->insert([
    'run_id' => $runId, 'account_key' => $accountKey, 'mutation_kind' => $kind,
    'sequence' => $sequence, 'attempted_at' => now(), 'outcome' => 'attempted',
]));
try { $accepted = $send(); } catch (\Throwable) { return $this->reconcile($runId, $accountKey, $kind, $sequence, $verify); }
```

- [ ] **Step 4: Run GREEN.** Run both focused test files and relevant legacy TikTok variant tests. Confirm `GET` recovery sends no POST.
- [ ] **Step 5: Commit.** Commit service, gateway adjustment, migration if needed, and tests as `feat: persist mobile variant mutation attempts`.

### Task 2: Stock Master and Shopee Agni source sequence

**Files:** Modify `MobileVariantRunService.php`; create `backend/tests/Feature/MobileVariantSourceRunTest.php`.

**Interfaces:** `MobileVariantRunService::step(string $runId): array` advances at most one preparation/upload/mutation/verification action. It uses Task 1 `dispatch` and existing `MobileVariantStockMaster::recordInitialStock/linkVerifiedAgni`.

- [ ] **Step 1: Write failing tests.** Add variant: fresh snapshots → identity plan → one opening Stock Master row → Shopee Agni tier/model/price/stock steps → exact readback → linked listing. Edit variant: preserve owner/ledger, remote ID pin, update SKU and price, stock from Stock Master. Rejected Agni leaves new stock row without mapping and does not start targets. Timeout leaves attempted marker and repeated step uses readback only.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantSourceRunTest.php`.
- [ ] **Step 3: Implement.** Resolve fresh Shopee Agni, Gita, and TikTok snapshots through their gateways, then prepare and pin the identity; save a source plan in run state. Task 3 will revalidate each target before its write. Call `recordInitialStock` before Shopee POST. For each Shopee mutation kind, invoke Task 1 attempt service and advance only after appropriate acceptance/readback. Call `linkVerifiedAgni` only after full Agni verification. Capture `source` account result and `stock_master_id` in safe state. Lease/guard protection wraps the step; a second concurrent step returns current snapshot without a second POST.

```php
if ($state['phase'] === 'stock_recording') {
    $state['stock_master_id'] = $stocks->recordInitialStock($runId, $state['plan']);
    $state['phase'] = 'agni_submitting';
    return $this->save($runId, $state);
}
```

- [ ] **Step 4: Run GREEN.** Run source-run, attempt, draft, identity, stock tests; run the full backend suite once before commit.
- [ ] **Step 5: Commit.** Commit source service and tests as `feat: run Agni mobile variant source steps`.

### Task 3: Gita and TikTok target continuation

**Files:** Modify `MobileVariantRunService.php`; create `backend/tests/Feature/MobileVariantTargetRunTest.php`.

**Interfaces:** `step(string $runId): array` continues after verified Agni. Account results are keyed by the fixed account key and expose `action`, `status`, `message`, and proven remote IDs where available.

- [ ] **Step 1: Write failing tests.** Gita missing parent is skipped while TikTok proceeds. Gita/TikTok missing variant is added. A blocked Gita contract does not stop TikTok. Gita success followed by TikTok timeout retains Gita verified and sends TikTok once. TikTok review status remains under_review. Correct account price/image and Stock Master stock are sent. Terminal verified/skip/rejected runs release guard; unresolved attempts retain it.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantTargetRunTest.php`.
- [ ] **Step 3: Implement.** Prepare each target snapshot and identity against the same source pin. Use the account gateway's upload and mutation plan one bounded step at a time. Call Task 1 attempt service per mutation kind; verify before updating `marketplace_listings`. Catch per-target rejection/contract errors into that target's result and move to the next account. Do not release the guard while any result is under_review or submitted_unverified.

```php
foreach (['shopee-gitacollectionbjm', 'tiktok-agnishopbjm'] as $accountKey) {
    if (($state['accounts'][$accountKey]['status'] ?? null) === 'skipped') continue;
    return $this->advanceTarget($runId, $accountKey, $state);
}
return $this->finishIfSafe($runId, $state);
```

- [ ] **Step 4: Run GREEN.** Run target-run, source-run, attempt, Shopee gateway and TikTok gateway tests; run the full backend suite once before commit.
- [ ] **Step 5: Commit.** Commit target runner and tests as `feat: fan out mobile variants to Gita and TikTok`.

### Task 4: HTTP correction, recovery, and safe status

**Files:** Modify `MobileVariantRunService.php`, `MobileVariantController.php`, `backend/routes/api.php`; create `backend/tests/Feature/MobileVariantRunApiTest.php`.

**Interfaces:** `POST /api/mobile/variant-runs/{runId}/step` invokes one step; `POST /api/mobile/variant-runs/{runId}/correct` applies only pre-HTTP correction fields, with `MobileVariantRunService::correct(string $runId, array $input): array`. GET show/source remains DB-only. Snapshot returns `run_id,status,phase,required_fields,accounts,message` with bounded safe values.

- [ ] **Step 1: Write failing tests.** Authenticate every POST. Validate only backend-declared correction fields; reject account/target ID overrides and corrections after an uncertain attempt. Lost response → GET returns saved state without HTTP. Repeated step after timeout performs readback only. JSON excludes credentials, raw marketplace errors and signed image URLs. Confirm correct wait/review labels and terminal guard release; verify active-run asset retention and expired replay after physical purge.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantRunApiTest.php`.
- [ ] **Step 3: Implement.** Add route/controller validation. Store correction revision in state and require fresh preflight before any new sequence. Project only safe fields into snapshot. Keep GET reading DB only and forbid implicit continuation. Resolve waiting/pending review through explicit step's GET verification.

```php
Route::post('variant-runs/{runId}/step', [MobileVariantController::class, 'step'])->whereUuid('runId');
Route::post('variant-runs/{runId}/correct', [MobileVariantController::class, 'correct'])->whereUuid('runId');
```

- [ ] **Step 4: Run GREEN.** Run API/source/target/attempt tests, full backend suite, PHP lint, route list and `git diff --check`. Exercise PostgreSQL transaction/boolean behavior locally if configured; no live marketplace POST.
- [ ] **Step 5: Commit.** Commit routes, controller, service and tests as `feat: expose recoverable mobile variant run API`.

## Self-Review

- The four tasks together cover every requirement of the original Task 6; Tasks 1–3 are directly testable without the final HTTP route.
- Task 1 owns no-replay; Task 2 owns source order; Task 3 owns target partial outcomes; Task 4 owns authenticated correction/recovery and sanitized response.
- The main plan's Task 7 resumes only after all four subtasks are reviewed.
