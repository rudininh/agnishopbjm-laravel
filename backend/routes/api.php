<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\GitaOrderScrapeController;
use App\Http\Controllers\MarketplaceAccountController;
use App\Http\Controllers\MarketplaceAutoSyncController;
use App\Http\Controllers\MarketplaceTokenSyncController;
use App\Http\Controllers\MarketplaceImportController;
use App\Http\Controllers\MarketplaceProductPublicationController;
use App\Http\Controllers\MarketplaceWebhookController;
use App\Http\Controllers\MobileProductController;
use App\Http\Controllers\MobileVariantController;
use App\Http\Controllers\MobileVariantDeletionController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OmnichannelController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ShopeeMassUploadController;
use App\Http\Controllers\SyncRuntimeController;
use App\Http\Controllers\StbMappingSyncController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\OrphanVariantCleanupController;
use App\Http\Middleware\StockCatalogMutationLock;
use App\Http\Controllers\MarketplaceStockMirrorController;
use App\Http\Controllers\StockHubTiktokProductController;
use App\Http\Controllers\StockHubGitaProductController;
use App\Http\Controllers\StockHubTiktokVariantController;
use App\Http\Controllers\StockHubTiktokVariantRepairController;
use App\Http\Controllers\StockHubTiktokVariantBatchController;
use App\Http\Controllers\StockHubAgniSkuController;

Route::prefix('stock-hub/agni-skus')->group(function (): void {
    Route::get('source/{productId}', [StockHubAgniSkuController::class, 'source'])->whereNumber('productId');
    Route::post('runs', [StockHubAgniSkuController::class, 'start']);
    Route::post('runs/{runId}/step', [StockHubAgniSkuController::class, 'step'])->whereUuid('runId');
    Route::post('runs/{runId}/recover', [StockHubAgniSkuController::class, 'recover'])->whereUuid('runId');
});

Route::prefix('stock-hub/tiktok-variant-batches')->group(function (): void {
    Route::post('runs', [StockHubTiktokVariantBatchController::class, 'start']);
    Route::get('active', [StockHubTiktokVariantBatchController::class, 'active']);
    Route::get('runs/{runId}', [StockHubTiktokVariantBatchController::class, 'show'])->whereUuid('runId');
    Route::post('runs/{runId}/step', [StockHubTiktokVariantBatchController::class, 'step'])->whereUuid('runId');
    Route::post('runs/{runId}/pause', [StockHubTiktokVariantBatchController::class, 'pause'])->whereUuid('runId');
    Route::post('runs/{runId}/resume', [StockHubTiktokVariantBatchController::class, 'resume'])->whereUuid('runId');
});

Route::prefix('stock-hub/tiktok-variant-repairs')->group(function (): void {
    Route::post('runs', [StockHubTiktokVariantRepairController::class, 'start']);
    Route::get('source/{productId}', [StockHubTiktokVariantRepairController::class, 'source'])->whereNumber('productId');
    Route::get('runs/{runId}', [StockHubTiktokVariantRepairController::class, 'show'])->whereUuid('runId');
    Route::post('runs/{runId}/step', [StockHubTiktokVariantRepairController::class, 'step'])->whereUuid('runId');
});
Route::prefix('stock-hub/tiktok-variants')->group(function (): void {
    Route::post('runs', [StockHubTiktokVariantController::class, 'start']);
    Route::get('source/{productId}', [StockHubTiktokVariantController::class, 'source'])->whereNumber('productId');
    Route::get('runs/{runId}', [StockHubTiktokVariantController::class, 'show'])->whereUuid('runId');
    Route::post('runs/{runId}/step', [StockHubTiktokVariantController::class, 'step'])->whereUuid('runId');
    Route::post('runs/{runId}/missing', [StockHubTiktokVariantController::class, 'missing'])->whereUuid('runId');
});

Route::prefix('marketplace/tiktok-product-creation')->group(function (): void {
    Route::get('categories', [StockHubTiktokProductController::class, 'categories']);
    Route::post('runs', [StockHubTiktokProductController::class, 'start']);
    Route::get('source/{productId}', [StockHubTiktokProductController::class, 'source'])->whereNumber('productId');
    Route::get('runs/{runId}', [StockHubTiktokProductController::class, 'show'])->whereUuid('runId');
    Route::post('runs/{runId}/step', [StockHubTiktokProductController::class, 'step'])->whereUuid('runId');
});

