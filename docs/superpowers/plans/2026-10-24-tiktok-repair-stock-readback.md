# Accepted Repair Stock Readback Implementation Plan

**Goal:** Verify accepted identity repairs after real inventory movement without writing or replaying stock updates.

**Architecture:** Opt in from durable accepted_at evidence to a separate gateway quantity-only readback comparison. Keep strict normal comparison and all outgoing/pre-submit validation. Persist final observed stock changes for display.

**Tech Stack:** PHP/Laravel, SQLite root PHPUnit, Vue renderer tests.

- [x] Add and run failing accepted-stock recovery and negative safety regressions in StockHubTiktokVariantRepairTest. Change final drift regression to price drift, which remains a blocker.
- [x] Add an optional accepted-readback flag to verify; only approve quantity drift if both versions are approved/active, agree on validated inventories, and still pass strict comparison with only quantity substituted into a temporary copy.
- [x] Pass the flag only for accepted repairs in both readback passes. Preserve immutable historical plan and no-replay guards; report fixed verified-with-stock-changes guidance and safe stock-change counts/names.
- [x] Add RED/GREEN coverage for source changes exclusively on missing unsubmitted models, including reuse of a historically deleted SKU. Freeze the complete source model-ID set, retained identities/images, shop/title, fresh snapshot consistency, mapping and ownership. The next addition reads fresh Agni.
- [x] Add renderer coverage for stock-change evidence; show the explanation without implying a stock write. Run affected backend/frontend tests and independent review.
- [x] Recover the actual product through GET-only marketplace reads, verify the addition preflight, publish assets before index and confirm HTTP hashes. Record only durable engineering facts.

Verified 2026-10-24: accepted-stock and missing-source-change regressions watched RED/GREEN. Affected backend276 tests3162 assertions and frontend280 tests passed; PHP lint and Vite build passed. Independent scoped review found no P1/P2 issues (repair90 tests1076 assertions; modal31 tests). GET-only marketplace recovery completed the saved repair:17 retained variants match,20 deletions absent,4 current stock changes observed without stock writes. Fresh addition preflight finds16 missing variants with current source identities. No addition or batch implicitly submitted. Published JS/CSS returned HTTP200 and matched local SHA256; source HTTP status reports success. Existing Vite chunk-size advisory remains.
