# Mobile Variant Orchestration Split Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Complete Task 6 of `2026-11-30-mobile-three-marketplace-variant-editor.md` through small reviewable units for attempts, Agni, Gita, TikTok, and HTTP recovery.

**Architecture:** A small attempt service owns the immutable before-HTTP marker and no-replay rule. The existing run service coordinates one step at a time, records opening stock before Agni writes, then sends Gita and TikTok independently. The final task exposes correction and recovery through authenticated HTTP while keeping GET database-only.

**Tech Stack:** Laravel 11, PHP 8.2, PostgreSQL/SQLite tests, PHPUnit 10, account-aware Shopee/TikTok gateways.

## Global Constraints

- Parent product metadata is never edited. SKU and variation values are shared across accounts; price/image values may differ by account.
- Stock Master is the inventory source. For new variants, record opening stock exactly once before the first marketplace POST; a rejected Agni mutation leaves that baris unlinked.
- Fixed order: Shopee Agni, Shopee Gita, TikTok Agni. Missing target parent is skipped; missing target variant is added. Other target failures do not roll back verified accounts.
- A durable attempt row is inserted before every marketplace POST. An uncertain result is verified by GET and is never re-POSTed. A proven pre-POST failure may be corrected explicitly.
- Each media upload uses an account-scoped `upload_image` attempt, sequence 1. The run and attempt are marked in the same transaction after validating the local bytes and preparing the account-pinned send closure. A successful receipt records the remote asset ID. A lost receipt cannot be reconciled by product GET and holds its guard for explicit reconciliation. A legacy run with only an upload timestamp follows the same no-replay rule.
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
| `backend/tests/Feature/MobileVariantSourcePrepareTest.php` | Fresh identity pin, source preparation and initial stock. |
| `backend/tests/Feature/MobileVariantAgniPlanTest.php` | Frozen Agni mutation plan and image preparation. |
| `backend/tests/Feature/MobileVariantAgniDispatchTest.php` | One-attempt-per-kind Agni dispatch and recovery. |
| `backend/tests/Feature/MobileVariantAgniLinkTest.php` | Final verified Agni readback and Stock Master linkage. |
| `backend/tests/Feature/MobileVariantGitaRunTest.php` | Independent Gita continuation. |
| `backend/tests/Feature/MobileVariantTiktokRunTest.php` | Independent TikTok continuation and review result. |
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

### Task 4: Frozen Agni mutation plan and image

**Files:** Modify `MobileVariantRunService.php`; create `backend/tests/Feature/MobileVariantAgniPlanTest.php`.

**Interfaces:** `step(string $runId): array` advances from `agni_submitting` to a persisted `agni_mutating` phase with `agni_plan`, ordered mutation kinds, cursor zero, fingerprint, and optional uploaded Agni image ID. No product-changing request is sent in this task.

- [ ] **Step 1: Write failing tests.** New variant with image uses the stored asset and Shopee Agni account upload, then freezes the returned image ID; add plan has tier/add_model with price and stock embedded. Edit plan uses remote model ID and separate update_model/update_price/update_stock as needed. Source SKU/option or Stock Master quantity drift blocks before a product mutation. Repeating the step does not create a second active plan.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantAgniPlanTest.php`.
- [ ] **Step 3: Implement.** Re-read the Agni source pin and Stock Master balance, prepare the Shopee payload using exactly that balance, and persist its ordered mutation bodies/fingerprint. Upload the chosen image as its own bounded phase before freezing a plan; retain the returned remote asset ID. A missing/expired local image blocks with a safe correction reason. The next phase is ready for dispatch, but no product-changing POST occurs here.

```php
$state['agni_plan'] = $shopee->prepare('shopee-agnishopbjm', $draft + ['stock' => $stockQty, 'image_id' => $state['agni_image_id'] ?? null], $identity);
$state['agni_cursor'] = 0;
$state['phase'] = 'agni_mutating';
```

- [ ] **Step 4: Run GREEN.** Run Agni-plan, source-prepare, image, and Shopee gateway tests; run full backend once before commit.
- [ ] **Step 5: Commit.** Commit frozen plan and tests as `feat: freeze Agni variant mutation plan`.

### Task 5: Recoverable Agni mutation dispatch

**Files:** Modify `MobileVariantRunService.php`; create `backend/tests/Feature/MobileVariantAgniDispatchTest.php`.

**Interfaces:** `step(string $runId): array` dispatches or reconciles exactly one planned Shopee mutation kind. It advances `agni_cursor` only after `verifyMutation()` proves that kind. It does not link Stock Master yet.

- [ ] **Step 1: Write failing tests.** Tier accepted but stale readback stays at same cursor; later readback advances without another POST. Add-model accepted exposes a verified remote ID before price/stock kinds. Edit uses independent update_model/update_price/update_stock attempt rows. Explicit rejection leaves source blocked with opening stock unlinked. Timeout/crash after attempt allows GET-only recovery; overlapping workers send once.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantAgniDispatchTest.php`.
- [ ] **Step 3: Implement.** For the current immutable mutation body, prepare a frozen account closure, then call attempt `dispatch` outside every DB transaction. Persist cursor advance conditionally under the run row lock only when per-kind readback is verified. Existing uncertain attempt invokes `reconcile`, never a new sequence. A source rejection stops before target work. Use the same run claim/marketplace lease conventions as Task 3.

