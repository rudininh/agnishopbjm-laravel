# Mobile Agni Catalog Comparison Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make `/mobile/kelola-produk` list only saved Shopee AgniShopBJM products and show cached TikTok and Gita product, variant, and per-variant stock comparisons.

**Architecture:** Keep the current mobile routes. A focused Laravel service selects the source account and builds comparison data using the existing `MarketplaceVariantCoverageService` to establish safe product and variant identity. The controller returns paginated summaries and source-product detail; Vue renders summaries and comparison rows without per-card requests.

**Tech Stack:** Laravel 11, PHP 8.2, Vue 3, Vite, PHPUnit 10, Node test runner.

## Global Constraints

- Use saved catalog tables only; GET routes never refresh remote marketplaces or write database rows.
- Source account is exactly `shopee-agnishopbjm`; destinations are `tiktok-agnishopbjm` and `shopee-gitacollectionbjm`.
- Compare numeric stocks per exact, unambiguous SKU; preserve zero and use `unknown` when evidence is insufficient.
- Derive the Shopee Agni product-card stock total from compared variant stocks when those stocks are available.
- Keep Stock Master adjustment behavior and source Shopee price editing behavior.
- Authenticate price writes, reject stock fields, and scope them to Shopee Agni.
- Display cached-data wording and available update timestamps.

---

### Task 1: Cached comparison service

**Files:**
- Create: `backend/app/Services/MobileAgniCatalogService.php`
- Test: `backend/tests/Feature/MobileAgniCatalogTest.php`

**Interfaces:**
- `sourceShopId(): ?string` resolves one active Shopee Agni shop ID.
- `page(string $search, int $perPage, int $page): LengthAwarePaginator` returns source product summaries with `destinations` for both accounts.
- `detail(string $productId): ?array` returns source detail and per-model `destinations`.
- Each destination summary has `product_state`, `variant_state`, `source_count`, `existing_count`, `missing_count`, `stock_same_count`, `stock_different_count`, `stock_unknown_count`, and `updated_at`.
- Each destination model has `variant_state`, `stock_state`, and nullable `stock`.

- [ ] **Step 1: Write failing backend feature cases.** Set up two `shopee_tokens`, source/Gita `shopee_product` and `shopee_product_model` rows, and TikTok rows. Assert only source shop products enter the page; exact matching SKUs produce `same` and `different`, including zero; missing SKU yields `missing_variant`; absent catalog and ambiguous SKU yield `unknown`. Example core assertion:

```php
$this->assertSame('different', $detail['variants'][0]['destinations']['tiktok-agnishopbjm']['stock_state']);
$this->assertSame(2, $detail['variants'][0]['destinations']['tiktok-agnishopbjm']['stock']);
```

- [ ] **Step 2: Run RED.** `cd backend; .\vendor\bin\phpunit.bat --filter=MobileAgniCatalogTest` must fail because the service or its outputs are absent.
- [ ] **Step 3: Implement the service.** Resolve unique source shop identity from active account-scoped tokens. Query only source shop products for the current page and source models in one batch. Feed source models to `MarketplaceVariantCoverageService::forProducts`. For each destination with a proven target ID, fetch target model/SKU/stock rows in batches scoped to target account or Gita shop; count one exact SKU match, otherwise return `unknown` or `missing_variant` according to coverage. Build summary counts from model states. If target catalog is unavailable, keep `unknown`; do not equate zero with null.
- [ ] **Step 4: Run GREEN.** `cd backend; .\vendor\bin\phpunit.bat --filter=MobileAgniCatalogTest` must pass.
- [ ] **Step 5: Commit.** `git add backend/app/Services/MobileAgniCatalogService.php backend/tests/Feature/MobileAgniCatalogTest.php; git commit -m "feat(mobile): compare Agni catalog with saved destinations"`

### Task 2: Mobile API contract

**Files:**
- Modify: `backend/app/Http/Controllers/MobileProductController.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/MobileAgniCatalogTest.php`

**Interfaces:**
- `GET /api/mobile/products` retains `success`, `data`, and `pagination`, but returns source-only summaries.
- `GET /api/mobile/products/detail?product_id=<id>` returns the source detail, including destination model states; never accepts a different account as source.

