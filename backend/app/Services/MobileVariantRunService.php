<?php

namespace App\Services;

use DomainException;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class MobileVariantRunService
{
    public const ACCOUNT_KEYS = ['shopee-agnishopbjm', 'shopee-gitacollectionbjm', 'tiktok-agnishopbjm'];

    private const AGNI_IMAGE_UNCONFIRMED = 'Hasil unggah gambar varian Agni belum terkonfirmasi. Periksa status unggahan sebelum melanjutkan.';

    private const AGNI_STOCK_CHANGED = 'Jumlah stok Stock Master berubah. Periksa kembali stok varian.';

    public function __construct(private MobileVariantInput $input, private MobileVariantImages $images) {}

    public function start(array $input): array
    {
        $input = $this->input->normalize($input);
        $requestKey = $input['request_key'];
        $productId = $input['source_product_id'];
        $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));

        if ($existing = $this->findRequest($requestKey)) {
            return $this->replay($existing, $hash);
        }

        try {
            return DB::transaction(function () use ($input, $requestKey, $productId, $hash): array {
                DB::table('mobile_variant_guards')->insertOrIgnore(['source_product_id' => $productId]);
                $guard = DB::table('mobile_variant_guards')->where('source_product_id', $productId);
                $lockedGuard = $guard->lockForUpdate()->first();

                if ($existing = $this->findRequest($requestKey)) {
                    return $this->replay($existing, $hash);
                }

                abort_if($lockedGuard->run_id !== null, 409, 'Produk ini masih memiliki proses varian aktif.');

                $this->images->validateForDraft($input['images'] ?? [], $requestKey);
                $runId = (string) Str::uuid();
                $timestamp = now();
                $row = [
                    'id' => $runId,
                    'request_key' => $requestKey,
                    'request_hash' => $hash,
                    'source_product_id' => $productId,
                    'source_variant_id' => $input['source_variant_id'] ?? null,
                    'operation' => $input['operation'],
                    'status' => 'draft',
                    'phase' => 'prepare',
                    'state' => json_encode(['input' => $input, 'account_keys' => self::ACCOUNT_KEYS], JSON_THROW_ON_ERROR),
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
                DB::table('mobile_variant_runs')->insert($row);
                $guard->update(['run_id' => $runId]);

                return $this->snapshot((object) $row);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            // The same request key may race across two different product guards.
            if ($existing = $this->findRequest($requestKey)) {
                return $this->replay($existing, $hash);
            }
            throw $exception;
        }
    }

    public function show(string $runId): array
    {
        abort_unless(Str::isUuid($runId), 404);
        $run = DB::table('mobile_variant_runs')->where('id', strtolower($runId))->first();
        abort_if($run === null, 404, 'Proses varian tidak ditemukan.');

        return $this->snapshot($run);
    }

    public function source(string $productId): ?array
    {
        $run = DB::table('mobile_variant_guards as guards')
            ->join('mobile_variant_runs as runs', 'runs.id', '=', 'guards.run_id')
            ->where('guards.source_product_id', MobileVariantInput::canonicalDecimalId($productId))
            ->first('runs.*');

        return $run === null ? null : $this->snapshot($run);
    }

    public function step(string $runId): array
    {
        $current = $this->show($runId);
        $runId = $current['run_id'];
        if (! in_array($current['phase'], ['prepare', 'stock_recording', 'agni_submitting', 'agni_planning', 'agni_mutating'], true)) {
            return $current;
        }
        $claim = Cache::lock('mobile-variant-step:'.$runId, 900);
        if (! $claim->get()) {
            return $this->show($runId);
        }
        $lease = app(MarketplaceStockMirrorLease::class);
        try {
            try {
                $lease->acquire();
            } catch (MarketplaceOperationBusy) {
                return $this->show($runId);
            }
            try {
                $run = DB::table('mobile_variant_runs')->where('id', $runId)->firstOrFail();
                if ($run->phase !== $current['phase']) {
                    return $this->snapshot($run);
                }
                $state = json_decode($run->state, true, flags: JSON_THROW_ON_ERROR);
                if ($run->phase === 'agni_mutating') {
                    return $this->advanceAgniMutation($run, $state, $lease, $claim);
                }
                if (in_array($run->phase, ['agni_submitting', 'agni_planning'], true)) {
                    return $this->advanceAgniPlan($run, $state, $lease, $claim);
                }
                if ($run->phase === 'prepare') {
                    $state['plan'] = $this->preparePlan($state['input']);
                }
                $lease->renew();

                return DB::transaction(function () use ($run, $state, $claim) {
                    $query = DB::table('mobile_variant_runs')->where('id', $run->id);
                    $locked = $query->lockForUpdate()->firstOrFail();
                    if ($locked->phase !== $run->phase || ! $claim->isOwnedByCurrentProcess()) {
                        return $this->snapshot($locked);
                    }
                    $stocks = app(MobileVariantStockMaster::class);
                    $plan = $state['plan'];
                    $status = 'running';
                    try {
                        if ($run->phase === 'prepare') {
                            $stocks->assertReady($plan);
                            $state['source_pin'] = $plan['source'] + ['variant' => $plan['source_variant']];
                            $state['source_fingerprint'] = hash('sha256', json_encode($state['source_pin'], JSON_THROW_ON_ERROR));
                            $phase = 'stock_recording';
                        } else {
                            $stockId = $stocks->recordInitialStock($run->id, $plan);
                            $state['agni_stock_qty'] = $this->lockedStockQuantity($stockId);
                            $phase = 'agni_submitting';
                        }
                    } catch (HttpExceptionInterface $e) {
                        if ($e->getStatusCode() !== 409) {
                            throw $e;
                        }
                        $status = $phase = 'blocked';
                        $state['message'] = $e->getMessage();
                        DB::table('mobile_variant_guards')->where('run_id', $run->id)->update(['run_id' => null]);
                    }
                    $query->update(['phase' => $phase, 'status' => $status,
                        'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

                    return $this->show($run->id);
                }, 3);
            } finally {
                $lease->release();
            }
        } finally {
            $claim->release();
        }
    }

    private function advanceAgniMutation(stdClass $run, array $state, MarketplaceStockMirrorLease $lease, Lock $claim): array
    {
        $cursor = $state['agni_cursor'];
        $kind = $state['agni_kinds'][$cursor] ?? null;
        if (DB::transactionLevel() > 0 || ! $claim->isOwnedByCurrentProcess()) {
            return $this->snapshot($run);
        }
        if ($cursor === count($state['agni_kinds'])) {
            return $this->verifyAndLinkAgni($run, $state, $lease, $claim);
        }
        if ($kind === null) {
            return $this->snapshot($run);
        }

        $account = self::ACCOUNT_KEYS[0];
        $plan = $state['agni_plan'];
        $gateway = app(MobileVariantShopeeGateway::class);
        $attempts = app(MobileVariantAttemptService::class);
        $sequence = 1;
        $verify = fn () => $gateway->verifyMutation($account, $plan, $kind);
        $exists = DB::table('mobile_variant_attempts')->where([
            'run_id' => $run->id, 'account_key' => $account, 'mutation_kind' => $kind, 'sequence' => $sequence,
        ])->exists();
        $coordinationLost = false;
        $result = $exists
            ? $attempts->reconcile($run->id, $account, $kind, $sequence, $verify)
            : $attempts->dispatch($run->id, $account, $kind, $sequence,
                function () use ($gateway, $account, $plan, $kind, $lease, $claim, $run, &$coordinationLost) {
                    $send = $gateway->prepareSubmission($account, [...$plan, 'kind' => $kind]);
                    try {
                        $lease->renew();
                        abort_unless($claim->isOwnedByCurrentProcess(), 409);
                    } catch (\Throwable $exception) {
                        $coordinationLost = true;
                        throw $exception;
                    }
                    if (in_array($kind, ['add_model', 'update_stock'], true)) {
                        DB::transaction(fn () => $this->assertStockUnchanged(
                            $this->lockedStockQuantity((int) $run->stock_master_id),
                            $plan['stock'],
                        ));
                    }

                    return $send;
                }, $verify);

        if ($result['outcome'] === 'submitted_unverified' || ($result['outcome'] === 'not_sent' && $coordinationLost)) {
            return $this->show($run->id);
        }
        $lease->renew();

        return DB::transaction(function () use ($run, $cursor, $claim, $account, $result) {
            $query = DB::table('mobile_variant_runs')->where('id', $run->id);
            $locked = $query->lockForUpdate()->firstOrFail();
            $state = json_decode($locked->state, true, flags: JSON_THROW_ON_ERROR);
            if ($locked->phase !== $run->phase || $state['agni_cursor'] !== $cursor
                || ! $claim->isOwnedByCurrentProcess()) {
                return $this->snapshot($locked);
            }

            $updates = ['updated_at' => now()];
            if ($result['outcome'] === 'verified') {
                $state['agni_cursor']++;
                if (isset($result['result']['variant_id'])) {
                    $state['agni_verified_variant_id'] = $result['result']['variant_id'];
                }
            } else {
                $message = match (true) {
                    $result['outcome'] === 'rejected' => 'Shopee menolak perubahan varian Agni.',
                    ($result['result']['reason'] ?? null) === self::AGNI_STOCK_CHANGED => self::AGNI_STOCK_CHANGED,
                    default => 'Perubahan varian Agni tidak dapat dikirim. Periksa kembali produk dan varian.',
                };
                $state['message'] = $message;
                $state['plan']['accounts'][$account]['status'] = 'blocked';
                $state['plan']['accounts'][$account]['reason'] = $message;
                $updates += ['phase' => 'blocked', 'status' => 'blocked'];
                DB::table('mobile_variant_guards')->where('run_id', $run->id)->update(['run_id' => null]);
            }

            $query->update($updates + ['state' => json_encode($state, JSON_THROW_ON_ERROR)]);

            return $this->show($run->id);
        }, 3);
    }

    private function verifyAndLinkAgni(stdClass $run, array $state, MarketplaceStockMirrorLease $lease, Lock $claim): array
    {
        $account = self::ACCOUNT_KEYS[0];
        $plan = $state['agni_plan'];
        $source = $state['plan']['source'] ?? [];
        $pin = $source + ['variant' => $state['plan']['source_variant'] ?? null];
        $variantId = $state['agni_verified_variant_id'] ?? $plan['variant_id'];
        if ($pin !== ($state['source_pin'] ?? null)
            || hash('sha256', json_encode($pin, JSON_THROW_ON_ERROR)) !== ($state['source_fingerprint'] ?? null)
            || hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)) !== ($state['agni_fingerprint'] ?? null)
            || $state['agni_kinds'] !== array_keys($plan['mutations'])
            || $plan['shop_id'] !== $source['shop_id'] || $plan['product_id'] !== $source['product_id']
            || $plan['variant_id'] !== $source['variant_id'] || $variantId === null) {
            return $this->snapshot($run);
        }

        try {
            $verified = app(MobileVariantShopeeGateway::class)->verify($account, $plan);
        } catch (DomainException|\RuntimeException|HttpClientException $e) {
            if ($e instanceof QueryException) {
                throw $e;
            }

            return $this->show($run->id);
        }
        if (($verified['verified'] ?? false) !== true || $verified['variant_id'] !== $variantId) {
            return $this->show($run->id);
        }
        $lease->renew();

        try {
            return DB::transaction(function () use ($run, $state, $claim, $account, $plan, $verified) {
                $query = DB::table('mobile_variant_runs')->where('id', $run->id);
                $locked = $query->lockForUpdate()->firstOrFail();
                if ($locked->phase !== $run->phase || $locked->state !== $run->state
                    || $locked->stock_master_id !== $run->stock_master_id || ! $claim->isOwnedByCurrentProcess()) {
                    return $this->snapshot($locked);
                }

                $this->assertStockUnchanged($this->lockedStockQuantity((int) $locked->stock_master_id), $plan['stock']);
                app(MobileVariantStockMaster::class)->linkVerifiedAgni($run->id, $state['plan'], $verified);
                $source = array_replace($state['plan']['source'], [
                    'status' => 'verified', 'product_id' => $verified['product_id'],
                    'variant_id' => $verified['variant_id'], 'seller_sku' => $verified['seller_sku'],
                ]);
                $state['plan']['source'] = $state['plan']['accounts'][$account] = $source;
                $state['agni_verified_variant_id'] = $verified['variant_id'];
                $query->update([
                    'phase' => 'gita_preparing', 'state' => json_encode($state, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);

                return $this->show($run->id);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return $this->show($run->id);
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }

            return $this->show($run->id);
        }
    }

    private function advanceAgniPlan(stdClass $run, array $state, MarketplaceStockMirrorLease $lease, Lock $claim): array
    {
        $draft = $state['input'];
        $assetId = $draft['images']['agni'] ?? null;
        $isUploadStep = $run->phase === 'agni_submitting' && $assetId !== null;
        $message = null;
        $next = [];
        try {
            abort_if($isUploadStep && isset($state['agni_image_attempted_at']), 409, self::AGNI_IMAGE_UNCONFIRMED);
            $quantity = DB::transaction(fn () => $this->lockedStockQuantity((int) $run->stock_master_id));
            $state['agni_stock_qty'] ??= $draft['initial_stock'] ?? $quantity;
            $this->assertStockUnchanged($quantity, $state['agni_stock_qty']);

            $gateway = app(MobileVariantShopeeGateway::class);
            if ($isUploadStep) {
                try {
                    $bytes = $this->images->readForUpload($assetId, $run->request_key);
                } catch (HttpExceptionInterface $e) {
                    if ($e->getStatusCode() !== 404) {
                        throw $e;
                    }
                    abort(409, 'Gambar varian Agni tidak tersedia. Pilih kembali gambar varian.');
                }
                $state['agni_image_attempted_at'] = now()->toISOString();
                if (! $this->claimAgniImageUpload($run, $state, $claim) || ! $claim->isOwnedByCurrentProcess()) {
                    return $this->show($run->id);
                }
                $next['agni_image_id'] = $gateway->upload(self::ACCOUNT_KEYS[0], ['bytes' => $bytes]);
            } else {
                $identity = $this->revalidateAgniSource($gateway, $run, $state);
                $plan = $gateway->prepare(self::ACCOUNT_KEYS[0], $draft + [
                    'stock' => $quantity, 'image_id' => $state['agni_image_id'] ?? null,
                ], $identity);
                $next = [
                    'agni_plan' => $plan, 'agni_kinds' => array_keys($plan['mutations']), 'agni_cursor' => 0,
                    'agni_fingerprint' => hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)),
                ];
            }
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }
            $message = $e->getMessage();
        } catch (DomainException|\RuntimeException|HttpClientException $e) {
            if ($e instanceof QueryException) {
                throw $e;
            }
            $message = $isUploadStep
                ? self::AGNI_IMAGE_UNCONFIRMED
                : 'Data varian Agni tidak dapat dipastikan. Periksa kembali produk dan varian.';
        }

        $lease->renew();

        return DB::transaction(function () use ($run, $state, $claim, $next, $isUploadStep, $message) {
            $query = DB::table('mobile_variant_runs')->where('id', $run->id);
            $locked = $query->lockForUpdate()->firstOrFail();
            if ($locked->phase !== $run->phase || ! $claim->isOwnedByCurrentProcess()) {
                return $this->snapshot($locked);
            }
            if ($message === null && ! $isUploadStep) {
                try {
                    $this->assertStockUnchanged($this->lockedStockQuantity((int) $locked->stock_master_id), $state['agni_stock_qty']);
                } catch (HttpExceptionInterface $e) {
                    $message = $e->getMessage();
                }
            }
            if ($message === null) {
                $state = array_replace($state, $next);
                $phase = $isUploadStep ? 'agni_planning' : 'agni_mutating';
            } else {
                $phase = 'blocked';
                $state['message'] = $message;
                $state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['reason'] = $message;
                DB::table('mobile_variant_guards')->where('run_id', $run->id)->update(['run_id' => null]);
            }
            $query->update(['phase' => $phase, 'status' => $message === null ? 'running' : 'blocked',
                'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

            return $this->show($run->id);
        }, 3);
    }

    private function claimAgniImageUpload(stdClass $run, array $state, Lock $claim): bool
    {
        return DB::transaction(function () use ($run, $state, $claim) {
            $query = DB::table('mobile_variant_runs')->where('id', $run->id);
            $locked = $query->lockForUpdate()->firstOrFail();
            $current = json_decode($locked->state, true, flags: JSON_THROW_ON_ERROR);
            if ($locked->phase !== $run->phase || isset($current['agni_image_attempted_at'])
                || ! $claim->isOwnedByCurrentProcess()) {
                return false;
            }

            $query->update(['state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

            return true;
        }, 3);
    }

    private function revalidateAgniSource(MobileVariantShopeeGateway $gateway, stdClass $run, array $state): array
    {
        $key = self::ACCOUNT_KEYS[0];
        $draft = $state['input'];
        $budget = new MobileVariantScanBudget();
        $snapshot = $gateway->snapshot($key, $draft, $budget);
        $budget->check();
        $fresh = app(MobileVariantIdentity::class)->prepare($draft, [$key => $snapshot]);
        $variant = $draft['operation'] === 'edit'
            ? collect($snapshot['variants'])->firstWhere('id', $draft['source_variant_id'])
            : null;
        $pin = $fresh['source'] + ['variant' => $variant];
        abort_unless($pin === $state['source_pin']
            && ($draft['operation'] === 'add' || $fresh['stock_master_id'] === (int) $run->stock_master_id),
            409, 'Identitas sumber Agni berubah. Periksa kembali SKU dan pilihan variasi.');

        return $pin;
    }

    private function lockedStockQuantity(int $stockId): int
    {
        $quantity = DB::table('stock_master')->where('id', $stockId)->lockForUpdate()->value('stock_qty');
        abort_unless($quantity !== null && (int) $quantity >= 0, 409, 'Jumlah stok Stock Master tidak tersedia.');

        return (int) $quantity;
    }

    private function assertStockUnchanged(int $quantity, int $expected): void
    {
        abort_unless($quantity === $expected, 409, self::AGNI_STOCK_CHANGED);
    }

    private function preparePlan(array $draft): array
    {
        $snapshots = [];
        $expired = [];
        foreach (self::ACCOUNT_KEYS as $key) {
            $budget = new MobileVariantScanBudget();
            try {
                $snapshots[$key] = $key === self::ACCOUNT_KEYS[2]
                    ? app(MobileVariantTiktokGateway::class)->snapshot($draft, $budget)
                    : app(MobileVariantShopeeGateway::class)->snapshot($key, $draft, $budget);
                $budget->check();
            } catch (\DomainException|\RuntimeException|\Illuminate\Http\Client\HttpClientException $e) {
                if ($e instanceof \Illuminate\Database\QueryException) {
                    throw $e;
                }
                $snapshots[$key] = [];
                if ($budget->expired()) {
                    $expired[] = $key;
                }
            }
        }

        $plan = app(MobileVariantIdentity::class)->prepare($draft, $snapshots);
        foreach ($expired as $key) {
            $plan['accounts'][$key]['reason'] = MobileVariantScanBudget::EXHAUSTED;
        }
        $plan['source'] = $plan['accounts'][self::ACCOUNT_KEYS[0]];
        $plan['source_variant'] = $draft['operation'] === 'edit'
            ? collect($snapshots[self::ACCOUNT_KEYS[0]]['variants'] ?? [])
                ->first(fn (array $variant) => (string) $variant['id'] === $draft['source_variant_id'])
            : null;

        return $plan;
    }

    private function findRequest(string $requestKey): ?stdClass
    {
        return DB::table('mobile_variant_runs')->where('request_key', $requestKey)->first();
    }

    private function replay(stdClass $run, string $hash): array
    {
        abort_unless(hash_equals($run->request_hash, $hash), 409, 'Kunci permintaan dipakai untuk input berbeda.');

        return $this->snapshot($run);
    }

    private function snapshot(stdClass $run): array
    {
        $state = json_decode($run->state, true, flags: JSON_THROW_ON_ERROR);
        return [
            'run_id' => $run->id,
            'status' => $run->status,
            'phase' => $run->phase,
            'source_product_id' => $run->source_product_id,
            'source_variant_id' => $run->source_variant_id,
            'operation' => $run->operation,
            'stock_master_id' => isset($run->stock_master_id) ? (int) $run->stock_master_id : null,
            'required_fields' => [],
            'accounts' => $state['plan']['accounts'] ?? (object) [],
            'message' => $state['message'] ?? match ($run->phase) {
                'stock_recording' => 'Identitas varian telah diperiksa.',
                'agni_submitting' => isset($state['agni_image_attempted_at']) ? self::AGNI_IMAGE_UNCONFIRMED : 'Stok varian siap.',
                'agni_planning' => 'Gambar varian Agni telah diunggah.',
                'agni_mutating' => 'Rencana perubahan varian Agni siap.',
                'gita_preparing' => 'Varian Agni telah diverifikasi dan stok terhubung.',
                default => 'Draf varian tersimpan.',
            },
        ];
    }
}