```php
$result = $attempts->dispatch($runId, 'shopee-agnishopbjm', $kind, $sequence,
    fn () => $shopee->prepareSubmission('shopee-agnishopbjm', [...$plan, 'kind' => $kind]),
    fn () => $shopee->verifyMutation('shopee-agnishopbjm', $plan, $kind));
```

- [ ] **Step 4: Run GREEN.** Run Agni-dispatch, attempt, and Shopee gateway tests; run full backend once before commit.
- [ ] **Step 5: Commit.** Commit dispatch and tests as `feat: dispatch Agni variant mutations once`.

### Task 6: Final Agni verification and Stock Master linkage

**Files:** Modify `MobileVariantRunService.php`; create `backend/tests/Feature/MobileVariantAgniLinkTest.php`.

**Interfaces:** `step(string $runId): array` performs GET-only full `MobileVariantShopeeGateway::verify()` after all mutation kinds and calls `MobileVariantStockMaster::linkVerifiedAgni` only for a verified exact remote ID/SKU. The next phase is `gita_preparing`.

- [ ] **Step 1: Write failing tests.** A completed per-kind list but mismatched final price/image/SKU/stock does not link. Verified add links the one opening-stock row once; verified edit renames the existing owner without losing ledger. Repeated step returns the same linkage; no early Gita/TikTok request occurs. Uncertain final readback never replays mutations.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantAgniLinkTest.php`.
- [ ] **Step 3: Implement.** After `agni_cursor` reaches the ordered mutation count, call full `verify()` and compare the prepared source fingerprint again. Save `source.status=verified`, exact Agni IDs and linkage in one state transition with idempotent Stock Master linking. Any unknown result stays a readback-only phase and retains the guard.

```php
$verified = $shopee->verify('shopee-agnishopbjm', $state['agni_plan']);
if (! ($verified['verified'] ?? false)) return $this->show($runId);
$stocks->linkVerifiedAgni($runId, $state['plan'], $verified);
```

- [ ] **Step 4: Run GREEN.** Run Agni-link, Agni-dispatch, source-prepare, identity/stock tests; run full backend once before commit.
- [ ] **Step 5: Commit.** Commit final readback/linkage and tests as `feat: link verified Agni variant owner`.

### Task 7: Gita target continuation

**Files:** Modify `MobileVariantRunService.php`; create `backend/tests/Feature/MobileVariantGitaRunTest.php`.

**Interfaces:** `step(string $runId): array` continues after verified Agni. Account results are keyed by the fixed account key and expose `action`, `status`, `message`, and proven remote IDs where available.

- [ ] **Step 1: Write failing tests.** Gita missing parent is skipped and handoff reaches TikTok. Gita product present but variant missing is added; existing remote ID is edited. A Gita-only contract/identity conflict blocks Gita but does not erase verified Agni. Gita uses its own price/image and Stock Master quantity. Each Shopee mutation kind has one attempt and per-kind readback; unknown result is not replayed.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantGitaRunTest.php`.
- [ ] **Step 3: Implement.** Revalidate fresh Gita target and relation against the pinned Agni source. Upload Gita image, prepare its mutation plan and process one kind per step through Task 1 attempts and Task 2 readback. Full Gita `verify()` gates `marketplace_listings` update. Catch Gita-specific rejection/contract errors into a Gita result and hand off safely to TikTok; preserve verified Agni. Uncertain Gita attempts retain their status and cannot be resent.

```php
if (($state['accounts']['shopee-gitacollectionbjm']['status'] ?? null) === 'skipped') {
    $state['phase'] = 'tiktok_preparing';
    return $this->save($runId, $state);
}
return $this->advanceGita($runId, $state);
```

