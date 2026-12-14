# Mobile Three Marketplace Variant Deletion Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add one recoverable delete action on `/mobile/kelola-produk` that removes a selected Agni variant from Shopee Gita, TikTok Agni, then Shopee Agni after remote absence is verified.

**Architecture:** Keep deletion in its own persisted run and gateway, while sharing the existing source-product admission guard with the mobile add/edit workflow. Use complete, account-bound fresh snapshots to pin the three remote IDs. Each account step stores an attempt before HTTP, verifies the target is absent and survivors are unchanged, then reconciles only that account's local listing/cache. A missing or uncertain response is reconciled by GET without replaying POST.

**Tech Stack:** Laravel 11, PHP 8.3, SQLite/PgSQL, PHPUnit 10, Vue 3, Vite, Node test runner.

## Global Constraints

- Fixed accounts: `shopee-agnishopbjm`, `shopee-gitacollectionbjm`, `tiktok-agnishopbjm`.
- Deletion order: Gita, TikTok, Agni. Agni requires verified target absence in both destinations.
- Block deletion of any product's last variant and never delete a parent product.
- Preserve `stock_master.stock_qty`, Stock Master SKU ownership, and `stock_adjustments`.
- Mobile endpoints and controls follow the existing public local-user access; no admin-only gate.
- Automated tests use fake marketplace HTTP. Never delete a real SKU during verification.

---

## File structure and contracts

- `backend/database/migrations/2026_12_13_000001_create_mobile_variant_deletion_tables.php`: deletion runs, per-account attempts, and `mobile_variant_guards.delete_run_id`.
- `backend/app/Services/MobileVariantDeletionIdentity.php`: pure comparison of complete account snapshots, active listings, remote IDs, SKU, variation values, survivor count, and a canonical revision.
- `backend/app/Services/MobileVariantDeletionGateway.php`: complete fresh reads and account-scoped Shopee/TikTok delete dispatch, with typed definitive rejection versus uncertain transport failure.
- `backend/app/Services/MobileVariantDeletionRejected.php`: sanitized exception for a definitive marketplace refusal; transport loss remains an uncertain outcome.
- `backend/app/Services/MobileVariantDeletionReconciler.php`: verified-only listing and cache updates, with Stock Master and ledger untouched.
- `backend/app/Services/MobileVariantDeletionRunService.php`: idempotent start, preparation, confirmation, one account step, GET-only recovery, guard and attempt lifecycle, sanitized status.
- `backend/app/Http/Controllers/MobileVariantDeletionController.php` and `backend/routes/api.php`: public mobile API.
- `frontend/src/pages/mobileVariantDeletionState.js`: run ID persistence, one in-flight action, reload recovery, GET-only uncertain status.
- `frontend/src/components/MobileVariantDeletion.vue`, `frontend/src/pages/MobileProductManagement.vue`, `frontend/src/services/index.js`: preview, confirmation, progress, and refresh.

Interfaces used across tasks:

```php
MobileVariantDeletionGateway::snapshot(string $accountKey, string $sourceProductId): array;
MobileVariantDeletionGateway::delete(string $accountKey, array $snapshot, string $variantId, string $runId): void;
MobileVariantDeletionIdentity::prepare(string $sourceVariantId, array $source, array $gita, array $tiktok, array $owner): array;
MobileVariantDeletionIdentity::verifyAbsent(array $before, array $after, string $variantId): bool;
MobileVariantDeletionReconciler::markVerified(string $accountKey, string $productId, string $variantId, int $stockMasterId): void;
MobileVariantDeletionRunService::start(array $input): array;
MobileVariantDeletionRunService::prepare(string $runId): array;
MobileVariantDeletionRunService::confirm(string $runId, string $revision): array;
MobileVariantDeletionRunService::step(string $runId): array;
MobileVariantDeletionRunService::show(string $runId): array;
MobileVariantDeletionRunService::source(string $productId): ?array;
```

### Task 1: Persistence and shared admission

