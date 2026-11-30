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
| `backend/app/Services/MobileVariantShopeeGateway.php` | Exact readback for one Shopee mutation before the next mutation. |
| `backend/app/Services/MobileVariantTiktokGateway.php` | TikTok preflight before attempt marker. |
| `backend/app/Http/Controllers/MobileVariantController.php` | Authenticated step/correct endpoints. |
| `backend/routes/api.php` | New POST routes. |
| `backend/tests/Feature/MobileVariantAttemptTest.php` | Durable attempt and ambiguous response cases. |
| `backend/tests/Feature/MobileVariantSourceRunTest.php` | Stock Master and Shopee Agni sequence. |
| `backend/tests/Feature/MobileVariantSourcePrepareTest.php` | Fresh identity pin, source preparation and initial stock. |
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

### Task 2: Shopee mutation-specific readback

**Files:** Modify `MobileVariantShopeeGateway.php`; extend `backend/tests/Feature/MobileVariantShopeeGatewayTest.php`.

**Interfaces:** `MobileVariantShopeeGateway::verifyMutation(string $accountKey, array $plan, string $kind): array` returns `{verified: bool, product_id, variant_id|null}`. It makes signed GETs only. Existing `verify()` remains the full final contract check.

- [ ] **Step 1: Write failing tests.** After `update_tier_variation`, verify the new option and retained model tier indices without requiring the not-yet-added model. After `add_model`, require the new model ID, SKU and tier combination. For `update_model`, `update_price`, and `update_stock`, require the pinned model and exact fields modified by that request. Simulate accepted write with stale readback, then later visibility. Simulate lost response followed by readback; no verifier sends POST.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantShopeeGatewayTest.php`.
- [ ] **Step 3: Implement.** Reuse account-pinned GET methods, preserving raw SKU byte comparison and account/shop/model pins. Keep unrelated model fields untouched during each per-kind check. For tier verification, compare every pre-existing model's tier option identity so an accepted tier update cannot reassign a sibling. Return `verified=false` for stale snapshots, not a claimed acceptance.

```php
return match ($kind) {
    'update_tier_variation' => $this->verifyTierMutation($accountKey, $plan),
    'add_model' => $this->verifyAddedModel($accountKey, $plan),
    'update_model', 'update_price', 'update_stock' => $this->verifyPinnedModelMutation($accountKey, $plan, $kind),
};
```

- [ ] **Step 4: Run GREEN.** Run gateway and affected Shopee regression tests, then full backend once before commit.
- [ ] **Step 5: Commit.** Commit gateway/test change as `feat: verify individual Shopee variant mutations`.

### Task 3: Source preparation and initial Stock Master balance

**Files:** Modify `MobileVariantRunService.php`; create `backend/tests/Feature/MobileVariantSourcePrepareTest.php`.

**Interfaces:** `MobileVariantRunService::step(string $runId): array` advances one preparation or stock-recording phase. It does not send a product-changing marketplace POST in this task. A prepared run stores the immutable source pin, per-account identity plan, and Stock Master ID.

- [ ] **Step 1: Write failing tests.** Fresh snapshots from all three gateways feed `MobileVariantIdentity::prepare`; no cached title/ambiguous SKU fallback. New variant records one initial stock balance before any marketplace POST, including zero and repeat-step replay. Edit retains the same Stock Master ID and ledger. A source identity conflict blocks the run; a blocked Gita target remains per-account and does not block Agni. Concurrent step claims cannot both advance.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantSourcePrepareTest.php`.
- [ ] **Step 3: Implement.** Resolve fresh Shopee Agni/Gita and TikTok snapshots, classify identity and save a pin/fingerprint in run state. Guard the step with the shared marketplace lease and a per-run claim. Task 5 revalidates each target before its write. In the next step, call `recordInitialStock` for a new variant; never change edit balance. Leave phase ready for Agni mutation without sending one.

```php
if ($state['phase'] === 'stock_recording') {
    $state['stock_master_id'] = $stocks->recordInitialStock($runId, $state['plan']);
    $state['phase'] = 'agni_submitting';
    return $this->save($runId, $state);
}
```

- [ ] **Step 4: Run GREEN.** Run source-prepare, draft, identity and stock tests, then full backend once before commit.
- [ ] **Step 5: Commit.** Commit source preparation and tests as `feat: prepare Agni variant source and opening stock`.

### Task 4: Shopee Agni mutation sequence and final linkage

**Files:** Modify `MobileVariantRunService.php`; create `backend/tests/Feature/MobileVariantSourceRunTest.php`.

**Interfaces:** `step(string $runId): array` handles one Agni upload, one Shopee mutation, or one readback. It calls Task 1 attempt service outside all DB transactions and Task 2 `verifyMutation` for each kind. Full `verify()` gates `linkVerifiedAgni`.

- [ ] **Step 1: Write failing tests.** Add variant: stock recorded → tier/model/price/stock steps → per-kind exact readback → full final readback → linked listing. Edit: existing Stock Master ID/ledger retained; remote ID pin; SKU and price edits; stock from Stock Master. Rejected Agni leaves new stock row without mapping and never starts targets. Timeout after one mutation leaves attempt marker; repeated step uses GET-only recovery. Concurrent step cannot send twice.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantSourceRunTest.php`.
- [ ] **Step 3: Implement.** Upload the selected Agni image, prepare an ordered Shopee mutation plan, and save its fingerprint. For each kind, call attempt `dispatch` with a fresh preflight closure and mutation-specific verifier; advance only after that kind is verified. Do not wrap dispatch in an outer DB transaction. After all kinds, use full `verify()` and call `linkVerifiedAgni`; only then expose `source.status=verified` and hand off to Gita.

```php
$result = $attempts->dispatch($runId, 'shopee-agnishopbjm', $kind, $sequence,
    fn () => $shopee->prepareSubmission('shopee-agnishopbjm', [...$plan, 'kind' => $kind]),
    fn () => $shopee->verifyMutation('shopee-agnishopbjm', $plan, $kind));
```

- [ ] **Step 4: Run GREEN.** Run source-run, source-prepare, attempt and Shopee gateway tests, then full backend once before commit.
- [ ] **Step 5: Commit.** Commit source mutation runner and tests as `feat: execute recoverable Agni variant writes`.

### Task 5: Gita and TikTok target continuation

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

### Task 6: HTTP correction, recovery, and safe status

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

- The six tasks together cover every requirement of the original Task 6; Tasks 1–5 are directly testable without the final HTTP route.
- Task 1 owns no-replay; Task 2 owns per-mutation readback; Tasks 3–4 own source order; Task 5 owns target partial outcomes; Task 6 owns authenticated correction/recovery and sanitized response.
- The main plan's Task 7 resumes only after all six subtasks are reviewed.
