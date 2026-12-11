# Repair a Rejected Agni Model Implementation Plan

> **For agentic workers:** Implement this plan inline with failing tests before each behavior change.

**Goal:** Let a blocked mobile variant run correct its Agni price and SKU weight, then submit a new `add_model` attempt while retaining its existing Stock Master row and prior marketplace evidence.

**Architecture:** A dedicated run repair endpoint validates a definitive rejected `add_model` attempt and reopens the original run at Agni planning. Fresh marketplace GET checks rebuild the model plan; the new POST uses the next durable attempt sequence. The editor shows a repair form only for eligible runs.

**Tech Stack:** Laravel 11, PostgreSQL/SQLite test fixtures, Vue 3, Node test runner, Vite.

## Global Constraints

- Keep all mobile variant endpoints public for local users.
- Never replay an ambiguous or already verified marketplace attempt.
- Do not record opening stock or upload the Agni image again.
- Recheck source identity, Stock Master quantity, and the selected tier before a new POST.
- Preserve the original rejected attempt for audit and show a later outcome separately.

### Task 1: Durable repair admission

**Files:** `backend/app/Services/MobileVariantRunService.php`, `backend/app/Http/Controllers/MobileVariantController.php`, `backend/routes/api.php`, `backend/tests/Feature/MobileVariantRunApiTest.php`.

- [x] Add a failing guest API test for an eligible rejected Agni model, invalid correction input, stock drift, active guard, and uncertain attempt.
- [x] Run the focused API test to confirm the new endpoint is absent.
- [x] Add a read-only `can_repair_agni` snapshot and strict POST correction of Agni price and SKU weight on the same run.
- [x] Reopen at `agni_planning` with a new attempt sequence and no stock or asset write.
- [x] Run the focused API test.

### Task 2: Fresh plan and distinct Shopee attempt

**Files:** `backend/app/Services/MobileVariantRunService.php`, `backend/tests/Feature/MobileVariantAgniDispatchTest.php`.

- [x] Add a failing fake Shopee test: first `add_model` rejects, the correction replans from GET, and the next POST uses sequence 2.
- [x] Add a failure case where the tier or source changes after rejection; assert zero new POSTs.
- [x] Select the stored repair sequence for `add_model`; require the new plan to contain only `add_model`.
- [x] Run the Agni dispatch and link tests.

### Task 3: Mobile repair form

**Files:** `frontend/src/components/MobileVariantEditor.vue`, `frontend/src/pages/mobileVariantEditorState.js`, `frontend/src/services/index.js`, `frontend/tests/mobileVariantEditor.test.js`.

- [x] Add a failing component test for an eligible blocked run displaying editable price and required weight, then calling repair and continuing.
- [x] Add a service method, runner operation, and form that uses saved price as the initial value and lets the operator choose the intended price.
- [x] Keep the normal correction and terminal buttons separate from this repair flow.
- [x] Run frontend tests, build, copy generated assets to `backend/public`, and verify HTTP 200.

### Task 4: Final verification

- [x] Run affected PHPUnit suites, frontend tests, PHP lint, and `git diff --check`.
- [x] Confirm the real blocked run is eligible via read-only status and no marketplace POST occurred during verification.
- [x] Record only durable verified architecture facts in project memory; commit and push the reviewed change.