- [ ] **Step 1: Add failing endpoint assertions.** Assert source-only search and pagination, 503 when the source shop identity is unavailable, 404 for a Gita product ID, and detail returns comparison rows. Assert price-only save requires login, rejects Gita/TikTok and stock input, updates only source price/cost, and preserves unknown stock.
- [ ] **Step 2: Run RED.** `cd backend; .\vendor\bin\phpunit.bat --filter=MobileAgniCatalogTest` must fail on the old union query and source-unscoped detail.
- [ ] **Step 3: Wire controller to service.** Validate bounded query parameters, call `page()` and `detail()`, and return sanitized availability errors. Restrict the two mobile write routes to Sanctum-authenticated source Shopee products; make the form's write price-only and reject stock input.
- [ ] **Step 4: Run GREEN.** `cd backend; .\vendor\bin\phpunit.bat --filter=MobileAgniCatalogTest` must pass.
- [ ] **Step 5: Commit.** `git add backend/app/Http/Controllers/MobileProductController.php backend/tests/Feature/MobileAgniCatalogTest.php; git commit -m "feat(mobile): serve source-only comparison API"`

### Task 3: Mobile presentation

**Files:**
- Modify: `frontend/src/pages/MobileProductManagement.vue`
- Modify: `frontend/src/App.vue`
- Modify: `frontend/src/components/Navbar.vue`
- Create: `frontend/src/pages/mobileCatalogComparisonState.js`
- Test: `frontend/tests/mobileCatalogComparisonState.test.js`

**Interfaces:**
- `destinationSummary(product, accountKey)` returns Indonesian product, variant, and stock labels from API states.
- `variantComparison(variant, accountKey)` returns `Ada · stok sama`, `Ada · stok beda`, `Varian belum ditemukan`, or `Perlu diperiksa` with nullable quantities.

- [ ] **Step 1: Write failing frontend state tests.** Include `0` stocks, missing product, missing variant, and unknown cases. Example:

```js
assert.equal(variantComparison({ stock: 0, destinations: { 'tiktok-agnishopbjm': { variant_state: 'present', stock_state: 'same', stock: 0 } } }, 'tiktok-agnishopbjm').label, 'Ada · stok sama')
```

- [ ] **Step 2: Run RED.** `cd frontend; node --test tests/mobileCatalogComparisonState.test.js` must fail because the module is absent.
- [ ] **Step 3: Implement helpers and Vue view.** Remove marketplace tabs and parameters, show source-only header and cached-data note, compact the HP guide with native `details`, retain Stock Master panel, render TikTok/Gita summary on each card and per-source-variant comparison in the modal. Keep the source price controls and Stock Master actions. In `App.vue`, hide Order Sync on this route; in `Navbar.vue`, use a closed drawer on this route so the content appears immediately on a phone.
- [ ] **Step 4: Run GREEN and build.** `cd frontend; node --test tests/mobileCatalogComparisonState.test.js; npm run build` must pass.
- [ ] **Step 5: Commit.** `git add frontend/src/pages/MobileProductManagement.vue frontend/src/pages/mobileCatalogComparisonState.js frontend/tests/mobileCatalogComparisonState.test.js; git commit -m "feat(mobile): show Agni destination comparisons"`

### Task 4: Integrated verification

**Files:**
- Modify only files above if verification reveals a concrete defect.

- [ ] **Step 1: Run affected backend suites.** Run `cd backend; .\vendor\bin\phpunit.bat --filter=MobileAgniCatalogTest` and `cd backend; .\vendor\bin\phpunit.bat --filter=MarketplaceVariantCoverageServiceTest`; both must pass.
- [ ] **Step 2: Run frontend tests and build.** `cd frontend; npm test; npm run build` must pass.
- [ ] **Step 3: Inspect local route and built output.** Verify `/mobile/kelola-produk` loads and the JSON list contains only Shopee Agni source products. At a 390px browser viewport, verify the drawer is closed initially, Order Sync is absent, and a product detail shows source/target variant stock. Use read-only GET requests; do not expose customer data in reports.
- [ ] **Step 4: Check changes.** `git diff --check; git status --short` must show no unintended changes.

