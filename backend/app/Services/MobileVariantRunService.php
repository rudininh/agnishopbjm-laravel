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
        if (! in_array($current['phase'], ['prepare', 'stock_recording', 'agni_submitting', 'agni_planning', 'agni_mutating',
            'gita_preparing', 'gita_planning', 'gita_mutating', 'tiktok_preparing', 'tiktok_planning', 'tiktok_mutating'], true)) {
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
                if (in_array($run->phase, ['gita_preparing', 'gita_planning', 'tiktok_preparing', 'tiktok_planning'], true)) {
                    return $this->prepareTarget($run, $state, $lease, $claim);
                }
                if ($run->phase === 'tiktok_mutating') {
                    return $this->advanceTiktokMutation($run, $state, $lease, $claim);
                }
                if (in_array($run->phase, ['agni_mutating', 'gita_mutating'], true)) {
                    return $this->advanceShopeeMutation($run, $state, $lease, $claim);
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

    private function prepareTarget(stdClass $run, array $state, MarketplaceStockMirrorLease $lease, Lock $claim): array
    {
        $tiktok = str_starts_with($run->phase, 'tiktok_');
        $channel = $tiktok ? 'tiktok' : 'gita';
        $label = $tiktok ? 'TikTok' : 'Gita';
        $agni = self::ACCOUNT_KEYS[0];
        $account = self::ACCOUNT_KEYS[$tiktok ? 2 : 1];
        $target = $state['plan']['accounts'][$account] ?? [];
        $source = $state['plan']['source'];
        $draft = $state['input'];
        $gateway = $tiktok ? app(MobileVariantTiktokGateway::class) : app(MobileVariantShopeeGateway::class);
        $finish = fn ($state, $status, $message) => $tiktok
            ? $this->finishTiktok($run, $state, $claim, $status, $message)
            : $this->finishGita($run, $state, $claim, $status, $message);
        $imageKey = $channel.'_image_id';
        $marker = $channel.'_image_attempted_at';
        $unknownImage = "Hasil unggah gambar {$label} belum terkonfirmasi.";
        if (isset($state[$marker]) && ! isset($state[$imageKey])) {
            $lease->renew();
            return $finish($state, 'submitted_unverified', $unknownImage);
        }
        try {
            $this->assertLinkedSource($run, $state);
            abort_if(($target['action'] ?? 'blocked') === 'blocked', 409, $target['reason'] ?? "Identitas {$label} tidak sesuai.");
            $budget = new MobileVariantScanBudget();
            if ($tiktok) {
                $draft['verified_source'] = ['shop_id' => $source['shop_id'], 'variant_id' => $source['variant_id']];
            }
            $snapshot = $tiktok ? $gateway->snapshot($draft, $budget) : $gateway->snapshot($account, $draft, $budget);
            $budget->check();
            // After Agni is linked, use its proven model to resolve the stock owner even for an original add.
            $identityDraft = array_replace($draft, ['operation' => 'edit', 'source_variant_id' => $source['variant_id']]);
            $identity = app(MobileVariantIdentity::class)->prepare($identityDraft, [
                $agni => ['variants' => [['id' => $source['variant_id'], 'seller_sku' => $state['source_pin']['variant']['seller_sku'] ?? $draft['seller_sku']]]],
                $account => $snapshot,
            ])['accounts'][$account];
            foreach (['action', 'shop_id', 'product_id', 'variant_id'] as $field) {
                abort_unless($identity[$field] === $target[$field], 409, "Identitas produk atau varian {$label} berubah.");
            }
            if ($identity['action'] === 'skip') {
                $lease->renew();
                return $finish($state, 'skipped', $identity['reason']);
            }
            $quantity = DB::transaction(fn () => $this->lockedStockQuantity((int) $run->stock_master_id));
            $asset = $draft['images'][$channel] ?? null;
            if ($asset !== null && ! isset($state[$imageKey])) {
                $bytes = $this->images->readForUpload($asset, $run->request_key);
                $upload = $tiktok
                    ? $gateway->prepareUpload(['bytes' => $bytes, 'shop_id' => $identity['shop_id']])
                    : fn () => $gateway->upload($account, ['bytes' => $bytes]);
                $state[$marker] = now()->toISOString();
                $lease->renew();
                if (DB::transactionLevel() > 0 || ! $this->claimImageUpload($run, $state, $claim, $channel) || ! $claim->isOwnedByCurrentProcess()) {
                    return $this->show($run->id);
                }
                try {
                    $state[$imageKey] = $upload();
                } catch (StockHubTiktokProductRejected) {
                    $lease->renew();
                    return $finish($state, 'blocked', 'TikTok menolak gambar varian.');
                } catch (DomainException|\RuntimeException|HttpClientException $e) {
                    if ($e instanceof QueryException) {
                        throw $e;
                    }
                    $lease->renew();
                    return $finish($state, 'submitted_unverified', $unknownImage);
                }
                $phase = $channel.'_planning';
            } else {
                $draft += ['stock' => $quantity, 'image_id' => $state[$imageKey] ?? null];
                $plan = $tiktok ? $gateway->prepare($draft, $identity) : $gateway->prepare($account, $draft, $identity);
                if ($tiktok) {
                    $plan += ['verified_source' => $draft['verified_source'], 'variation_values' => $draft['variation_values'], 'stock' => $quantity];
                } else {
                    $state['gita_kinds'] = array_keys($plan['mutations']);
                    $state['gita_cursor'] = 0;
                }
                $state[$channel.'_plan'] = $plan;
                $state[$channel.'_fingerprint'] = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
                $phase = $channel.'_mutating';
            }
        } catch (DomainException|\RuntimeException|HttpClientException $e) {
            if ($e instanceof QueryException || $e instanceof MarketplaceOperationBusy) {
                throw $e;
            }
            $lease->renew();
            return $finish($state, 'blocked', "Data atau gambar varian {$label} tidak dapat dipastikan.");
        }
        $lease->renew();
        return $this->saveTarget($run, $state, $claim, $phase);
    }

    private function assertLinkedSource(stdClass $run, array $state): void
    {
        $source = $state['plan']['source'];
        $pin = $state['source_pin'];
        abort_unless(($source['status'] ?? null) === 'verified' && $source['product_id'] === $state['input']['source_product_id']
            && $pin['product_id'] === $source['product_id'] && $pin['shop_id'] === $source['shop_id']
            && ($pin['variant_id'] === null || $pin['variant_id'] === $source['variant_id'])
            && hash('sha256', json_encode($pin, JSON_THROW_ON_ERROR)) === $state['source_fingerprint']
            && DB::table('marketplace_listings')->where(['stock_master_id' => $run->stock_master_id,
                'account_key' => self::ACCOUNT_KEYS[0], 'remote_product_id' => $source['product_id'], 'remote_variant_id' => $source['variant_id'],
                'seller_sku' => $state['input']['seller_sku'], 'is_active' => true])->exists(), 409, 'Relasi sumber Agni berubah.');
    }

    private function saveTarget(stdClass $run, array $state, Lock $claim, string $phase): array
    {
        return DB::transaction(function () use ($run, $state, $claim, $phase) {
            $query = DB::table('mobile_variant_runs')->where('id', $run->id);
            $locked = $query->lockForUpdate()->firstOrFail();
            if ($locked->phase === $run->phase && $claim->isOwnedByCurrentProcess()) {
                $query->update(['phase' => $phase, 'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            }
            return $this->show($run->id);
        }, 3);
    }

    private function finishGita(stdClass $run, array $state, Lock $claim, string $status, string $message): array
    {
        $account = self::ACCOUNT_KEYS[1];
        $state['plan']['accounts'][$account] = array_replace($state['plan']['accounts'][$account] ?? ['action' => 'blocked'],
            ['status' => $status, 'message' => $message]);
        return $this->saveTarget($run, $state, $claim, 'tiktok_preparing');
    }

    private function advanceTiktokMutation(stdClass $run, array $state, MarketplaceStockMirrorLease $lease, Lock $claim): array
    {
        $account = self::ACCOUNT_KEYS[2];
        $plan = $state['tiktok_plan'];
        if (DB::transactionLevel() > 0 || ! $claim->isOwnedByCurrentProcess()
            || $state['tiktok_fingerprint'] !== hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR))) {
            return $this->snapshot($run);
        }
        $gateway = app(MobileVariantTiktokGateway::class);
        $attempts = app(MobileVariantAttemptService::class);
        $verify = fn () => $gateway->verify($plan);
        $previous = DB::table('mobile_variant_attempts')->where(['run_id' => $run->id, 'account_key' => $account,
            'mutation_kind' => 'partial_edit', 'sequence' => 1])->first();
        $coordinationLost = false;
        if ($previous !== null) {
            $result = $attempts->reconcile($run->id, $account, 'partial_edit', 1, $verify);
            // A worker can stop after durable proof but before linking. Confirm that proof is still current.
            if ($previous->outcome === 'verified') {
                $fresh = $verify();
                if (($fresh['status'] ?? null) !== 'verified' || $fresh['variant_id'] !== ($result['result']['variant_id'] ?? null)) {
                    $result = ['outcome' => 'submitted_unverified', 'result' => []];
                }
            }
        } else {
            $result = $attempts->dispatch($run->id, $account, 'partial_edit', 1,
                function () use ($run, $state, $plan, $gateway, $lease, $claim, &$coordinationLost) {
                    $send = $gateway->prepareSubmission($plan);
                    try {
                        $lease->renew();
                        abort_unless($claim->isOwnedByCurrentProcess(), 409);
                    } catch (\Throwable $exception) {
                        $coordinationLost = true;
                        throw $exception;
                    }
                    DB::transaction(function () use ($run, $state, $plan) {
                        $this->assertLinkedSource($run, $state);
                        $this->assertStockUnchanged($this->lockedStockQuantity((int) $run->stock_master_id), $plan['stock']);
                        $this->targetListing($run, self::ACCOUNT_KEYS[2], $plan);
                    });
                    return $send;
                }, $verify);
        }
        if ($coordinationLost) {
            return $this->show($run->id);
        }
        $lease->renew();
        $proof = $result['result'];
        if ($result['outcome'] === 'submitted_unverified') {
            $pending = ($proof['status'] ?? null) === 'under_review';
            return $this->finishTiktok($run, $state, $claim, $pending ? 'under_review' : 'submitted_unverified',
                $pending ? 'Perubahan varian sedang ditinjau TikTok.' : 'Menunggu verifikasi perubahan varian TikTok.', $run->phase);
        }
        if ($result['outcome'] !== 'verified') {
            return $this->finishTiktok($run, $state, $claim, 'blocked', 'Perubahan varian TikTok tidak dapat diterapkan.');
        }
        $variant = $proof['variant_id'] ?? null;
        if (($proof['product_id'] ?? null) !== $plan['product_id'] || ! is_string($variant) || ! ctype_digit($variant)
            || ($plan['variant_id'] !== null && $plan['variant_id'] !== $variant)) {
            return $this->finishTiktok($run, $state, $claim, 'submitted_unverified', 'Identitas varian TikTok belum terkonfirmasi.', $run->phase);
        }
        try {
            return DB::transaction(function () use ($run, $state, $claim, $account, $plan, $variant) {
                $locked = DB::table('mobile_variant_runs')->where('id', $run->id)->lockForUpdate()->firstOrFail();
                if ($locked->phase !== $run->phase || $locked->state !== $run->state || ! $claim->isOwnedByCurrentProcess()) {
                    return $this->snapshot($locked);
                }
                $this->assertLinkedSource($locked, $state);
                $this->assertStockUnchanged($this->lockedStockQuantity((int) $locked->stock_master_id), $plan['stock']);
                $this->linkTarget($locked, $account, $plan, $variant, 'tiktok');
                $state['plan']['accounts'][$account]['variant_id'] = $variant;
                return $this->finishTiktok($run, $state, $claim, 'verified', 'Varian TikTok telah diverifikasi.');
            }, 3);
        } catch (UniqueConstraintViolationException|HttpExceptionInterface $e) {
            return $this->finishTiktok($run, $state, $claim, 'blocked', 'Relasi atau stok varian TikTok berubah.');
        }
    }

    private function finishTiktok(stdClass $run, array $state, Lock $claim, string $status, string $message, ?string $retryPhase = null): array
    {
        return DB::transaction(function () use ($run, $state, $claim, $status, $message, $retryPhase) {
            $query = DB::table('mobile_variant_runs')->where('id', $run->id);
            $locked = $query->lockForUpdate()->firstOrFail();
            if ($locked->phase !== $run->phase || ! $claim->isOwnedByCurrentProcess()) {
                return $this->snapshot($locked);
            }
            $accounts = &$state['plan']['accounts'];
            $accounts[self::ACCOUNT_KEYS[2]]['status'] = $status;
            $accounts[self::ACCOUNT_KEYS[2]]['message'] = $message;
            $terminal = true;
            foreach (self::ACCOUNT_KEYS as $account) {
                $terminal = $terminal && in_array($accounts[$account]['status'] ?? null, ['verified', 'skipped', 'blocked'], true);
            }
            $uncertain = DB::table('mobile_variant_attempts')->where('run_id', $run->id)
                ->where(fn ($q) => $q->whereNull('outcome')->orWhereNotIn('outcome', ['verified', 'rejected']))->exists();
            if ($terminal && ! $uncertain) {
                DB::table('mobile_variant_guards')->where('run_id', $run->id)->update(['run_id' => null]);
                $phase = 'completed';
                $runStatus = in_array('blocked', array_column($accounts, 'status'), true) ? 'partial' : 'completed';
            } else {
                $phase = $retryPhase ?? 'awaiting_reconciliation';
                $runStatus = $status === 'under_review' ? 'under_review' : 'submitted_unverified';
            }
            $query->update(['phase' => $phase, 'status' => $runStatus,
                'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            return $this->show($run->id);
        }, 3);
    }

    private function targetListing(stdClass $run, string $account, array $plan): ?stdClass
    {
        $existing = DB::table('marketplace_listings')->where(['stock_master_id' => $run->stock_master_id,
            'account_key' => $account])->lockForUpdate()->first();
        if ($plan['variant_id'] === null) {
            abort_if($existing !== null, 409);
        } else {
            abort_unless($existing && $existing->is_active && (string) $existing->remote_product_id === $plan['product_id']
                && (string) $existing->remote_variant_id === $plan['variant_id'], 409);
        }
        return $existing;
    }

    private function linkTarget(stdClass $run, string $account, array $plan, string $variant, string $channel): void
    {
        $existing = $this->targetListing($run, $account, $plan);
        if ($existing) {
            abort_unless((string) $existing->remote_variant_id === $variant, 409);
            DB::table('marketplace_listings')->where('id', $existing->id)->update(['seller_sku' => $plan['seller_sku'], 'updated_at' => now()]);
        } else {
            DB::table('marketplace_listings')->insert(['stock_master_id' => $run->stock_master_id, 'account_key' => $account,
                'remote_product_id' => $plan['product_id'], 'remote_variant_id' => $variant, 'channel' => $channel,
                'remote_identity_hash' => hash('sha256', json_encode([$channel, $plan['product_id'], $variant], JSON_THROW_ON_ERROR)),
                'seller_sku' => $plan['seller_sku'], 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function verifyAndLinkGita(stdClass $run, array $state, MarketplaceStockMirrorLease $lease, Lock $claim): array
    {
        $account = self::ACCOUNT_KEYS[1];
        $plan = $state['gita_plan'];
        $variant = $state['gita_verified_variant_id'] ?? $plan['variant_id'];
        if ($variant === null || $state['gita_fingerprint'] !== hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR))) {
            return $this->snapshot($run);
        }
        try {
            $verified = app(MobileVariantShopeeGateway::class)->verify($account, $plan);
        } catch (MobileVariantIncompleteRead) {
            return $this->snapshot($run);
        } catch (DomainException) {
            $lease->renew();
            return $this->finishGita($run, $state, $claim, 'blocked', 'Identitas atau kontrak varian Gita tidak sesuai.');
        } catch (\RuntimeException|HttpClientException $e) {
            if ($e instanceof QueryException) {
                throw $e;
            }
            return $this->snapshot($run);
        }
        if (($verified['verified'] ?? false) !== true || $verified['product_id'] !== $plan['product_id']
            || $verified['variant_id'] !== $variant || $verified['seller_sku'] !== $plan['seller_sku']) {
            return $this->snapshot($run);
        }
        $lease->renew();
        try {
            return DB::transaction(function () use ($run, $state, $claim, $account, $plan, $variant) {
                $locked = DB::table('mobile_variant_runs')->where('id', $run->id)->lockForUpdate()->firstOrFail();
                if ($locked->phase !== $run->phase || $locked->state !== $run->state || ! $claim->isOwnedByCurrentProcess()) {
                    return $this->snapshot($locked);
                }
                $this->assertStockUnchanged($this->lockedStockQuantity((int) $locked->stock_master_id), $plan['stock']);
                $this->linkTarget($locked, $account, $plan, $variant, 'shopee');
                $state['plan']['accounts'][$account]['variant_id'] = $variant;
                return $this->finishGita($run, $state, $claim, 'verified', 'Varian Gita telah diverifikasi.');
            }, 3);
        } catch (UniqueConstraintViolationException|HttpExceptionInterface $e) {
            return $this->finishGita($run, $state, $claim, 'blocked', 'Relasi atau stok varian Gita berubah.');
        }
    }

    private function advanceShopeeMutation(stdClass $run, array $state, MarketplaceStockMirrorLease $lease, Lock $claim): array
    {
        $gita = $run->phase === 'gita_mutating';
        $channel = $gita ? 'gita' : 'agni';
        $cursor = $state[$channel.'_cursor'];
        $kind = $state[$channel.'_kinds'][$cursor] ?? null;
        if (DB::transactionLevel() > 0 || ! $claim->isOwnedByCurrentProcess()) {
            return $this->snapshot($run);
        }
        if ($cursor === count($state[$channel.'_kinds'])) {
            return $gita ? $this->verifyAndLinkGita($run, $state, $lease, $claim) : $this->verifyAndLinkAgni($run, $state, $lease, $claim);
        }
        if ($kind === null) {
            return $this->snapshot($run);
        }

        $account = self::ACCOUNT_KEYS[$gita ? 1 : 0];
        $plan = $state[$channel.'_plan'];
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

        if ($gita && $result['outcome'] === 'submitted_unverified') {
            $state['plan']['accounts'][$account]['status'] = 'submitted_unverified';
            $state['plan']['accounts'][$account]['message'] = 'Menunggu verifikasi perubahan varian Gita.';
            $lease->renew();
            return $this->saveTarget($run, $state, $claim, $run->phase);
        }
        if ($result['outcome'] === 'submitted_unverified' || ($result['outcome'] === 'not_sent' && $coordinationLost)) {
            return $this->show($run->id);
        }
        $lease->renew();

        return DB::transaction(function () use ($run, $cursor, $claim, $account, $result, $gita, $channel) {
            $query = DB::table('mobile_variant_runs')->where('id', $run->id);
            $locked = $query->lockForUpdate()->firstOrFail();
            $state = json_decode($locked->state, true, flags: JSON_THROW_ON_ERROR);
            if ($locked->phase !== $run->phase || $state[$channel.'_cursor'] !== $cursor
                || ! $claim->isOwnedByCurrentProcess()) {
                return $this->snapshot($locked);
            }

            $updates = ['updated_at' => now()];
            if ($result['outcome'] === 'verified') {
                $state[$channel.'_cursor']++;
                if ($gita) {
                    $state['plan']['accounts'][$account]['status'] = 'running';
                    $state['plan']['accounts'][$account]['message'] = 'Perubahan varian Gita sedang diverifikasi.';
                }
                if (isset($result['result']['variant_id'])) {
                    $state[$channel.'_verified_variant_id'] = $result['result']['variant_id'];
                }
            } else {
                $message = match (true) {
                    $result['outcome'] === 'rejected' => 'Shopee menolak perubahan varian Agni.',
                    ($result['result']['reason'] ?? null) === self::AGNI_STOCK_CHANGED => self::AGNI_STOCK_CHANGED,
                    default => 'Perubahan varian Agni tidak dapat dikirim. Periksa kembali produk dan varian.',
                };
                if ($gita) {
                    return $this->finishGita($locked, $state, $claim, 'blocked', str_replace('Agni', 'Gita', $message));
                }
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
                if (! $this->claimImageUpload($run, $state, $claim) || ! $claim->isOwnedByCurrentProcess()) {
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

    private function claimImageUpload(stdClass $run, array $state, Lock $claim, string $channel = 'agni'): bool
    {
        return DB::transaction(function () use ($run, $state, $claim, $channel) {
            $query = DB::table('mobile_variant_runs')->where('id', $run->id);
            $locked = $query->lockForUpdate()->firstOrFail();
            $current = json_decode($locked->state, true, flags: JSON_THROW_ON_ERROR);
            if ($locked->phase !== $run->phase || isset($current[$channel.'_image_attempted_at'])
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
                'tiktok_preparing', 'tiktok_planning' => 'Data varian TikTok sedang diperiksa.',
                'tiktok_mutating', 'awaiting_reconciliation' => $state['plan']['accounts'][self::ACCOUNT_KEYS[2]]['message'] ?? 'Perubahan varian TikTok siap diverifikasi.',
                'completed' => 'Proses varian selesai. Periksa hasil setiap toko.',
                default => 'Draf varian tersimpan.',
            },
        ];
    }
}