Route::prefix('marketplace/gita-product-creation')->group(function (): void {
    Route::get('categories', [StockHubGitaProductController::class, 'categories']);
    Route::get('shipping-channels', [StockHubGitaProductController::class, 'shippingOptions']);
    Route::post('runs', [StockHubGitaProductController::class, 'start']);
    Route::get('source/{productId}', [StockHubGitaProductController::class, 'source'])->whereNumber('productId');
    Route::get('runs/{runId}', [StockHubGitaProductController::class, 'show'])->whereUuid('runId');
    Route::post('runs/{runId}/step', [StockHubGitaProductController::class, 'step'])->whereUuid('runId');
});

Route::prefix('marketplace/stock-mirror/runs')->group(function (): void {
    Route::post('', [MarketplaceStockMirrorController::class, 'start']);
    Route::get('active', [MarketplaceStockMirrorController::class, 'active']);
    Route::get('{runId}', [MarketplaceStockMirrorController::class, 'show'])->whereUuid('runId');
    Route::post('{runId}/step', [MarketplaceStockMirrorController::class, 'step'])->whereUuid('runId');
    Route::post('{runId}/cancel', [MarketplaceStockMirrorController::class, 'cancel'])->whereUuid('runId');
});

Route::prefix('marketplace/orphan-variants')->group(function (): void {
    Route::post('preview', [OrphanVariantCleanupController::class, 'preview']);
    Route::get('{runId}', [OrphanVariantCleanupController::class, 'show'])->whereUuid('runId');
    Route::post('{runId}/scan', [OrphanVariantCleanupController::class, 'scan'])->whereUuid('runId');
    Route::post('{runId}/submit', [OrphanVariantCleanupController::class, 'submit'])->whereUuid('runId');
    Route::post('{runId}/step', [OrphanVariantCleanupController::class, 'step'])->whereUuid('runId')->middleware(StockCatalogMutationLock::class);
});

Route::get('health', fn () => response()->json(['status' => 'ok', 'service' => 'agnishop-api']));
Route::post('gita-order-scrapes/runs', [GitaOrderScrapeController::class, 'store']);
Route::post('gita-order-scrapes/worker/lease', [GitaOrderScrapeController::class, 'claimWorkerLease']);
Route::post('gita-order-scrapes/worker/lease/renew', [GitaOrderScrapeController::class, 'renewWorkerLease']);
Route::post('gita-order-scrapes/worker/lease/release', [GitaOrderScrapeController::class, 'releaseWorkerLease']);
Route::post('gita-order-scrapes/worker/wake', [GitaOrderScrapeController::class, 'wakeWorker']);
Route::get('gita-order-scrapes/latest', [GitaOrderScrapeController::class, 'latest']);
Route::get('gita-order-scrapes/items', [GitaOrderScrapeController::class, 'items']);
Route::post('gita-order-scrapes/sync', [GitaOrderScrapeController::class, 'syncLatest']);
Route::post('gita-order-scrapes/items/{item}/sync', [GitaOrderScrapeController::class, 'syncItem'])->whereNumber('item');
Route::get('shopee/callback', [OmnichannelController::class, 'shopeeCallback']);
Route::get('tiktok/callback', [OmnichannelController::class, 'tiktokCallback']);
Route::get('tiktok-callback', [OmnichannelController::class, 'tiktokCallback']);
Route::post('omnichannel/{action}', [OmnichannelController::class, 'tokenAction'])
    ->where('action', 'connect-shopee(-agnishopbjm|-gitacollectionbjm)?|connect-tiktok(-agnishopbjm)?|auth-shopee(-agnishopbjm|-gitacollectionbjm)?|auth-tiktok(-agnishopbjm)?|get-token-shopee(-agnishopbjm|-gitacollectionbjm)?|get-token-tiktok(-agnishopbjm)?|refresh-token-shopee(-agnishopbjm|-gitacollectionbjm)?|refresh-token-tiktok(-agnishopbjm)?|get-auth-shop-tiktok(-agnishopbjm)?');