**Files:**
- Create: `backend/database/migrations/2026_12_13_000001_create_mobile_variant_deletion_tables.php`
- Modify: `backend/app/Services/MobileVariantInterlock.php`, `backend/app/Services/MobileVariantRunService.php`, `backend/app/Services/OrphanVariantGateway.php`, `backend/app/Http/Controllers/MobileProductController.php`
- Test: `backend/tests/Feature/MobileVariantDeletionAdmissionTest.php`, `backend/tests/Feature/MobileAgniCatalogTest.php`, `backend/tests/Feature/OrphanVariantGatewayTest.php`

**Interfaces:** Consumes `MobileVariantInterlock::lockSource()` and `claimSources()`. Produces `mobile_variant_deletion_runs`, `mobile_variant_deletion_attempts`, and nullable `mobile_variant_guards.delete_run_id`.

- [x] **Step 1: Write failing admission tests.** Cover a deletion guard blocking add/edit draft, a legacy Shopee model write, TikTok target edit, mobile price write, and orphan cleanup; prove an unrelated source remains available. Use migrated SQLite fixtures, `Http::preventStrayRequests()`, and assert no marketplace POST.

```php
DB::table('mobile_variant_guards')->insert(['source_product_id' => '100', 'delete_run_id' => $deleteRun]);
$this->postJson('/api/mobile/variant-runs', $addDraft)->assertConflict();
MobileVariantInterlock::assertSourceAvailable('101');
```

- [x] **Step 2: Run red.** `cd backend; php vendor/phpunit/phpunit/phpunit --filter MobileVariantDeletionAdmissionTest` must fail because the deletion tables/guard are absent.
- [x] **Step 3: Add migration and interlock.** Keep the existing `run_id` FK intact. Add a nullable FK to deletion runs, unique `request_key`, a JSON state and timestamps, and unique `(run_id, account_key)` attempts with `attempted_at`, `outcome`, and safe result. Under the same source row lock, reject either occupied guard. Extend source and target availability checks so legacy and add/edit writes recognize a deletion owner; mobile price writes and orphan cleanup check that owner before their own writes. Preserve PostgreSQL advisory-lock ownership and SQLite file-lock behavior.

```php
if ($guard->run_id !== null || $guard->delete_run_id !== null) {
    abort(409, 'Produk ini masih memiliki proses varian aktif.');
}
```

- [x] **Step 4: Run green and existing interlock suites.** `cd backend; php vendor/phpunit/phpunit/phpunit --filter 'MobileVariantDeletionAdmissionTest|MobileVariantLegacyInterlockTest|MobileVariantDraftTest|MobileStockMasterApiTest'` must pass.
- [x] **Step 5: Commit.** `git add backend/database/migrations backend/app/Services/MobileVariantInterlock.php backend/app/Services/MobileVariantRunService.php backend/app/Services/OrphanVariantGateway.php backend/app/Http/Controllers/MobileProductController.php backend/tests/Feature/MobileVariantDeletionAdmissionTest.php backend/tests/Feature/MobileAgniCatalogTest.php backend/tests/Feature/OrphanVariantGatewayTest.php`; `git commit -m "feat(mobile): reserve deletion runs against variant writes"`.

### Task 2: Fresh account snapshots and safe deletion plans

**Files:**
- Create: `backend/app/Services/MobileVariantDeletionIdentity.php`, `backend/app/Services/MobileVariantDeletionGateway.php`, `backend/app/Services/MobileVariantDeletionRejected.php`
- Modify: `backend/app/Services/OrphanVariantGateway.php`, `backend/app/Services/MobileVariantInterlock.php`
- Test: `backend/tests/Feature/MobileVariantDeletionGatewayTest.php`, `backend/tests/Feature/MobileVariantDeletionIdentityTest.php`, `backend/tests/Feature/OrphanVariantGatewayTest.php`, `backend/tests/Feature/OrphanVariantCleanupServiceTest.php`, `backend/tests/Feature/MobileVariantDeletionAdmissionTest.php`

