# TikTok Repair Verification Recovery Implementation Plan

**Goal:** Recover accepted repairs reliably and make failed status checks actionable without replaying marketplace writes.

**Architecture:** Preserve the existing serialized repair/addition controllers and durable attempt guards. A typed transport expiry signal and persisted sanitized verification evidence drive a serialized explicit token-pull/readback action.

**Tech Stack:** Laravel/PHP, Vue 3, root SQLite PHPUnit and Node renderer tests.

## Task 1: Readback evidence and expired-token classification

Files: `MarketplaceStockMirrorTransport.php`, new `MarketplaceTokenExpired.php`, `StockHubTiktokVariantRepairGateway.php`, `StockHubTiktokVariantRepairService.php`, `StockHubTiktokVariantService.php`; feature tests for repair, addition and gateway.

- [x] Add failing regressions for expired transport rejection before HTTP, attempted repair failure replacing stale evidence, verified recovery preserving the attempt, and addition expiry guidance.
- [x] Run focused PHPUnit tests from repository root and confirm the missing behavior fails.
- [x] Introduce the typed expiry guard; preserve exception ancestry. Persist UTC verification evidence on every attempted check, including account and coordination failures. Expose only whitelisted counts/outcome/code and fixed messages.
- [x] Run focused tests, including pending review and immutable history checks.

## Task 2: Explicit token refresh and status recovery

Files: `StockHubTiktokVariantAddition.vue`, `stockHubTiktokVariantUi.test.js`.

- [x] Add renderer regressions for one explicit refresh followed by same-run readback, failure/malformed pull, repeated click locking, unmount, and continuation only after verification.
- [x] Confirm RED, then implement `refreshTokensAndCheckStatus()` using the existing `pullStbMarketplaceTokens` API and busy lock. Never start creation/repair/addition or follow catalog batches from this action.
- [x] Run frontend tests and affected backend suites; independent scoped review; fix any important findings.
- [x] Build/publish referenced assets before index, verify HTTP hashes. Read back actual saved product status and confirm the explicit addition action is available. Save only durable engineering facts to memory.

Verified 2026-10-24: watched RED/GREEN transport/service/renderer regressions; affected backend291 tests2960 assertions passed, then final repair/batch119 tests1757 assertions after two review fixes. Frontend279 tests passed; Vite build passed. Scoped independent review findings were fixed and re-reviewed with no important findings. Published HTTP200 asset SHA256 hashes match. Existing accepted repair recovered through marketplace GETs only; fresh source/target addition preflight ready. No variant addition or full catalog resume performed.