Route::get('omnichannel/dashboard', [OmnichannelController::class, 'dashboard']);
Route::get('get-shopee-items', [OmnichannelController::class, 'shopeeItems']);
Route::get('get-tiktok-items', [OmnichannelController::class, 'tiktokItems']);
Route::get('get-stock-master', [OmnichannelController::class, 'stockMaster']);
Route::get('product-variant-analysis', [OmnichannelController::class, 'productVariantAnalysis']);
Route::post('product-variant-analysis/confirm', [OmnichannelController::class, 'confirmProductVariantAnalysisIssue']);
Route::get('product-variant-image-anomalies', [OmnichannelController::class, 'imageVariantAnomalies']);
Route::post('product-variant-image-anomalies/sync-tiktok-from-shopee', [OmnichannelController::class, 'syncTiktokImagesFromShopee']);
Route::get('sku-mapping', [OmnichannelController::class, 'skuMapping']);
Route::post('sku-mapping', [OmnichannelController::class, 'saveSkuMapping']);
Route::post('sku-mapping/sync-marketplaces', [OmnichannelController::class, 'syncMarketplaceCaches']);
Route::post('sku-mapping/update-marketplace-sku', [OmnichannelController::class, 'updateSkuMappingMarketplaceSku'])->middleware(StockCatalogMutationLock::class);
Route::post('sku-mapping/update-marketplace-variant-sku', [OmnichannelController::class, 'updateMarketplaceVariantSku'])->middleware(StockCatalogMutationLock::class);
Route::post('sku-mapping/bulk-update-empty-shopee-variant-skus', [OmnichannelController::class, 'bulkUpdateShopeeEmptyVariantSkus'])->middleware(StockCatalogMutationLock::class);
Route::post('sku-mapping/prepare-missing-variant', [OmnichannelController::class, 'prepareMissingVariant']);
Route::get('tiktok/bulk-missing-variants', [OmnichannelController::class, 'bulkTiktokMissingVariantsPreview']);
Route::post('tiktok/bulk-missing-variants/submit', [OmnichannelController::class, 'bulkSubmitTiktokMissingVariants'])->middleware(StockCatalogMutationLock::class);
Route::post('tiktok/bulk-missing-variants/sku-cleanup/preview', [OmnichannelController::class, 'previewShopeeSkuTiktokCleanup']);
Route::post('tiktok/bulk-missing-variants/sku-cleanup/{runId}/submit', [OmnichannelController::class, 'submitShopeeSkuTiktokCleanup'])->middleware(StockCatalogMutationLock::class);
Route::get('tiktok/variant-reconciliation/products', [OmnichannelController::class, 'tiktokVariantReconciliationProducts']);
Route::get('tiktok/variant-reconciliation/overview', [OmnichannelController::class, 'tiktokVariantReconciliationOverview']);
Route::get('tiktok/variant-reconciliation/preview', [OmnichannelController::class, 'tiktokVariantReconciliationPreview']);
Route::post('tiktok/variant-reconciliation/submit', [OmnichannelController::class, 'submitTiktokVariantReconciliation'])->middleware(StockCatalogMutationLock::class);
Route::post('tiktok-variant/action', [OmnichannelController::class, 'tiktokVariantAction'])->middleware(StockCatalogMutationLock::class);
Route::post('tiktok/delete-variant', [OmnichannelController::class, 'tiktokDeleteVariant'])->middleware(StockCatalogMutationLock::class);
Route::post('tiktok/submit-generated-payload', [OmnichannelController::class, 'tiktokSubmitGeneratedPayload'])->middleware(StockCatalogMutationLock::class);
Route::post('tiktok/get-product', [OmnichannelController::class, 'tiktokGetProduct']);
Route::get('tiktok/get-product-context', [OmnichannelController::class, 'tiktokGetProductContext']);
Route::post('shopee/api-test', [OmnichannelController::class, 'shopeeApiTest']);
Route::get('shopee/api-test-context', [OmnichannelController::class, 'shopeeApiTestContext']);
Route::post('shopee/add-variant', [OmnichannelController::class, 'shopeeAddVariant'])->middleware(StockCatalogMutationLock::class);
Route::post('shopee/delete-variant', [OmnichannelController::class, 'shopeeDeleteVariant'])->middleware(StockCatalogMutationLock::class);
Route::get('runtime/stb-status', [SyncRuntimeController::class, 'stbStatus']);
Route::get('runtime/marketplace-token-sync', [MarketplaceTokenSyncController::class, 'export']);
Route::post('runtime/marketplace-token-import', [MarketplaceTokenSyncController::class, 'import']);
Route::post('runtime/pull-stb-marketplace-tokens', [MarketplaceTokenSyncController::class, 'pull']);
Route::get('runtime/marketplace-token-sync-status', [MarketplaceTokenSyncController::class, 'status'])->middleware('auth:sanctum');
Route::post('runtime/marketplace-operation/acquire', [SyncRuntimeController::class, 'acquireMarketplaceOperation']);
Route::post('runtime/marketplace-operation/renew', [SyncRuntimeController::class, 'renewMarketplaceOperation']);
Route::post('runtime/marketplace-operation/release', [SyncRuntimeController::class, 'releaseMarketplaceOperation']);
Route::post('runtime/stb-mapping-sync', [StbMappingSyncController::class, 'import']);
Route::get('marketplace/auto-sync', [MarketplaceAutoSyncController::class, 'dashboard']);
Route::get('marketplace/auto-sync/runtime-status', [SyncRuntimeController::class, 'status']);
Route::get('marketplace/auto-sync/bridge-status', [SyncRuntimeController::class, 'bridgeStatus']);
Route::get('marketplace/auto-sync/runtime-readiness', [SyncRuntimeController::class, 'readiness']);
Route::get('marketplace/auto-sync/runtime-events', [SyncRuntimeController::class, 'events']);
Route::post('marketplace/auto-sync/runtime-heartbeat', [SyncRuntimeController::class, 'heartbeat']);
Route::post('marketplace/auto-sync/runtime-settings', [SyncRuntimeController::class, 'updateSettings']);
Route::post('marketplace/auto-sync/runtime-online-backup-tick', [SyncRuntimeController::class, 'onlineBackupTick']);
Route::post('marketplace/auto-sync/backup-runner/dry-run', [SyncRuntimeController::class, 'backupRunnerDryRun']);
Route::post('marketplace/auto-sync/backup-runner/run', [SyncRuntimeController::class, 'backupRunnerRun']);
Route::post('marketplace/auto-sync/backup-runner/scheduler-tick', [SyncRuntimeController::class, 'schedulerTick']);
Route::get('marketplace/auto-sync/webhook-logs', [MarketplaceAutoSyncController::class, 'webhookLogs']);
Route::get('marketplace/auto-sync/sync-logs', [MarketplaceAutoSyncController::class, 'syncLogs']);
Route::get('marketplace/auto-sync/safety-check', [MarketplaceAutoSyncController::class, 'safety']);
Route::get('marketplace/auto-sync/order-sync', [MarketplaceAutoSyncController::class, 'orderSync']);
Route::get('marketplace/shipping-labels/orders', [MarketplaceAutoSyncController::class, 'shippingLabelOrders']);
Route::get('marketplace/shipping-labels/order-detail', [MarketplaceAutoSyncController::class, 'shippingLabelOrderDetail']);
Route::post('marketplace/shipping-labels/official-document', [MarketplaceAutoSyncController::class, 'shippingLabelOfficialDocument']);
Route::post('marketplace/shipping-labels/mark-printed', [MarketplaceAutoSyncController::class, 'markShippingLabelsPrinted']);
Route::get('marketplace/auto-sync/stock-anomalies', [MarketplaceAutoSyncController::class, 'stockAnomalies']);
Route::get('marketplace/auto-sync/sku-change-history', [MarketplaceAutoSyncController::class, 'skuChangeHistory']);
Route::get('marketplace/auto-sync/order-watchdog', [MarketplaceAutoSyncController::class, 'orderWatchdog']);
Route::get('marketplace/auto-sync/reconciliation-report', [MarketplaceAutoSyncController::class, 'reconciliationReport']);
Route::get('marketplace/auto-sync/queue-dashboard', [MarketplaceAutoSyncController::class, 'queueDashboard']);
Route::post('marketplace/auto-sync/stock-anomalies/sync', [MarketplaceAutoSyncController::class, 'syncStockAnomaly']);
Route::post('marketplace/auto-sync/stock-anomalies/refresh-products', [MarketplaceAutoSyncController::class, 'refreshStockAnomalyProducts']);
Route::get('marketplace/auto-sync/order-sync/export', [MarketplaceAutoSyncController::class, 'exportOrderSync']);
Route::get('marketplace/auto-sync/order-sync/{id}', [MarketplaceAutoSyncController::class, 'orderSyncDetail'])->whereNumber('id');
Route::post('marketplace/auto-sync/order-sync/{id}/retry', [MarketplaceAutoSyncController::class, 'retryOrderSync'])->whereNumber('id');
Route::post('marketplace/auto-sync/run-safety-check', [MarketplaceAutoSyncController::class, 'runSafetyCheck']);
Route::post('marketplace/auto-sync/sync-shopee-to-tiktok', [MarketplaceAutoSyncController::class, 'syncShopeeToTiktok']);
Route::post('marketplace/auto-sync/instant-check', [MarketplaceAutoSyncController::class, 'instantCheck']);
Route::post('marketplace/auto-sync/retry-open-issues', [MarketplaceAutoSyncController::class, 'retryOpenIssues']);
Route::post('marketplace/auto-sync/bulk-update-empty-skus', [MarketplaceAutoSyncController::class, 'bulkUpdateEmptySkus']);
Route::post('marketplace/auto-sync/poll-shopee-orders', [MarketplaceAutoSyncController::class, 'pollShopeeOrders']);
Route::post('marketplace/auto-sync/poll-tiktok-orders', [MarketplaceAutoSyncController::class, 'pollTiktokOrders']);
Route::get('marketplace/import/shopee-gita/mass-update', [MarketplaceImportController::class, 'downloadShopeeGitaMassUpdate']);
Route::get('marketplace/import/shopee-gita/mass-update/{type}', [MarketplaceImportController::class, 'downloadShopeeGitaMassUpdateFile'])
    ->where('type', 'basic-info|sales-info|media-info|shipping-info|dts-info|republish-items');