**Interfaces:** Produces the `snapshot`, `delete`, `prepare`, and `verifyAbsent` methods above. Snapshot contract is `{account_key, shop_id, product_id, complete, variants, detail}` with string IDs and ordered survivor data. `prepare` returns fixed-account pins and a SHA-256 revision; a remote item absent after a complete scan has `product_id: null`.

- [x] **Step 1: Write failing snapshot and dispatch tests.** Fake signed Shopee and TikTok GETs/POSTs. Test source and target pins, last-variant blocking, foreign SKU ownership, changed survivor, mismatched detail read, absent destination, signed Shopee account dispatch, and explicit refusal. Existing Shopee/TikTok gateway and orphan suites cover incomplete pagination, review/live disagreement, and survivor payload.

```php
$plan = app(MobileVariantDeletionIdentity::class)->prepare($agni, $gita, $tiktok, $owner);
$this->assertSame('shopee-gitacollectionbjm', $plan['order'][0]);
$this->assertSame('tiktok-agnishopbjm', $plan['order'][1]);
$this->assertSame('shopee-agnishopbjm', $plan['order'][2]);
```

- [x] **Step 2: Run red.** `cd backend; php vendor/phpunit/phpunit/phpunit --filter 'MobileVariantDeletionGatewayTest|MobileVariantDeletionIdentityTest'` must fail on missing classes.
- [x] **Step 3: Implement minimal fresh read, classifier, and dispatch.** Reuse account-bound catalog scans and `OrphanVariantGateway` signed product detail by exposing a bounded account-product read. Add an explicit Agni `delete_model` path with the signed Agni shop; keep the existing orphan target restrictions intact. For Gita and TikTok reuse verified target deletion paths, passing the deletion run ID so the gateway accepts its own guard while still rejecting every other owner. A definite API refusal throws `MobileVariantDeletionRejected` with a safe reason; transport loss or malformed response stays uncertain. Do not infer a deletion target from a text SKU alone; require one Stock Master owner and matching remote ID from its listing, or classify a destination as absent only after a complete account scan with no conflicting candidate. Normalize IDs as strings. Fingerprint all survivor fields that a TikTok delete payload would resend. Reject the last variant in every existing product before creating any mutation plan.

```php
if ($targetId !== null && count($snapshot['variants']) <= 1) {
    throw new DomainException('Varian terakhir produk tidak dapat dihapus.');
}
```

- [x] **Step 4: Run green and orphan/mobile gateway regressions.** `cd backend; php vendor/phpunit/phpunit/phpunit --filter 'MobileVariantDeletionGatewayTest|MobileVariantDeletionIdentityTest|OrphanVariantGatewayTest|MobileVariantTiktokGatewayTest|MobileVariantShopeeGatewayTest'` must pass.
- [x] **Step 5: Commit.** `git add backend/app/Services/MobileVariantDeletionIdentity.php backend/app/Services/MobileVariantDeletionGateway.php backend/app/Services/MobileVariantDeletionRejected.php backend/app/Services/MobileVariantInterlock.php backend/app/Services/OrphanVariantGateway.php backend/tests/Feature/MobileVariantDeletionGatewayTest.php backend/tests/Feature/MobileVariantDeletionIdentityTest.php backend/tests/Feature/OrphanVariantGatewayTest.php backend/tests/Feature/OrphanVariantCleanupServiceTest.php backend/tests/Feature/MobileVariantDeletionAdmissionTest.php`; `git commit -m "feat(mobile): prove three-store deletion identities"`.

### Task 3: Durable dispatch, remote verification, and local reconciliation

**Files:**
- Create: `backend/app/Services/MobileVariantDeletionReconciler.php`, `backend/app/Services/MobileVariantDeletionRunService.php`, `backend/app/Http/Controllers/MobileVariantDeletionController.php`
- Modify: `backend/app/Services/MobileVariantDeletionGateway.php`, `backend/routes/api.php`
- Test: `backend/tests/Feature/MobileVariantDeletionRunTest.php`, `backend/tests/Feature/MobileVariantDeletionReconcilerTest.php`

