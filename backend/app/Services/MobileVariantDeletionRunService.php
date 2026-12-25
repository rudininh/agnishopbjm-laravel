<?php

namespace App\Services;

use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

final class MobileVariantDeletionRunService
{
    private const AGNI = 'shopee-agnishopbjm';
    private const GITA = 'shopee-gitacollectionbjm';
    private const TIKTOK = 'tiktok-agnishopbjm';
    private const TERMINAL = ['completed', 'blocked', 'cancelled'];

    public function __construct(
        private MobileVariantDeletionGateway $gateway,
        private MobileVariantDeletionIdentity $identity,
        private MobileVariantDeletionReconciler $reconciler,
    ) {}

    public function start(array $input): array
    {
        $product = MobileVariantInput::canonicalDecimalId((string) $input['source_product_id']);
        $variant = MobileVariantInput::canonicalDecimalId((string) $input['source_variant_id']);
        abort_if($product === '0' || $variant === '0' || (string) (int) $product !== $product
            || (string) (int) $variant !== $variant, 422, 'ID produk atau varian tidak valid.');
        $requestKey = strtolower($input['request_key']);
        $release = null;
        $manualLock = null;
        try {
            return DB::transaction(function () use ($input, $product, $variant, $requestKey, &$release, &$manualLock): array {
                $replay = $this->runs()->where('request_key', $requestKey)->first();
                if ($replay !== null) return $this->replay($replay, $product, $variant);

                $release = MobileVariantInterlock::claimSources([$product], shared: true);
                $guard = MobileVariantInterlock::lockSource($product);
                $replay = $this->runs()->where('request_key', $requestKey)->first();
                if ($replay !== null) return $this->replay($replay, $product, $variant);

                abort_if($guard->delete_run_id !== null, 409, 'Penghapusan varian produk masih aktif.');
                $state = [];
                if ($guard->run_id !== null) {
                    $lock = Cache::lock('mobile-variant-step:'.$guard->run_id, 900);
                    abort_unless($lock->get(), 409, 'Proses varian produk masih berjalan. Coba lagi setelah selesai.');
                    $manualLock = $lock;
                    $manual = DB::table('mobile_variant_runs')->where('id', $guard->run_id)
                        ->where('source_product_id', $product)->lockForUpdate()->first();
                    abort_unless($manual && MobileVariantInterlock::canPauseForDeletion($manual, $this->state($manual)),
                        409, 'Proses varian produk masih aktif.');
                    $state['resume_manual_id'] = $manual->id;
                }
                $id = (string) Str::uuid();
                $added = $this->runs()->insertOrIgnore([
                    'id' => $id, 'request_key' => $requestKey, 'source_product_id' => $product, 'source_variant_id' => $variant,
                    'status' => 'draft', 'phase' => 'prepare', 'state' => json_encode((object) $state, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
                ]);
                if (! $added) {
                    $replay = $this->runs()->where('request_key', $requestKey)->firstOrFail();
                    return $this->replay($replay, $product, $variant);
                }
                DB::table('mobile_variant_guards')->where('source_product_id', $product)->update(['run_id' => null, 'delete_run_id' => $id]);
                if (!empty($input['local_preview'])) {
                    $run = $this->runs()->find($id);
                    try {
                        $owner = $this->owner($run, $input['seller_sku'] ?? null);
                        $sku = $owner['listings'][self::AGNI]['seller_sku'] ?? '';
                        abort_unless(is_string($sku) && trim($sku) !== '' && $sku === ($input['seller_sku'] ?? null),
                            409, 'SKU tidak sesuai dengan Stock Master. Muat ulang produk.');
                        $this->assertStockSku($owner['stock'], $sku);
                    } catch (DomainException $error) {
                        abort(409, $error->getMessage());
                    }
                    $state['intent'] = [
                        'seller_sku' => $sku, 'stock_master_id' => $owner['stock_master_id'],
                        'variant_name' => $owner['stock']->variant_name, 'stock_qty' => (int) $owner['stock']->stock_qty,
                        'listings' => $owner['listings'], 'revision' => bin2hex(random_bytes(32)),
                        'legacy' => $owner['legacy'] ?? false,
                    ];
                    return $this->save($run, $state, 'ready', 'confirm');
                }
                return $this->stored($id);
            });
        } finally {
            $manualLock?->release();
            if ($release !== null) $release();
        }
    }

    public function prepare(string $runId, bool $worker = false): array
    {
        return $this->serialized($runId, function (object $run) use ($worker): array {
            $state = $this->state($run);
            abort_unless($worker === ($run->queued_at !== null) && (!isset($state['intent'])
                || ($worker && isset($state['confirmed_at']))), 409, 'Pratinjau ini dikelola oleh antrean.');
            abort_unless(in_array($run->status, ['draft', 'ready'], true), 409, 'Pratinjau tidak tersedia pada tahap ini.');
            MobileVariantInterlock::assertDeletionOwner($run->source_product_id, $run->id);
            $lease = app(MarketplaceStockMirrorLease::class);
            try {
                $lease->acquire();
                $owner = $this->owner($run);
                if ($worker && ($owner['stock_master_id'] !== $state['intent']['stock_master_id']
                    || $owner['listings'] !== $state['intent']['listings'])) {
                    return $this->block($run, [], 'Relasi varian berubah sejak konfirmasi. Periksa produk kembali.');
                }
                foreach ([self::AGNI, self::GITA, self::TIKTOK] as $account) {
                    $lease->renew();
                    $views[$account] = $this->gateway->snapshot($account, $run->source_product_id);
                }
                if ($views[self::AGNI]['product_id'] !== $run->source_product_id) {
                    throw new DomainException('Produk Agni berubah.');
                }
                try {
                    $plan = $this->identity->prepare($run->source_variant_id, $views[self::AGNI], $views[self::GITA], $views[self::TIKTOK], $owner);
                } catch (DomainException $error) {
                    return $this->block($run, [], $error->getMessage());
                }
                $this->assertStockSku($owner['stock'], $plan['seller_sku']);
                if ($worker && $plan['seller_sku'] !== $state['intent']['seller_sku']) {
                    return $this->block($run, [], 'SKU varian berubah sejak konfirmasi. Periksa produk kembali.');
                }
                foreach ($plan['pins'] as $account => &$pin) {
                    if ($pin['status'] === 'present') {
                        $pin['contract'] = $this->gateway->contract($views[$account], $pin['variant_id']);
                        if ($account === self::TIKTOK) {
                            $pin['normalized_measurements'] = true;
                            $pin['stable_image_urls'] = true;
                            $this->assertTiktokAvailable($run, $pin);
                        }
                    }
                    $pin['target'] = collect($views[$account]['variants'])->firstWhere('id', $pin['variant_id']);
                    $pin['listed_product_id'] = $owner['listings'][$account]['product_id'] ?? null;
                    $pin['listed_variant_id'] = $owner['listings'][$account]['variant_id'] ?? null;
                }
                unset($pin);
                $this->assertDestinationReservations($run, $plan);
                $plan['revision'] = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
                $plan['variant_name'] = $owner['stock']->variant_name;
                $plan['stock_qty'] = (int) $owner['stock']->stock_qty;
                $lease->renew();
                $releaseTarget = null;
                try {
                    return DB::transaction(function () use ($run, $plan, &$releaseTarget): array {
                        $releaseTarget = MobileVariantInterlock::claimDeletionShopeeTargets([
                            $plan['pins'][self::AGNI], $plan['pins'][self::GITA],
                        ]);
                        $this->assertDestinationReservations($run, $plan);
                        $this->assertCurrentOwner($run, $plan);
                        $this->runs()->where('id', $run->id)->update(['stock_master_id' => $plan['stock_master_id']]);
                        if ($run->queued_at !== null) {
                            return $this->save($run, ['plan' => $plan, 'results' => []], 'running', $plan['order'][0]);
                        }
                        return $this->save($run, ['plan' => $plan, 'results' => []], 'ready', 'confirm');
                    });
                } finally {
                    if ($releaseTarget !== null) $releaseTarget();
                }
            } catch (MarketplaceOperationBusy) {
                abort(409, 'Marketplace sedang memproses operasi lain.');
            } catch (MobileVariantIncompleteRead) {
                return $this->save($run, ['message' => 'Pratinjau belum dapat diverifikasi. Coba lagi.'], 'draft', 'prepare');
            } catch (DomainException) {
                return $this->block($run, [], 'Identitas atau snapshot varian tidak memenuhi syarat penghapusan.');
            } catch (RuntimeException) {
                return $this->save($run, ['message' => 'Pratinjau belum dapat diverifikasi. Coba lagi.'], 'draft', 'prepare');
            } finally {
                $lease->release();
            }
        });
    }

    public function confirm(string $runId, string $revision, bool $enqueue = false): array
    {
        return $this->serialized($runId, function (object $run) use ($revision, $enqueue): array {
            $state = $this->state($run);
            abort_unless(($state['intent']['revision'] ?? $state['plan']['revision'] ?? null) === $revision, 409, 'Revisi pratinjau tidak sesuai.');
            if (isset($state['confirmed_at'])) return $this->present($run);
            abort_unless($run->status === 'ready', 409, 'Pratinjau belum siap.');
            MobileVariantInterlock::assertDeletionOwner($run->source_product_id, $run->id);
            $state['confirmed_at'] = now()->toIso8601String();
            if (isset($state['intent']) || $enqueue) {
                return DB::transaction(function () use ($run, $state) {
                    $this->runs()->where('id', $run->id)->update(['queued_at' => now()]);
                    return isset($state['intent'])
                        ? $this->save($run, $state, 'draft', 'prepare')
                        : $this->save($run, $state, 'running', $state['plan']['order'][0]);
                });
            }
            return $this->save($run, $state, 'running', $state['plan']['order'][0]);
        });
    }

    public function step(string $runId, bool $worker = false): array
    {
        return $this->serialized($runId, function (object $run) use ($worker): array {
            abort_unless($worker === ($run->queued_at !== null), 409, 'Penghapusan ini dikelola oleh antrean.');
            if (in_array($run->status, self::TERMINAL, true)) return $this->present($run);
            abort_unless(in_array($run->status, ['running', 'reconciliation_required'], true), 409, 'Konfirmasi penghapusan diperlukan.');
            MobileVariantInterlock::assertDeletionOwner($run->source_product_id, $run->id);
            $state = $this->state($run);
            $pin = $state['plan']['pins'][$run->phase];
            $attempt = $this->attempts($run)->where('account_key', $run->phase)->first();
            $lease = app(MarketplaceStockMirrorLease::class);
            try {
                $lease->acquire();
                $lease->renew();
                if ($attempt !== null) return $this->readAttempt($run, $state, $pin, $lease);
                return $this->dispatch($run, $state, $pin, $lease);
            } catch (MarketplaceOperationBusy) {
                abort(409, 'Marketplace sedang memproses operasi lain.');
            } finally {
                $lease->release();
            }
        });
    }

    public function show(string $runId): array
    {
        $run = $this->runs()->where('id', $runId)->firstOrFail();
        if ($run->queued_at !== null || ! $this->canReadAttempt($run)) return $this->present($run);
        return $this->serialized($runId, function (object $run): array {
            if (! $this->canReadAttempt($run)) return $this->present($run);
            $catalog = Cache::lock('stock-catalog-mutation', 900);
            if (! $catalog->get()) return $this->present($run);
            try {
                MobileVariantInterlock::assertDeletionOwner($run->source_product_id, $run->id);
                $state = $this->state($run);
                return $this->readAttempt($run, $state, $state['plan']['pins'][$run->phase]);
            } finally {
                $catalog->release();
            }
        }, fallback: fn (): array => $this->stored($runId));
    }

    public function cancel(string $runId): array
    {
        return $this->serialized($runId, function (object $run): array {
            if ($run->status === 'cancelled') return $this->present($run);
            abort_if(in_array($run->status, self::TERMINAL, true) || $this->attempts($run)->exists(),
                409, 'Proses dengan riwayat pengiriman tidak dapat dibatalkan.');
            return DB::transaction(function () use ($run): array {
                MobileVariantInterlock::assertDeletionOwner($run->source_product_id, $run->id);
                $this->release($run);
                return $this->save($run, $this->state($run), 'cancelled', 'cancelled');
            });
        });
    }

    private function canReadAttempt(object $run): bool
    {
        return ! in_array($run->status, self::TERMINAL, true)
            && $this->attempts($run)->where('account_key', $run->phase)->exists();
    }

    private function stored(string $runId): array
    {
        return $this->present($this->runs()->where('id', $runId)->firstOrFail());
    }

    public function source(string $productId): ?array
    {
        $id = DB::table('mobile_variant_guards')->where('source_product_id', MobileVariantInput::canonicalDecimalId($productId))
            ->value('delete_run_id');
        return $id === null ? null : $this->stored($id);
    }

    private function dispatch(object $run, array $state, array $pin, MarketplaceStockMirrorLease $lease): array
    {
        $account = $pin['account_key'];
        try {
            $fresh = $this->gateway->snapshot($account, $run->source_product_id);
            $this->assertPin($pin, $fresh, $state['plan']['seller_sku']);
            if ($account === self::TIKTOK && $pin['status'] === 'present') $this->assertTiktokAvailable($run, $pin);
            if ($account !== self::AGNI && $pin['status'] === 'present') {
                $lease->renew();
                $source = $this->gateway->snapshot(self::AGNI, $run->source_product_id);
                $this->assertPin($state['plan']['pins'][self::AGNI], $source, $state['plan']['seller_sku']);
            }
            $this->assertDestinationReservations($run, $state['plan']);
            $send = $pin['status'] === 'present' ? $this->gateway->prepareDelete($account, $fresh, $pin['variant_id'], $run->id) : null;
            $lease->renew();
            $this->assertCurrentOwner($run, $state['plan']);
        } catch (MobileVariantIncompleteRead) {
            return $this->wait($run, $state, 'Snapshot marketplace belum dapat diperiksa. Coba lagi.', attempted: false);
        } catch (DomainException) {
            return $this->block($run, $state, 'Identitas atau isi varian berubah. Buat pratinjau baru.');
        } catch (RuntimeException) {
            return $this->wait($run, $state, 'Snapshot marketplace belum dapat diperiksa. Coba lagi.', attempted: false);
        }

        if ($send === null) return $this->verified($run, $state, $pin, 'already_absent');

        // End this transaction before calling a marketplace. An existing marker is readback-only.
        abort_if(DB::transactionLevel() !== 0, 503, 'Pencatatan percobaan tidak tersedia.');
        DB::transaction(function () use ($run, $state, $account): void {
            $this->assertCurrentOwner($run, $state['plan']);
            $this->attempts($run)->insert([
                'id' => (string) Str::uuid(), 'run_id' => $run->id, 'account_key' => $account,
                'attempted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        try {
            $lease->renew();
            $send();
        } catch (MobileVariantDeletionRejected) {
            return $this->block($run, $state, 'Marketplace menolak penghapusan varian.', rejected: true);
        } catch (Throwable) {
            return $this->wait($run, $state, 'Hasil pengiriman belum pasti. Periksa status marketplace.');
        }
        return $this->readAttempt($run, $state, $pin, $lease);
    }

    private function readAttempt(object $run, array $state, array $pin, ?MarketplaceStockMirrorLease $lease = null): array
    {
        $cleanup = $run->queued_at !== null && $pin['account_key'] !== self::TIKTOK;
        if ($cleanup) {
            $attempt = $this->attempts($run)->where('account_key', $pin['account_key'])->firstOrFail();
            $receipt = json_decode($attempt->result ?? '{}', true, flags: JSON_THROW_ON_ERROR)['option_cleanup'] ?? null;
            if ($receipt !== null) {
                // Removing an option can shift surviving tier indexes. Verify the recorded new layout.
                return $this->finishShopeeOptions($run, $state, $pin, $attempt, $receipt, $lease);
            }
        }
        try {
            $fresh = $this->gateway->readback($run->source_product_id, $pin);
            if (! $this->sameProduct($pin, $fresh)
                || in_array($pin['variant_id'], array_column($fresh['variants'], 'id'), true)
                || !$this->matchesContract($pin, $fresh, null)
                || ($pin['account_key'] !== self::TIKTOK
                    && $pin['survivor_fingerprint'] !== $this->identity->fingerprint($fresh['variants']))) {
                return $this->wait($run, $state, 'Varian belum terbukti hilang dengan semua varian lain tetap sesuai.');
            }
            $lease?->renew();
        } catch (DomainException $error) {
            if ($pin['account_key'] === self::TIKTOK
                && $error->getMessage() === 'Produk TikTok memiliki perubahan tertunda atau belum aktif. Selesaikan pemeriksaan di Seller Center.') {
                return $this->wait($run, $state, 'TikTok sedang meninjau perubahan varian. Tunggu persetujuan di Seller Center, lalu pilih Periksa Status. Penghapusan tidak dikirim ulang.');
            }
            return $this->wait($run, $state, 'Hasil marketplace belum dapat diverifikasi.');
        } catch (RuntimeException) {
            return $this->wait($run, $state, 'Hasil marketplace belum dapat diverifikasi.');
        }
        if ($cleanup) return $this->finishShopeeOptions($run, $state, $pin, $attempt, null, $lease);
        return $this->verified($run, $state, $pin, 'verified');
    }

    private function finishShopeeOptions(object $run, array $state, array $pin, object $attempt, ?array $receipt,
        ?MarketplaceStockMirrorLease $lease): array
    {
        $verified = false;
        try {
            $verified = app(MobileVariantShopeeGateway::class)->cleanupDeletedOptions($pin, $receipt,
                function (array $update) use ($run, $state, $attempt, $lease) {
                    if (!$lease || DB::transactionLevel() !== 0) throw new RuntimeException('Worker tidak tersedia.');
                    $lease->renew();
                    $this->assertCurrentOwner($run, $state['plan']);
                    $this->assertDestinationReservations($run, $state['plan']);
                    $claimed = $this->attempts($run)->where('id', $attempt->id)->whereNull('result')
                        ->whereNull('outcome')->update([
                            'result' => json_encode(['option_cleanup' => $update], JSON_THROW_ON_ERROR),
                            'updated_at' => now(),
                        ]);
                    if ($claimed !== 1) throw new RuntimeException('Pembaruan opsi sudah tercatat.');
                });
        } catch (DomainException|RuntimeException) {
            // Keep the deletion marker. The worker must never submit delete_model again.
        }
        if (!$verified) return $this->wait($run, $state, 'Model terhapus. Opsi variasi Shopee belum terverifikasi.');
        return $this->verified($run, $state, $pin, 'verified');
    }

    private function matchesContract(array $pin, array $fresh, ?string $excludedVariant): bool
    {
        // Existing confirmations must still use the comparison rules they were created with.
        return $pin['contract'] === $this->gateway->contract($fresh, $excludedVariant,
            $pin['normalized_measurements'] ?? false, $pin['stable_image_urls'] ?? false);
    }

    private function assertPin(array $pin, array $fresh, string $sku): void
    {
        if (! $this->sameProduct($pin, $fresh)) throw new DomainException('Produk tujuan berubah.');
        $present = $pin['status'] === 'present';
        $matches = array_values(array_filter($fresh['variants'], static fn (array $variant): bool => $variant['seller_sku'] === $sku));
        if (($present && (count($matches) !== 1 || $this->identity->fingerprint($matches[0]) !== $this->identity->fingerprint($pin['target'])
                    || count($fresh['variants']) < 2))
            || (! $present && ($matches !== [] || in_array($pin['listed_variant_id'], array_column($fresh['variants'], 'id'), true)))) {
            throw new DomainException('Identitas target berubah.');
        }
        foreach ($fresh['sku_owners'] as $owner) {
            if ($owner['seller_sku'] === $sku && (! $present || (string) $owner['product_id'] !== $pin['product_id']
                || (string) $owner['variant_id'] !== $pin['variant_id'])) {
                throw new DomainException('Pemilik SKU berubah.');
            }
        }
        $survivors = array_values(array_filter($fresh['variants'], static fn (array $v): bool => $v['id'] !== $pin['variant_id']));
        if ($pin['survivor_fingerprint'] !== $this->identity->fingerprint($survivors)
            || ($present && !$this->matchesContract($pin, $fresh, $pin['variant_id']))) {
            throw new DomainException('Isi varian tersisa berubah.');
        }
    }

    private function sameProduct(array $pin, array $snapshot): bool
    {
        return $snapshot['complete'] && $snapshot['account_key'] === $pin['account_key']
            && $snapshot['shop_id'] === $pin['shop_id'] && $snapshot['product_id'] === $pin['product_id'];
    }

    private function assertDestinationReservations(object $run, array $plan): void
    {
        StockHubTiktokVariantInterlock::assertSourceSkuAvailable($run->source_product_id);
        foreach ([self::GITA, self::TIKTOK] as $account) {
            $pin = $plan['pins'][$account];
            $product = $pin['product_id'] ?? $pin['listed_product_id'];
            if ($product === null) continue;
            try {
                MobileVariantInterlock::assertTargetAvailable($account, $product, $pin['shop_id'], $run->id);
            } catch (ConflictHttpException $error) {
                throw new DomainException($error->getMessage(), previous: $error);
            }
            if (DB::table('orphan_variant_cleanup_guards')->where('product_key', $account.':'.$product)
                ->where('status', '<>', 'clear')->exists()) {
                throw new DomainException('Produk tujuan sedang diproses atau memiliki penghapusan yang belum terverifikasi.');
            }
        }
    }

    private function assertTiktokAvailable(object $run, array $pin): void
    {
        StockHubTiktokVariantInterlock::assertRepairAvailable($run->source_product_id, $pin['product_id']);
        StockHubTiktokVariantInterlock::assertAdditionAvailable($run->source_product_id, $pin['product_id']);
    }

    private function owner(object $run, ?string $previewSku = null): array
    {
        $state = $this->state($run);
        if (!empty($state['intent']['legacy'])) {
            return $this->legacyOwner($run, $state['intent']['seller_sku'], $state);
        }
        $source = DB::table('marketplace_listings')->where([
            'account_key' => self::AGNI, 'remote_product_id' => $run->source_product_id, 'remote_variant_id' => $run->source_variant_id,
        ])->whereRaw('is_active IS TRUE')->get();
        if ($source->isEmpty() && $previewSku !== null && trim($previewSku) !== '') {
            return $this->legacyOwner($run, $previewSku, $state);
        }
        if ($source->count() !== 1) throw new DomainException('Pemilik listing Agni tidak jelas.');
        $id = (int) $source->first()->stock_master_id;
        $stock = DB::table('stock_master')->where('id', $id)->first();
        if ($stock === null) throw new DomainException('Stock Master tidak ditemukan.');
        $listings = [];
        foreach (DB::table('marketplace_listings')->where('stock_master_id', $id)
            ->selectRaw('*, CASE WHEN is_active IS TRUE THEN 1 ELSE 0 END AS active')->get() as $listing) {
            $listings[$listing->account_key] = [
                'product_id' => (string) $listing->remote_product_id, 'variant_id' => (string) $listing->remote_variant_id,
                'seller_sku' => $listing->seller_sku, 'is_active' => (bool) $listing->active,
            ];
        }
        ksort($listings);
        return ['stock_master_id' => $id, 'stock' => $stock, 'listings' => $listings];
    }

    // Older catalog imports kept Shopee IDs on Stock Master without marketplace_listings.
    // Build a read-only candidate for this request. The worker still validates all live IDs and options.
    private function legacyOwner(object $run, string $sku, array $state): array
    {
        $error = 'SKU belum terhubung secara unik ke Stock Master. Periksa pemetaan varian ini.';
        if (!Schema::hasColumns('stock_master', ['shopee_product_id', 'shopee_sku'])
            || !Schema::hasTable('shopee_product') || !Schema::hasTable('shopee_product_model')) {
            throw new DomainException($error);
        }
        $stock = DB::table('stock_master')->where('internal_sku', $sku)->where('shopee_seller_sku', $sku)->first();
        if (!$stock || $stock->internal_sku !== $sku || $stock->shopee_seller_sku !== $sku
            || DB::table('marketplace_listings')->where('stock_master_id', $stock->id)->orWhere('seller_sku', $sku)->exists()) {
            throw new DomainException($error);
        }
        $this->assertStockSku($stock, $sku);
        $listings = [];
        foreach ([self::AGNI, self::GITA, self::TIKTOK] as $account) {
            if (isset($state['results'][$account])) {
                // Verified deletions remove their cache rows. Keep their confirmed IDs for later checks.
                $listings[$account] = $state['intent']['listings'][$account] ?? null;
                continue;
            }
            if ($account === self::TIKTOK) {
                if (!Schema::hasTable('tiktok_products')) continue;
                $query = DB::table('tiktok_products')->where('seller_sku', $sku)->whereRaw('is_active IS TRUE');
                if (Schema::hasColumn('tiktok_products', 'account_key')) $query->where('account_key', $account);
                $rows = $query->get(['product_id', 'sku_id as variant_id', 'seller_sku']);
            } else {
                $shops = DB::table('shopee_tokens')->where('account_key', $account)->whereRaw('is_active IS TRUE')
                    ->distinct()->pluck('shop_id');
                if ($shops->count() !== 1) throw new DomainException($error);
                $rows = DB::table('shopee_product_model as m')->join('shopee_product as p', 'm.item_id', '=', 'p.item_id')
                    ->where('p.shop_id', $shops->first())->where('m.model_sku', $sku)->where('p.status', '<>', 'DELETED')
                    ->get(['m.item_id as product_id', 'm.model_id as variant_id', 'm.model_sku as seller_sku']);
            }
            if ($rows->isEmpty() && $account !== self::AGNI) continue;
            if ($rows->count() !== 1 || $rows->first()->seller_sku !== $sku) throw new DomainException($error);
            $product = (string) $rows->first()->product_id;
            $variant = (string) $rows->first()->variant_id;
            if (!ctype_digit($product) || !ctype_digit($variant)
                || ($account === self::AGNI && ($product !== $run->source_product_id || $variant !== $run->source_variant_id))
                || DB::table('marketplace_listings')->where(['account_key' => $account, 'remote_product_id' => $product,
                    'remote_variant_id' => $variant])->exists()) throw new DomainException($error);
            $listings[$account] = ['product_id' => $product, 'variant_id' => $variant, 'seller_sku' => $sku, 'is_active' => true];
        }
        $legacyId = [(string) $stock->shopee_product_id, (string) $stock->shopee_sku];
        if (!collect($listings)->only([self::AGNI, self::GITA])->contains(fn ($row) =>
            $row && [$row['product_id'], $row['variant_id']] === $legacyId)) throw new DomainException($error);
        ksort($listings);
        return ['stock_master_id' => (int) $stock->id, 'stock' => $stock, 'listings' => $listings, 'legacy' => true];
    }

    private function assertStockSku(object $stock, string $sku): void
    {
        if (! in_array($sku, [$stock->internal_sku, $stock->shopee_seller_sku], true)
            || DB::table('stock_master')->where('id', '<>', $stock->id)
                ->where(fn ($q) => $q->where('internal_sku', $sku)->orWhere('shopee_seller_sku', $sku))->exists()) {
            throw new DomainException('Pemilik SKU Stock Master tidak jelas.');
        }
    }

    private function assertCurrentOwner(object $run, array $plan): void
    {
        MobileVariantInterlock::assertDeletionOwner($run->source_product_id, $run->id);
        $owner = $this->owner($run);
        $this->assertStockSku($owner['stock'], $plan['seller_sku']);
        if ($owner['stock_master_id'] !== $plan['stock_master_id']) throw new DomainException('Pemilik varian berubah.');
        foreach ($plan['pins'] as $account => $pin) {
            $listing = $owner['listings'][$account] ?? [];
            if (($listing['product_id'] ?? null) !== $pin['listed_product_id'] || ($listing['variant_id'] ?? null) !== $pin['listed_variant_id']
                || ($pin['product_id'] === null && $pin['listed_product_id'] !== null)
                || ($account === $run->phase && $pin['status'] === 'present'
                    && (! ($listing['is_active'] ?? false) || $listing['seller_sku'] !== $plan['seller_sku']))) {
                throw new DomainException('Relasi varian berubah.');
            }
        }
    }

    private function verified(object $run, array $state, array $pin, string $outcome): array
    {
        return DB::transaction(function () use ($run, $state, $pin, $outcome): array {
            MobileVariantInterlock::assertDeletionOwner($run->source_product_id, $run->id);
            $product = $pin['product_id'] ?? $pin['listed_product_id'];
            $variant = $pin['variant_id'] ?? $pin['listed_variant_id'];
            if ($product !== null && $variant !== null) {
                $this->reconciler->markVerified($pin['account_key'], $product, $variant, (int) $run->stock_master_id, $pin['shop_id']);
            }
            $this->attempts($run)->where('account_key', $run->phase)->update(['outcome' => $outcome, 'updated_at' => now()]);
            $state['results'][$run->phase] = $outcome;
            unset($state['message']);
            foreach ($state['plan']['order'] as $account) {
                if (! isset($state['results'][$account])) return $this->save($run, $state, 'running', $account);
            }
            $this->release($run);
            return $this->save($run, $state, 'completed', 'complete');
        });
    }

    private function block(object $run, array $state, string $message, bool $rejected = false): array
    {
        return DB::transaction(function () use ($run, $state, $message, $rejected): array {
            if ($rejected) {
                $this->attempts($run)->where('account_key', $run->phase)->update(['outcome' => 'rejected', 'updated_at' => now()]);
            }
            if (isset($state['plan']['pins'][$run->phase])) $state['results'][$run->phase] = $rejected ? 'rejected' : 'blocked';
            $state['message'] = $message;
            $this->release($run);
            return $this->save($run, $state, 'blocked', $run->phase);
        });
    }

    private function wait(object $run, array $state, string $message, bool $attempted = true): array
    {
        $state['message'] = $message;
        return $this->save($run, $state, $attempted ? 'reconciliation_required' : 'running', $run->phase);
    }

    private function save(object $run, array $state, string $status, string $phase): array
    {
        // A new preview replaces the plan but must retain the suspended draft.
        $state += array_intersect_key($this->state($run), array_flip(['resume_manual_id', 'intent', 'confirmed_at']));
        $this->runs()->where('id', $run->id)->update([
            'state' => json_encode($state, JSON_THROW_ON_ERROR), 'status' => $status, 'phase' => $phase, 'updated_at' => now(),
        ]);
        return $this->stored($run->id);
    }

    private function release(object $run): void
    {
        DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)
            ->where('delete_run_id', $run->id)->update([
                'delete_run_id' => null, 'run_id' => $this->state($run)['resume_manual_id'] ?? null,
            ]);
    }

    private function serialized(string $id, callable $operation, ?callable $fallback = null): array
    {
        $claim = Cache::lock('mobile-variant-deletion:'.$id, 900);
        if (! $claim->get()) {
            if ($fallback !== null) return $fallback();
            abort(409, 'Langkah penghapusan masih berjalan.');
        }
        try {
            return $operation($this->runs()->where('id', $id)->firstOrFail());
        } finally {
            $claim->release();
        }
    }

    private function replay(object $run, string $product, string $variant): array
    {
        abort_unless($run->source_product_id === $product && $run->source_variant_id === $variant, 409, 'Kunci permintaan sudah digunakan.');
        return $this->present($run);
    }

    public function queue(): array
    {
        $recent = $this->runs()->whereNotNull('queued_at')->orderByDesc('queued_at')->limit(30)->select('id');
        $runs = $this->runs()->whereNotNull('queued_at')
            ->where(fn ($q) => $q->whereNotIn('status', self::TERMINAL)
                ->orWhereIn('id', DB::query()->fromSub($recent, 'recent')))
            ->orderByDesc('queued_at')->get();
        $attempts = DB::table('mobile_variant_deletion_attempts')->whereIn('run_id', $runs->pluck('id'))->get()->groupBy('run_id');
        return $runs->map(function ($run) use ($attempts) {
            $view = $this->present($run, $attempts->get($run->id, collect())->keyBy('account_key'));
            if ($run->status === 'draft' && !$run->checked_at) $view['status'] = 'queued';
            return $view + [
                'operation' => 'delete', 'run_id' => $run->id, 'required_fields' => [],
                'queue_notice' => match ($run->status) {
                    'cancelled' => 'Penghapusan dibatalkan sebelum dikirim.',
                    'blocked' => $view['message'] ?? 'Penghapusan terhenti. Periksa data varian.',
                    'completed' => 'Varian sudah tidak ada di ketiga toko. Stock Master tetap tersimpan.',
                    default => $run->queue_notice ?? match ($run->status) {
                    'draft' => $run->checked_at ? 'Server memeriksa katalog tiga toko. Jika terputus, pemeriksaan akan diulang.' : 'Menunggu pemeriksaan katalog oleh server.',
                    'running' => 'Menghapus dan memverifikasi varian di setiap toko.',
                    'reconciliation_required' => $view['message'] === 'Model terhapus. Opsi variasi Shopee belum terverifikasi.'
                        ? $view['message'] : 'Server akan memeriksa hasil marketplace tanpa mengirim ulang penghapusan.',
                    default => null,
                    },
                },
            ];
        })->all();
    }

    private function present(object $run, ?\Illuminate\Support\Collection $attempts = null): array
    {
        $state = $this->state($run);
        $plan = $state['plan'] ?? $state['intent'] ?? [];
        $attempts ??= $this->attempts($run)->get()->keyBy('account_key');
        $accounts = [];
        foreach ([self::GITA, self::TIKTOK, self::AGNI] as $account) {
            $pin = $plan['pins'][$account] ?? [];
            $attempt = $attempts->get($account);
            $accounts[$account] = [
                'account_key' => $account, 'product_id' => $pin['product_id'] ?? null, 'variant_id' => $pin['variant_id'] ?? null,
                'status' => $state['results'][$account] ?? ($attempt ? 'uncertain' : ($pin['status'] ?? 'waiting')),
                'attempted_at' => $attempt?->attempted_at,
            ];
        }
        return [
            'id' => $run->id, 'source_product_id' => $run->source_product_id, 'source_variant_id' => $run->source_variant_id,
            'queued_by_server' => $run->queued_at !== null, 'queued_at' => $run->queued_at,
            'status' => $run->status, 'phase' => $run->phase, 'revision' => $plan['revision'] ?? null,
            'seller_sku' => $plan['seller_sku'] ?? null, 'variant_name' => $plan['variant_name'] ?? null,
            'stock_qty' => $plan['stock_qty'] ?? null, 'accounts' => $accounts, 'message' => $state['message'] ?? null,
            'can_prepare' => in_array($run->status, ['draft', 'ready'], true), 'can_confirm' => $run->status === 'ready',
            'can_step' => in_array($run->status, ['running', 'reconciliation_required'], true),
            'can_cancel' => ! in_array($run->status, self::TERMINAL, true) && $attempts->isEmpty(),
        ];
    }

    private function state(object $run): array
    {
        return json_decode($run->state, true, flags: JSON_THROW_ON_ERROR);
    }

    private function runs(): Builder
    {
        return DB::table('mobile_variant_deletion_runs');
    }

    private function attempts(object $run): Builder
    {
        return DB::table('mobile_variant_deletion_attempts')->where('run_id', $run->id);
    }
}