Route::get('marketplace/import/shopee-gita/coverage', [MarketplaceImportController::class, 'shopeeGitaCoverage']);
Route::get('marketplace/import/shopee-gita/exceptions', [MarketplaceImportController::class, 'downloadShopeeGitaExceptions']);
Route::post('marketplace/import/shopee-gita/mass-upload/jobs', [ShopeeMassUploadController::class, 'create']);
Route::post('marketplace/import/shopee-gita/mass-upload/worker/wake', [ShopeeMassUploadController::class, 'wake']);
Route::get('marketplace/import/shopee-gita/mass-upload/jobs/current', [ShopeeMassUploadController::class, 'current']);
Route::get('marketplace/import/shopee-gita/mass-upload/jobs', [ShopeeMassUploadController::class, 'index']);
Route::prefix('internal/shopee-gita-mass-upload')->middleware('shopee.mass-upload.worker')->group(function () {
    Route::post('heartbeat', [ShopeeMassUploadController::class, 'heartbeat']);
    Route::post('claim', [ShopeeMassUploadController::class, 'claim']);
    Route::post('jobs/{job}/renew', [ShopeeMassUploadController::class, 'renew'])->whereNumber('job');
    Route::get('jobs/{job}/files/{file}/download', [ShopeeMassUploadController::class, 'download'])->whereNumber(['job', 'file']);
    Route::post('jobs/{job}/files/{file}/event', [ShopeeMassUploadController::class, 'event'])->whereNumber(['job', 'file']);
    Route::post('jobs/{job}/files/{file}/reconcile', [ShopeeMassUploadController::class, 'reconcile'])->whereNumber(['job', 'file']);
    Route::post('jobs/{job}/terminal', [ShopeeMassUploadController::class, 'terminal'])->whereNumber('job');
});
Route::post('marketplace/import/manual-stock-sync', [MarketplaceImportController::class, 'manualStockSync']);
Route::get('marketplace/import/lazada/mass-update', [MarketplaceImportController::class, 'downloadLazadaMassUpdate']);
Route::get('marketplace/import/lazada/advanced-update', [MarketplaceImportController::class, 'downloadLazadaAdvancedUpdate']);
Route::post('webhooks/shopee', [MarketplaceWebhookController::class, 'shopee']);
Route::post('webhooks/tiktok', [MarketplaceWebhookController::class, 'tiktok']);

Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login']);
});