**Interfaces:** Produces the run-service methods above. Public endpoints: POST `/api/mobile/variant-deletions` with `request_key`, `source_product_id`, `source_variant_id`; POST `/{runId}/prepare`; POST `/{runId}/confirm` with `revision` and `confirm_delete: true`; POST `/{runId}/step` with no body; GET `/{runId}`; GET `/source/{productId}`. GET and preview never mutate a marketplace.

- [ ] **Step 1: Write failing run tests.** Verify request-key replay, two starts on the same source conflicting, confirmation tied to revision, Gita then TikTok then Agni, explicit already-absent target, attempt committed before HTTP, response loss followed by GET-only recovery, definitive rejection, TikTok pending audit, survivor preservation, duplicate steps, and no Agni POST after destination failure.

```php
$this->postJson("/api/mobile/variant-deletions/{$id}/confirm", [
    'revision' => $revision, 'confirm_delete' => true,
])->assertOk();
$this->postJson("/api/mobile/variant-deletions/{$id}/step", [])->assertOk();
$this->assertDatabaseHas('mobile_variant_deletion_attempts', [
    'run_id' => $id, 'account_key' => 'shopee-gitacollectionbjm',
]);
```

- [ ] **Step 2: Run red.** `cd backend; php vendor/phpunit/phpunit/phpunit --filter 'MobileVariantDeletionRunTest|MobileVariantDeletionReconcilerTest'` must fail on missing service/route.
- [ ] **Step 3: Implement the run state machine.** Start stores only the requested source IDs. Prepare gathers three complete snapshots under the shared source guard and stores pins/revision. Confirm only the current revision once. Each step renews the lease, rechecks pinned IDs/survivors, records one attempt in its own transaction, sends at most one account mutation, then verifies remote absence and identical survivor IDs/fields. Existing attempted rows are GET-only, including rejected rows. A definitive rejection records blocked status and releases the guard so a newly confirmed run can replan; uncertain results hold the guard and require readback. Agni is eligible only after both destinations have verified absence. Sanitize every public message and never expose signed URLs/tokens.

```php
if ($attempt !== null) {
    return $this->resumeRecordedAttempt($run, $attempt); // GET only or terminal rejection.
}
$this->recordAttemptBeforeHttp($run, $accountKey, $pin);
$this->gateway->delete($accountKey, $fresh, $pin['variant_id']);
```

- [ ] **Step 4: Reconcile only verified absence.** In one transaction, deactivate the exact account listing and stale active mapping/cache reference, then persist account result. On a crash after remote success, a new GET completes only local reconciliation. Leave Stock Master quantity, SKU ownership, and adjustment ledger untouched. Do not remove a survivor row.

```php
DB::table('marketplace_listings')->where('stock_master_id', $stockMasterId)
    ->where('account_key', $accountKey)->where('remote_product_id', $productId)
    ->where('remote_variant_id', $variantId)->update(['is_active' => DB::raw('FALSE')]);
```

- [ ] **Step 5: Run green and affected API suites.** `cd backend; php vendor/phpunit/phpunit/phpunit --filter 'MobileVariantDeletionRunTest|MobileVariantDeletionReconcilerTest|MobileVariantRunApiTest|OrphanVariantCleanupServiceTest|MobileVariantLegacyInterlockTest'` must pass.
- [ ] **Step 6: Commit.** `git add backend/app/Services/MobileVariantDeletionGateway.php backend/app/Services/MobileVariantDeletionReconciler.php backend/app/Services/MobileVariantDeletionRunService.php backend/app/Http/Controllers/MobileVariantDeletionController.php backend/routes/api.php backend/tests/Feature/MobileVariantDeletionRunTest.php backend/tests/Feature/MobileVariantDeletionReconcilerTest.php`; `git commit -m "feat(mobile): delete variants with verified three-store recovery"`.

### Task 4: Mobile confirmation and process UI

**Files:**
- Create: `frontend/src/pages/mobileVariantDeletionState.js`, `frontend/src/components/MobileVariantDeletion.vue`
- Modify: `frontend/src/pages/MobileProductManagement.vue`, `frontend/src/services/index.js`
- Test: `frontend/tests/mobileVariantDeletionState.test.js`, `frontend/tests/mobileVariantDeletionUi.test.js`