- [ ] **Step 4: Run GREEN.** Run Gita-run, Agni-link/dispatch, attempt, and Shopee gateway tests; run full backend once before commit.
- [ ] **Step 5: Commit.** Commit Gita runner and tests as `feat: continue mobile variants to Gita`.

### Task 8: TikTok target continuation and final status

**Files:** Modify `MobileVariantRunService.php`; create `backend/tests/Feature/MobileVariantTiktokRunTest.php`.

**Interfaces:** `step(string $runId): array` processes one TikTok preparation/upload/partial-edit/readback action after Gita settles; results distinguish `verified`, `under_review`, `skipped`, `blocked`, `submitted_unverified`.

- [ ] **Step 1: Write failing tests.** TikTok missing parent skipped, missing SKU added, proven SKU edited by remote ID. A blocked Gita result does not block TikTok. Verified Gita remains verified when TikTok times out. Correct TikTok price/image and Stock Master stock sent, existing other SKUs retained. Pending review remains under_review rather than live success. Terminal runs release guard; unresolved attempts retain it.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantTiktokRunTest.php`.
- [ ] **Step 3: Implement.** Revalidate fresh TikTok account and target against pinned Agni. Upload selected image, prepare one partial_edit, and use Task 1 attempt service with preflight before marker. Verify live/review state without replay; attach listing only to proven SKU ID. Preserve Gita/Agni results and release guard only when all accounts are terminal and no attempt remains uncertain.

```php
$send = fn () => $tiktok->prepareSubmission($state['tiktok_plan']);
$verify = fn () => $tiktok->verify($state['tiktok_plan']);
$result = $attempts->dispatch($runId, 'tiktok-agnishopbjm', 'partial_edit', 1, $send, $verify);
```

- [ ] **Step 4: Run GREEN.** Run TikTok-run, Gita-run, Agni-link, attempt and TikTok gateway tests; run full backend once before commit.
- [ ] **Step 5: Commit.** Commit TikTok runner and tests as `feat: continue mobile variants to TikTok`.

### Task 9: HTTP correction, recovery, and safe status

**Files:** Modify `MobileVariantRunService.php`, `MobileVariantController.php`, `backend/routes/api.php`; create `backend/tests/Feature/MobileVariantRunApiTest.php`.

**Interfaces:** `POST /api/mobile/variant-runs/{runId}/step` invokes one step; `POST /api/mobile/variant-runs/{runId}/correct` applies only pre-HTTP correction fields, with `MobileVariantRunService::correct(string $runId, array $input): array`. GET show/source remains DB-only. Snapshot returns `run_id,status,phase,required_fields,accounts,message` with bounded safe values.

- [ ] **Step 1: Write failing tests.** Authenticate every POST. Validate only backend-declared correction fields; reject account/target ID overrides and corrections after an uncertain attempt. Lost response → GET returns saved state without HTTP. Repeated step after timeout performs readback only. JSON excludes credentials, raw marketplace errors and signed image URLs. Confirm correct wait/review labels and terminal guard release; verify active-run asset retention and expired replay after physical purge.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantRunApiTest.php`.
- [ ] **Step 3: Implement.** Add route/controller validation. Store correction revision in state and require fresh preflight before any new sequence. Project only safe fields into snapshot. Keep GET reading DB only and forbid implicit continuation. Resolve waiting/pending review through explicit step's GET verification.

```php
Route::post('variant-runs/{runId}/step', [MobileVariantController::class, 'step'])->whereUuid('runId');
Route::post('variant-runs/{runId}/correct', [MobileVariantController::class, 'correct'])->whereUuid('runId');
```

- [ ] **Step 4: Run GREEN.** Run API, Agni plan/dispatch/link, Gita, TikTok and attempt tests; run full backend suite, PHP lint, route list and `git diff --check`. Exercise PostgreSQL transaction/boolean behavior locally if configured; no live marketplace POST.
- [ ] **Step 5: Commit.** Commit routes, controller, service and tests as `feat: expose recoverable mobile variant run API`.

## Self-Review

- The nine tasks together cover every requirement of the original Task 6; Tasks 1–8 are directly testable without the final HTTP route.
- Task 1 owns no-replay; Task 2 owns per-mutation readback; Tasks 3–6 own source order; Task 7 owns Gita; Task 8 owns TikTok; Task 9 owns authenticated correction/recovery and sanitized response.
- The main plan's Task 7 resumes only after all nine subtasks are reviewed.