Route::post('auth/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

Route::get('marketplace/accounts', [MarketplaceAccountController::class, 'index']);
Route::post('marketplace/products/{product}/publish', [MarketplaceProductPublicationController::class, 'publish']);
Route::get('marketplace/products/publication-runs/{run}', [MarketplaceProductPublicationController::class, 'show']);
Route::post('marketplace/products/publication-runs/{run}/retry', [MarketplaceProductPublicationController::class, 'retry']);
Route::apiResource('products', ProductController::class);
Route::apiResource('categories', CategoryController::class)->only(['index', 'show', 'store', 'update', 'destroy']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('marketplace/accounts', [MarketplaceAccountController::class, 'store']);
    Route::put('marketplace/accounts/{accountKey}', [MarketplaceAccountController::class, 'update']);
    Route::post('marketplace/accounts/{accountKey}/test', [MarketplaceAccountController::class, 'test']);

    Route::get('cart', [CartController::class, 'show']);
    Route::post('cart/items', [CartController::class, 'addItem']);
    Route::put('cart/items/{item}', [CartController::class, 'updateItem']);
    Route::delete('cart/items/{item}', [CartController::class, 'removeItem']);

    Route::post('orders', [OrderController::class, 'checkout']);
    Route::get('orders', [OrderController::class, 'index']);
    Route::get('orders/{order}', [OrderController::class, 'show']);

});
Route::get('pos/stock-master-products', [PosController::class, 'stockMasterProducts']);
Route::post('pos/offline-orders', [PosController::class, 'checkout']);