**Interfaces:** `createVariantDeletionRunner(api, storage)` exposes `state`, `selectProduct(id)`, `start(variant)`, `prepare()`, `confirm()`, `step()`, and `refresh()`. State stores only run ID under `mobile-variant-deletion:<sourceProductId>`; `refresh()` is GET-only.

- [ ] **Step 1: Write failing state/UI tests.** Check exact SKU and three-shop confirmation, blocked last variant, no automatic POST after an uncertain response, reload GET recovery, one in-flight step, account progress text, disabled conflicting editor controls, and detail/catalog refresh only after all three verified.

```js
const runner = createVariantDeletionRunner(fakeApi, storage)
await runner.selectProduct('100')
await runner.start({ variant_id: '201', seller_sku: 'INT-100-PELANGI' })
assert.equal(runner.state.run.status, 'draft')
```

- [ ] **Step 2: Run red.** `cd frontend; node --test tests/mobileVariantDeletionState.test.js tests/mobileVariantDeletionUi.test.js` must fail because the new module/component is absent.
- [ ] **Step 3: Add service and runner.** Use the six public endpoints from Task 3, store only run ID, coalesce duplicate actions, stop automatic stepping after 503/unknown response, and require an explicit GET status check before a new step. Never store product snapshots or signed URLs in localStorage.

```js
async function refresh() {
  state.run = (await api.show(savedRunId)).data.data
  state.needsStatusCheck = false
  return state.run
}
```

- [ ] **Step 4: Add dialog and page integration.** Put **Hapus Varian** beside **Edit Varian**, show preview/confirmation/Stock Master quantity and per-store terminal-like progress. Keep focus inside the dialog and return focus to the launching button. Disable add/edit/stock marketplace actions while deletion owns the product. Refresh the product detail and list after verified completion; show partial/uncertain status without hiding the Agni row.
- [ ] **Step 5: Run green and build.** `cd frontend; npm test; npm run build` must pass.
- [ ] **Step 6: Commit.** `git add frontend/src/pages/mobileVariantDeletionState.js frontend/src/components/MobileVariantDeletion.vue frontend/src/pages/MobileProductManagement.vue frontend/src/services/index.js frontend/tests/mobileVariantDeletionState.test.js frontend/tests/mobileVariantDeletionUi.test.js`; `git commit -m "feat(mobile): show three-store variant deletion progress"`.

### Task 5: Integration verification and local publication

**Files:**
- Modify generated local assets only if the repository's existing publication workflow requires them: `backend/public/index.html`, `backend/public/assets/*`
- Test: all focused tests from Tasks 1–4 and the full backend/frontend suites.

**Interfaces:** No new public API. Produce an operator-ready `/mobile/kelola-produk` with no real marketplace mutation during verification.

- [ ] **Step 1: Run full backend suite.** `cd backend; php vendor/phpunit/phpunit/phpunit --colors=never` must finish with zero failures; include real SQLite/PostgreSQL guard checks where existing test infrastructure supports them.
- [ ] **Step 2: Run frontend suite/build.** `cd frontend; npm test; npm run build` must finish with zero failures and a built asset manifest.
- [ ] **Step 3: Publish local assets.** Follow `update_frontend.cjs` or the repository's current copy path to update `backend/public`. Verify the served page and asset hashes with read-only HTTP GET. Do not confirm a real deletion.
- [ ] **Step 4: Inspect final diff and commit.** `git diff --check`; inspect migration, routes, public API payloads, and generated asset changes. Commit only necessary published assets with `git commit -m "chore(mobile): publish variant deletion UI"`.
- [ ] **Step 5: Integrate to main.** Fetch `origin/main`, merge the completed feature branch into the clean `main` worktree, rerun the merged-result backend/frontend suites and build, then push `main` only after green results. Verify remote `main` equals the local merge hash. Keep all tests on fake marketplace HTTP.
