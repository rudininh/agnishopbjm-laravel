# Agni Sibling Price and Weight Implementation Plan

> **For agentic workers:** Implement inline with a failing test before each behavior change. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fill mobile variant price and weight from uniform Shopee Agni sibling models and safely amend the current unsent repair plan.

**Architecture:** Extend the existing signed tier GET with a validated uniform model recommendation. Extend the existing repair POST to accept an active, unsent repair under the run step lock, then replan from fresh Shopee GET. The Vue editor shows the recommendation and leaves the marketplace POST behind its existing continuation step.

**Tech Stack:** Laravel 11, PHPUnit, Vue 3, Node test runner, Vite.

## Global Constraints

- Fixed source account: `shopee-agnishopbjm`.
- A recommendation requires every existing model to share a positive whole-IDR price and positive Shopee weight; otherwise manual entry is required.
- No read-only GET may write stock, media, token, or marketplace model data.
- No active amendment after any attempt for the next `add_model` sequence exists.
- Preserve stock, photo, verified tier, rejected attempt, separate Gita/TikTok price overrides and source guard.

### Task 1: Shopee sibling recommendation

**Files:** `backend/app/Services/MobileVariantShopeeGateway.php`, `backend/tests/Feature/MobileVariantShopeeGatewayTest.php` (or the existing gateway test with the tier fixture), `backend/app/Http/Controllers/MobileVariantController.php`.

- [ ] Add a fake-HTTP test for `tierDefinitions('100')` with six identical models: response includes `model_defaults: {price: 9999, sku_weight: {value: '80', unit: 'GRAM'}, source_count: 6}` and sends only GET.
- [ ] Add mixed-price, mixed-weight, missing-field and empty-model cases returning `model_defaults: null`.
- [ ] Run the focused tests and observe failures from the absent `model_defaults` field.
- [ ] Implement a `modelDefaults(array $models): ?array` calculation over the validated product model list; convert Shopee kilograms to gram decimal without rounding a nonuniform value into equality.
- [ ] Run the focused gateway tests and PHP lint.

### Task 2: Active unsent repair amendment

**Files:** `backend/app/Services/MobileVariantRunService.php`, `backend/tests/Feature/MobileVariantRunApiTest.php`, `backend/tests/Feature/MobileVariantAgniDispatchTest.php`.

- [ ] Add an API test that first repairs rejected attempt 1, simulates a frozen `agni_mutating` plan with sequence 2 unsent, then POSTs `repair-agni` with 9999/80 and expects `agni_planning`, unchanged stock/image/tier attempts, and retained sequence 2.
- [ ] Add conflict tests for a sequence-2 attempt, changed stock, wrong guard, and an in-flight step lock.
- [ ] Run the API tests and observe a 409 before implementation.
- [ ] Add `can_amend_agni` and shared `agni_repair` fields to the read-only snapshot only when the frozen plan, guard, stock and attempts prove safe. Hold `mobile-variant-step:{runId}` for the POST; update draft and payload hash; reopen at `agni_planning`.
- [ ] Run API/dispatch tests. Verify the next planning step still requires only `add_model` and never repeats stock, image or tier mutations.

### Task 3: Mobile editor defaults and active form

**Files:** `frontend/src/pages/mobileVariantEditorState.js`, `frontend/src/components/MobileVariantEditor.vue`, `frontend/src/pages/MobileProductManagement.vue`, `frontend/tests/mobileVariantEditor.test.js`.

- [ ] Add a component test with a uniform tier GET, asserting new-add price and weight fields are filled and included in the draft; changing Gita price keeps that override.
- [ ] Add component tests for mixed model values requiring manual price/weight, for a repairable blocked run using recommended 9999/80 instead of saved 100000/100, and for active `can_amend_agni` showing the same form.
- [ ] Run focused Node tests and observe the missing defaults/active form failures.
- [ ] Extend the draft with weight and price override tracking; load the tier GET for new-add, blocked repair and active amendment; show the source count; reuse `repairAgni` and continue only after its response.
- [ ] Run frontend tests and Vite build; copy index and generated JS/CSS to `backend/public`.

### Task 4: Verify and apply to the current run

- [ ] Run affected and full PHPUnit suites, frontend tests, PHP lint and `git diff --check`.
- [ ] Verify the local page and generated assets return HTTP 200 and match the build hashes.
- [ ] Read the current run and fresh Shopee model values again. Amend only while attempt 2 remains absent, then verify its saved price/weight and `agni_planning` phase.
- [ ] Advance one planning step and verify only `add_model` is frozen. Continue the model POST only if the user-approved uniform values remain current and the run guard is intact; inspect the persisted outcome and never replay an ambiguous attempt.
- [ ] Record durable verified architecture facts, commit and push the implementation.