// Mobile Product Management Routes
Route::prefix('mobile')->group(function () {
    Route::get('products', [MobileProductController::class, 'index']);
    Route::get('products/detail', [MobileProductController::class, 'show']);
    Route::get('products/profit-calculation', [MobileProductController::class, 'profitCalculation']);
    Route::prefix('stock-master')->group(function () {
        Route::get('search', [MobileProductController::class, 'searchStockMaster']);
        Route::post('adjustments', [MobileProductController::class, 'adjustStockMaster']);
        Route::get('adjustments', [MobileProductController::class, 'stockMasterAdjustmentHistory']);
    });
    Route::post('variant-deletions', [MobileVariantDeletionController::class, 'start']);
    Route::get('variant-deletions/source/{productId}', [MobileVariantDeletionController::class, 'source'])->whereNumber('productId');
    Route::get('variant-deletions/{runId}', [MobileVariantDeletionController::class, 'show'])->whereUuid('runId');
    Route::post('variant-deletions/{runId}/prepare', [MobileVariantDeletionController::class, 'prepare'])->whereUuid('runId');
    Route::post('variant-deletions/{runId}/confirm', [MobileVariantDeletionController::class, 'confirm'])->whereUuid('runId');
    Route::post('variant-deletions/{runId}/step', [MobileVariantDeletionController::class, 'step'])->whereUuid('runId');
    Route::post('variant-deletions/{runId}/cancel', [MobileVariantDeletionController::class, 'cancel'])->whereUuid('runId');
    Route::post('variant-assets', [MobileVariantController::class, 'uploadAsset']);
    Route::post('variant-queue', [MobileVariantController::class, 'enqueue']);
    Route::get('variant-queue', [MobileVariantController::class, 'queue']);
    Route::match(['get', 'post'], 'variant-worker', [MobileVariantController::class, 'worker']);
    Route::get('variant-queue/request/{key}', [MobileVariantController::class, 'queuedRequest'])->whereUuid('key');
    Route::post('variant-runs', [MobileVariantController::class, 'start']);
    Route::get('variant-runs/source/{productId}', [MobileVariantController::class, 'source'])->whereNumber('productId');
    Route::get('variant-runs/source/{productId}/tiers', [MobileVariantController::class, 'tiers'])->whereNumber('productId');
    Route::get('variant-runs/{runId}', [MobileVariantController::class, 'show'])->whereUuid('runId');
    Route::post('variant-runs/{runId}/cancel', [MobileVariantController::class, 'cancelDraft'])->whereUuid('runId');
    Route::post('variant-runs/{runId}/step', [MobileVariantController::class, 'step'])->whereUuid('runId');
    Route::post('variant-runs/{runId}/retry-agni', [MobileVariantController::class, 'retryAgni'])->whereUuid('runId');
    Route::post('variant-runs/{runId}/retry-gita', [MobileVariantController::class, 'retryGita'])->whereUuid('runId');
    Route::post('variant-runs/{runId}/retry-tiktok', [MobileVariantController::class, 'retryTiktok'])->whereUuid('runId');
    Route::post('variant-runs/{runId}/repair-agni', [MobileVariantController::class, 'repairAgni'])->whereUuid('runId');
    Route::post('variant-runs/{runId}/correct', [MobileVariantController::class, 'correct'])->whereUuid('runId');
    Route::post('variant-runs/{runId}/assets', [MobileVariantController::class, 'replacementAsset'])->whereUuid('runId');
    Route::post('products/update-stock-price', [MobileProductController::class, 'updateStockPrice']);
});
Route::post('mobile/products/update-cost-price', [MobileProductController::class, 'updateCostPrice'])->middleware('auth:sanctum');
