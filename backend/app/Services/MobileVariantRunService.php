<?php

namespace App\Services;

use DomainException;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class MobileVariantRunService
{
    public const ACCOUNT_KEYS = ['shopee-agnishopbjm', 'shopee-gitacollectionbjm', 'tiktok-agnishopbjm'];

    private const AGNI_IMAGE_UNCONFIRMED = 'Hasil unggah gambar varian Agni belum terkonfirmasi. Periksa status unggahan sebelum melanjutkan.';

    private const AGNI_STOCK_CHANGED = 'Jumlah stok Stock Master berubah. Periksa kembali stok varian.';

    public function __construct(private MobileVariantInput $input, private MobileVariantImages $images) {}

    public function start(array $input, bool $enqueue = false): array
    {
        $input = $this->input->normalize($input);
        $requestKey = $input['request_key'];
        $productId = $input['source_product_id'];
        $hash = hash('sha256', ($enqueue ? 'queue:' : '').json_encode($input, JSON_THROW_ON_ERROR));

        if ($existing = $this->findRequest($requestKey)) {
            return $this->replay($existing, $hash);
        }

        // Concurrent starts share admission. The durable source row serializes their request replay.
        $releaseAdmission = null;
        try {
            return DB::transaction(function () use ($input, $requestKey, $productId, $hash, $enqueue, &$releaseAdmission): array {
                $lockedGuard = MobileVariantInterlock::lockSource($productId);

                if ($existing = $this->findRequest($requestKey)) {
                    return $this->replay($existing, $hash);
                }

                abort_if((! $enqueue && $lockedGuard->run_id !== null) || $lockedGuard->delete_run_id !== null, 409, 'Produk ini masih memiliki proses varian aktif.');
                $releaseAdmission = MobileVariantInterlock::claimSources([$productId], shared: true);
                try {
                    StockHubTiktokVariantInterlock::assertAdditionAvailable($productId);
                    StockHubTiktokVariantInterlock::assertRepairAvailable($productId);
                } catch (DomainException $exception) {
                    abort(409, $exception->getMessage());
                }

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
                    'status' => $enqueue ? 'queued' : 'draft',
                    'phase' => $enqueue ? 'queued' : 'prepare',
                    'state' => json_encode(['input' => $input, 'account_keys' => self::ACCOUNT_KEYS,
                        ...($enqueue ? ['queued_by_server' => true] : [])], JSON_THROW_ON_ERROR),
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
                DB::table('mobile_variant_runs')->insert($row);
                if ($enqueue) {
                    DB::table('mobile_variant_queue')->insert(['run_id' => $runId]);
                }
                if ($lockedGuard->run_id === null) {
                    DB::table('mobile_variant_guards')->where('source_product_id', $productId)->update(['run_id' => $runId]);
                }

                return $this->snapshot((object) $row);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            // The same request key may race across two different product guards.
            if ($existing = $this->findRequest($requestKey)) {
                return $this->replay($existing, $hash);
            }
            throw $exception;
        } finally {
            if ($releaseAdmission !== null) {
                $releaseAdmission();
            }
        }
    }

    // Only an unsent manual add blocked before stock recording may lend its guard.
    public function yieldManualSkuCorrections(): void
    {
        $products = DB::table('mobile_variant_guards as g')
            ->join('mobile_variant_runs as m', 'm.id', '=', 'g.run_id')
            ->whereNull('g.delete_run_id')->where('m.status', 'blocked')->whereNull('m.stock_master_id')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('mobile_variant_runs as r')
                ->whereColumn('r.source_product_id', 'g.source_product_id')->where('r.status', 'queued'))
            ->pluck('g.source_product_id');

        foreach ($products as $product) {
            DB::transaction(function () use ($product) {
                $guard = MobileVariantInterlock::lockSource($product);
                if ($guard->delete_run_id || ! $guard->run_id) return;
                $manual = DB::table('mobile_variant_runs')->where('id', $guard->run_id)
                    ->where('source_product_id', $product)->where('operation', 'add')
                    ->where('status', 'blocked')->where('phase', 'blocked')->whereNull('stock_master_id')
                    ->lockForUpdate()->first();
                if (! $manual) return;
                $old = json_decode($manual->state, true, flags: JSON_THROW_ON_ERROR);
                if (! $this->unsentManualCorrection($manual->id, $old)) return;

                $next = DB::table('mobile_variant_runs as r')
                    ->join('mobile_variant_queue as q', 'q.run_id', '=', 'r.id')
                    ->where('r.source_product_id', $product)->where('r.status', 'queued')
                    ->orderBy('q.id')->lockForUpdate()->first(['r.id', 'r.state']);
                if (! $next) return;
                $state = json_decode($next->state, true, flags: JSON_THROW_ON_ERROR);
                if (empty($state['queued_by_server']) || $state['input']['seller_sku'] === $old['input']['seller_sku']
                    || $state['input']['variation_values'] === $old['input']['variation_values']) return;
                $state['resume_manual_id'] = $manual->id;
                DB::table('mobile_variant_runs')->where('id', $next->id)
                    ->update(['state' => json_encode($state, JSON_THROW_ON_ERROR)]);
                DB::table('mobile_variant_guards')->where('source_product_id', $product)->update(['run_id' => $next->id]);
            }, 3);
        }
    }

    // The finishing transaction hands off ownership without a gap for competing writes.
    private function releaseSource(stdClass $run): void
    {
        $guard = MobileVariantInterlock::lockSource($run->source_product_id);
        if ($guard->run_id !== $run->id) return;
        $resume = json_decode($run->state, true, flags: JSON_THROW_ON_ERROR)['resume_manual_id'] ?? null;
        if ($resume && ! $this->manualStillWaiting($run, $resume)) $resume = null;
        $next = $resume ?? DB::table('mobile_variant_runs as r')
            ->join('mobile_variant_queue as q', 'q.run_id', '=', 'r.id')
            ->where('r.source_product_id', $run->source_product_id)->where('r.status', 'queued')
            ->orderBy('q.id')->lockForUpdate()->value('q.run_id');
        DB::table('mobile_variant_guards')->where('run_id', $run->id)->update(['run_id' => $next]);
    }

    public function queuedRequest(string $key): ?array
    {
        $run = $this->findRequest(strtolower($key));
        if (! $run || empty(json_decode($run->state, true)['queued_by_server'])) return null;
        return $this->snapshot($run);
    }

    public function queue(): array
    {
        // Keep all outstanding work and a bounded history. Avoid a query per run on mobile polls.
        $recent = DB::table('mobile_variant_queue')->orderByDesc('id')->limit(30)->select('id');
        return DB::table('mobile_variant_queue as q')
            ->join('mobile_variant_runs as r', 'r.id', '=', 'q.run_id')
            ->leftJoin('mobile_variant_guards as g', 'g.run_id', '=', 'r.id')
            ->where(fn ($query) => $query->whereNotNull('g.run_id')->orWhere('r.status', 'queued')
                ->orWhereIn('q.id', DB::query()->fromSub($recent, 'recent')))
            ->select(['r.*', 'q.notice', 'g.run_id as owner_id'])
            ->selectSub(DB::table('mobile_variant_attempts as a')->select('a.result')
                ->whereColumn('a.run_id', 'r.id')->where('a.account_key', self::ACCOUNT_KEYS[0])
                ->where('a.mutation_kind', 'add_model')->orderByDesc('a.sequence')->limit(1), 'model_result')
            ->orderByDesc('q.id')->get()
            ->map(function ($row) {
                $state = json_decode($row->state, true, flags: JSON_THROW_ON_ERROR);
                $field = $state['correction']['field'] ?? null;
                $accounts = $this->publicAccounts($state);
                if ($row->status === 'running') {
                    $active = match (explode('_', $row->phase)[0]) {
                        'stock', 'agni' => self::ACCOUNT_KEYS[0],
                        'gita' => self::ACCOUNT_KEYS[1],
                        'tiktok' => self::ACCOUNT_KEYS[2],
                        default => null,
                    };
                    if ($active && isset($accounts[$active])) $accounts[$active]['status'] ??= 'running';
                }
                return $this->queueInfo($row, $state) + [
                    'run_id' => $row->id, 'source_product_id' => $row->source_product_id,
                    'source_variant_id' => $row->source_variant_id, 'operation' => $row->operation,
                    'status' => $row->status, 'phase' => $row->phase, 'queue_notice' => $row->notice ?? match (true) {
                        $row->status === 'queued' && ! $row->owner_id => 'Menunggu proses sebelumnya pada produk ini. Periksa juga draf manual pada detail produk.',
                        $row->phase === 'prepare' => 'Memeriksa katalog tiga toko. Belum ada perubahan yang dikirim.',
                        $row->phase === 'stock_recording' => 'Memeriksa data varian dan stok awal.',
                        $row->phase === 'agni_submitting' => 'Menyiapkan foto Shopee Agni.',
                        $row->phase === 'agni_planning' && isset($state['agni_image_id']) => 'Foto Shopee Agni sudah diunggah. Menyiapkan perubahan varian.',
                        $row->phase === 'agni_planning' => 'Menyiapkan perubahan varian Shopee Agni.',
                        $row->phase === 'gita_preparing' => 'Memeriksa katalog Shopee Gita.',
                        $row->phase === 'tiktok_preparing' => 'Memeriksa katalog TikTok.',
                        $row->status === 'running' && str_ends_with($row->phase, '_mutating') => 'Mengirim perubahan atau memeriksa hasil di toko.',
                        $row->status === 'blocked' && str_contains(json_decode($row->model_result ?? '{}', true)['reason'] ?? '', 'product.error_price_ratio,')
                            => 'Shopee menolak perbandingan harga antarvarian. Buka detail untuk mengoreksi harga.',
                        $row->status === 'blocked' && in_array($state['plan']['source']['reason'] ?? null,
                            ['Snapshot akun tidak lengkap.', MobileVariantScanBudget::EXHAUSTED], true)
                            => 'Katalog Agni belum terbaca lengkap. Buka detail untuk memeriksa ulang.',
                        default => null,
                    },
                    'accounts' => $accounts ?: (object) [],
                    'required_fields' => $field === 'sku_measurements' ? $state['correction']['fields'] : ($field ? [$field] : []),
                ];
            })->all();
    }

    private function queueInfo(stdClass $run, array $state): array
    {
        if (empty($state['queued_by_server'])) return [];
        return ['queued_by_server' => true, 'queued_at' => $run->created_at,
            'seller_sku' => $state['input']['seller_sku'],
            'variant_name' => implode(' / ', array_column($state['input']['variation_values'], 'value'))];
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

    private function canCancelDraft(stdClass $run, array $state): bool
    {
        $preparing = $run->phase === 'prepare' && in_array($run->status, ['draft', 'running'], true)
            && !isset($state['plan']);
        $correcting = $run->phase === 'blocked' && $run->status === 'blocked'
            && ($state['correction']['resume'] ?? null) === 'prepare';
        return ($preparing || $correcting) && !isset($run->stock_master_id) && empty($state['queued_by_server'])
            && DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)
                ->where('run_id', $run->id)->whereNull('delete_run_id')->exists()
            && !DB::table('mobile_variant_queue')->where('run_id', $run->id)->exists()
            && !DB::table('mobile_variant_attempts')->where('run_id', $run->id)->exists();
    }

    public function cancelDraft(string $runId): array
    {
        $runId = strtolower($runId);
        $claim = Cache::lock('mobile-variant-step:'.$runId, 900);
        abort_unless($claim->get(), 409, 'Draf sedang diproses. Periksa kembali statusnya.');
        try {
            return DB::transaction(function () use ($runId) {
                $query = DB::table('mobile_variant_runs')->where('id', $runId);
                $run = $query->lockForUpdate()->first();
                abort_unless($run, 404, 'Draf tidak ditemukan.');
                if ($run->status === 'cancelled') return $this->snapshot($run);
                MobileVariantInterlock::lockSource($run->source_product_id);
                $state = json_decode($run->state, true, flags: JSON_THROW_ON_ERROR);
                abort_unless($this->canCancelDraft($run, $state), 409, 'Draf tidak dapat dibatalkan. Periksa kembali status produk.');
                $query->update(['status' => 'cancelled', 'phase' => 'cancelled', 'updated_at' => now()]);
                $this->releaseSource($run);
                return $this->show($runId);
            }, 3);
        } finally {
            $claim->release();
        }
    }

    public function retryAgni(string $runId): array
    {
        abort_unless(Str::isUuid($runId), 404);
        $runId = strtolower($runId);
        $original = DB::table('mobile_variant_runs')->where('id', $runId)->first();
        abort_unless($original, 404, 'Proses varian tidak ditemukan.');
        $releaseAdmission = null;
        try {
            return DB::transaction(function () use ($runId, $original, &$releaseAdmission) {
                $guard = MobileVariantInterlock::lockSource($original->source_product_id);
                abort_if($guard->delete_run_id !== null, 409, 'Produk ini sedang dalam proses hapus varian.');
                $releaseAdmission = MobileVariantInterlock::claimSources([$original->source_product_id], shared: true);
                $run = DB::table('mobile_variant_runs')->where('id', $runId)->lockForUpdate()->firstOrFail();
                $state = json_decode($run->state, true, flags: JSON_THROW_ON_ERROR);
                abort_unless($guard->run_id === null || ($guard->run_id === ($state['resume_manual_id'] ?? null)
                    && $this->canRetrySourcePreparation($run, $state)), 409, 'Produk ini memiliki proses varian lain.');
                abort_unless($run->source_product_id === $original->source_product_id
                    && ($this->canRetrySourcePreparation($run, $state) || $this->canRetryAgni($run, $state)
                        || $this->busyAgniTierRetrySequence($run, $state) !== null),
                    409, 'Proses Agni ini tidak dapat dilanjutkan ulang.');
                if ($this->canRetrySourcePreparation($run, $state)) {
                    unset($state['plan'], $state['message']);
                    DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)
                        ->update(['run_id' => $runId]);
                    DB::table('mobile_variant_runs')->where('id', $runId)->update(['phase' => 'prepare',
                        'status' => 'running', 'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

                    return $this->show($runId);
                }
                if (($sequence = $this->busyAgniTierRetrySequence($run, $state)) !== null) {
                    $state['agni_tier_retry_sequence'] = $sequence;
                    $state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['status'] = 'running';
                    unset($state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['reason'],
                        $state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['reason_code'], $state['message']);
                    DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)
                        ->update(['run_id' => $runId]);
                    DB::table('mobile_variant_runs')->where('id', $runId)->update(['phase' => 'agni_planning',
                        'status' => 'running', 'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

                    return $this->show($runId);
                }
                $attempts = DB::table('mobile_variant_attempts')->where('run_id', $runId)
                    ->get(['account_key', 'mutation_kind', 'outcome']);
                abort_unless($attempts->count() === 1 && $attempts[0]->account_key === self::ACCOUNT_KEYS[0]
                    && $attempts[0]->mutation_kind === 'upload_image' && $attempts[0]->outcome === 'verified',
                    409, 'Percobaan marketplace sudah tercatat. Periksa statusnya.');
                abort_if(DB::table('marketplace_listings')->where('stock_master_id', $run->stock_master_id)->exists(),
                    409, 'Relasi stok sudah berubah.');
                $this->assertStockUnchanged($this->lockedStockQuantity((int) $run->stock_master_id), $state['agni_stock_qty']);
                $state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['status'] = 'running';
                unset($state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['reason'],
                    $state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['reason_code'], $state['message']);
                DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)->update(['run_id' => $runId]);
                DB::table('mobile_variant_runs')->where('id', $runId)->update(['phase' => 'agni_mutating',
                    'status' => 'running', 'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

                return $this->show($runId);
            }, 3);
        } finally {
            if ($releaseAdmission !== null) $releaseAdmission();
        }
    }

    private function canRetryAgni(stdClass $run, array $state): bool
    {
        $plan = $state['agni_plan'] ?? null;
        $source = $state['plan']['source'] ?? null;
        $pin = $state['source_pin'] ?? null;
        $stateMatches = $run->operation === 'add' && $run->phase === 'blocked' && $run->status === 'blocked'
            && $run->stock_master_id !== null && ($state['agni_cursor'] ?? null) === 0
            && ($state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['reason_code'] ?? null) === 'preflight_blocked'
            && ($state['agni_kinds'][0] ?? null) === 'update_tier_variation'
            && is_array($plan) && ($state['agni_kinds'] ?? null) === array_keys($plan['mutations'] ?? [])
            && ($plan['product_id'] ?? null) === $run->source_product_id
            && ($plan['stock'] ?? null) === ($state['agni_stock_qty'] ?? null)
            && is_string($state['agni_image_id'] ?? null) && $state['agni_image_id'] !== ''
            && is_array($source) && is_array($pin) && ($pin['product_id'] ?? null) === $run->source_product_id
            && ($plan['shop_id'] ?? null) === ($pin['shop_id'] ?? null)
            && hash('sha256', json_encode($pin, JSON_THROW_ON_ERROR)) === ($state['source_fingerprint'] ?? null)
            && hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)) === ($state['agni_fingerprint'] ?? null);
        if (! $stateMatches) return false;

        $attempts = DB::table('mobile_variant_attempts')->where('run_id', $run->id)
            ->get(['account_key', 'mutation_kind', 'outcome']);
        $stock = DB::table('stock_master')->where('id', $run->stock_master_id)->value('stock_qty');
        return $attempts->count() === 1 && $attempts[0]->account_key === self::ACCOUNT_KEYS[0]
            && $attempts[0]->mutation_kind === 'upload_image' && $attempts[0]->outcome === 'verified'
            && $stock !== null && (int) $stock === $state['agni_stock_qty']
            && ! DB::table('marketplace_listings')->where('stock_master_id', $run->stock_master_id)->exists()
            && DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)->value('run_id') === null;
    }

    private function manualStillWaiting(stdClass $run, string $id): bool
    {
        $manual = DB::table('mobile_variant_runs')->where('id', $id)->where('source_product_id', $run->source_product_id)
            ->where('operation', 'add')->where('status', 'blocked')->where('phase', 'blocked')->whereNull('stock_master_id')->first();
        if (! $manual) return false;
        return $this->unsentManualCorrection($id, json_decode($manual->state, true, flags: JSON_THROW_ON_ERROR));
    }

    private function unsentManualCorrection(string $id, array $old): bool
    {
        return empty($old['queued_by_server']) && ($old['correction']['field'] ?? null) === 'seller_sku'
            && ($old['correction']['resume'] ?? null) === 'prepare'
            && ! DB::table('mobile_variant_attempts')->where('run_id', $id)->exists();
    }

    private function canRetrySourcePreparation(stdClass $run, array $state): bool
    {
        if ($run->operation !== 'add' || $run->phase !== 'blocked' || $run->status !== 'blocked'
            || $run->stock_master_id !== null || isset($state['correction']) || isset($state['source_pin'])
            || isset($state['agni_plan'])
            || ($state['plan']['source']['action'] ?? null) !== 'blocked'
            || ! in_array($state['plan']['source']['reason'] ?? null,
                ['Snapshot akun tidak lengkap.', MobileVariantScanBudget::EXHAUSTED], true)
            || DB::table('mobile_variant_attempts')->where('run_id', $run->id)->exists()) return false;

        $owner = DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)->value('run_id');
        return $owner === null || ($owner === ($state['resume_manual_id'] ?? null) && $this->manualStillWaiting($run, $owner));
    }

    private function busyAgniTierRetrySequence(stdClass $run, array $state): ?int
    {
        $plan = $state['agni_plan'] ?? null;
        $pin = $state['source_pin'] ?? null;
        if ($run->operation !== 'add' || $run->phase !== 'blocked' || $run->status !== 'blocked'
            || $run->stock_master_id === null || ($state['agni_cursor'] ?? null) !== 0
            || ! in_array($state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['reason_code'] ?? null,
                ['marketplace_rejected', 'preflight_blocked'], true)
            || ($state['agni_kinds'] ?? null) !== ['update_tier_variation', 'add_model']
            || ! is_array($plan) || ! is_array($pin)
            || ($plan['product_id'] ?? null) !== $run->source_product_id
            || ($plan['shop_id'] ?? null) !== ($pin['shop_id'] ?? null)
            || ($pin['product_id'] ?? null) !== $run->source_product_id
            || (($state['plan']['source'] ?? []) + ['variant' => $state['plan']['source_variant'] ?? null]) !== $pin
            || ($plan['stock'] ?? null) !== ($state['agni_stock_qty'] ?? null)
            || hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)) !== ($state['agni_fingerprint'] ?? null)
            || hash('sha256', json_encode($pin, JSON_THROW_ON_ERROR)) !== ($state['source_fingerprint'] ?? null)
            || DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)->value('run_id') !== null
            || DB::table('marketplace_listings')->where('stock_master_id', $run->stock_master_id)->exists()) return null;

        $stock = DB::table('stock_master')->where('id', $run->stock_master_id)->value('stock_qty');
        if ($stock === null || (int) $stock !== $state['agni_stock_qty']) return null;
        $attempts = DB::table('mobile_variant_attempts')->where('run_id', $run->id)
            ->orderBy('sequence')->get(['account_key', 'mutation_kind', 'sequence', 'outcome', 'result']);
        $last = 0;
        foreach ($attempts as $attempt) {
            if ($attempt->account_key !== self::ACCOUNT_KEYS[0]) return null;
            if ($attempt->mutation_kind === 'upload_image' && $attempt->sequence === 1
                && $attempt->outcome === 'verified') continue;
            $reason = json_decode($attempt->result ?? '{}', true)['reason'] ?? null;
            if ($attempt->mutation_kind !== 'update_tier_variation' || $attempt->sequence !== $last + 1
                || $attempt->outcome !== 'rejected'
                || $reason !== 'Shopee menolak update_tier_variation (kode product.error_busi, HTTP 200).') return null;
            $last = $attempt->sequence;
        }

        return $last > 0 ? $last + 1 : null;
    }

    public function repairAgniModel(string $runId, array $input): array
    {
        abort_unless(Str::isUuid($runId), 404);
        abort_unless(count($input) === 2 && array_key_exists('price', $input)
            && array_key_exists('sku_weight', $input), 422, 'Field koreksi Agni tidak sesuai.');
        $data = Validator::make($input, [
            'price' => ['required', 'integer', 'min:1'],
            'sku_weight' => ['required', 'array:value,unit', 'required_array_keys:value,unit'],
            'sku_weight.value' => ['required', 'numeric', 'gt:0', 'regex:/^(?=.{1,20}$)[0-9]+(?:\.[0-9]+)?$/D'],
            'sku_weight.unit' => ['required', 'in:GRAM,KILOGRAM'],
        ])->validate();
        $data = ['price' => (int) $data['price'], 'sku_weight' => [
            'value' => trim((string) $data['sku_weight']['value']), 'unit' => $data['sku_weight']['unit'],
        ]];
        $payloadHash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $runId = strtolower($runId);
        $original = DB::table('mobile_variant_runs')->where('id', $runId)->first();
        abort_unless($original, 404, 'Proses varian tidak ditemukan.');
        $stepLock = Cache::lock('mobile-variant-step:'.$runId, 900);
        abort_unless($stepLock->get(), 409, 'Langkah varian sedang diproses. Periksa status sebelum mengubah harga.');
        $releaseAdmission = null;
        try {
            return DB::transaction(function () use ($runId, $original, $data, $payloadHash, &$releaseAdmission) {
                $guard = MobileVariantInterlock::lockSource($original->source_product_id);
                $releaseAdmission = MobileVariantInterlock::claimSources([$original->source_product_id], shared: true);
                $run = DB::table('mobile_variant_runs')->where('id', $runId)->lockForUpdate()->firstOrFail();
                $state = json_decode($run->state, true, flags: JSON_THROW_ON_ERROR);
                $active = $run->phase !== 'blocked';
                abort_unless($guard->delete_run_id === null && $this->repairOwnerMatches($run, $state, $active, $guard->run_id)
                    && $run->source_product_id === $original->source_product_id,
                    409, 'Produk ini memiliki proses varian lain.');
                $sequence = $this->agniModelRepairSequence($run, $state, $active);
                abort_unless($sequence !== null, 409, 'Percobaan Agni belum aman untuk dikoreksi.');
                if ($active && ($state['agni_repair_payload_hash'] ?? null) === $payloadHash) {
                    return $this->snapshot($run);
                }
                $draft = $state['input'];
                $oldPrice = $draft['prices']['agni'];
                foreach (['gita', 'tiktok'] as $channel) {
                    if ($draft['prices'][$channel] === $oldPrice) $draft['prices'][$channel] = $data['price'];
                }
                $draft['prices']['agni'] = $data['price'];
                $draft['sku_weight'] = $data['sku_weight'];
                $state['input'] = $this->input->normalize($draft);
                $state['agni_repair_sequence'] = $sequence;
                $state['agni_repair_payload_hash'] = $payloadHash;
                if ($active || ! empty($state['queued_by_server'])) $state['agni_amendment_confirmed'] = true;
                $state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['status'] = 'running';
                unset($state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['reason'],
                    $state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['reason_code'], $state['message']);
                DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)->update(['run_id' => $runId]);
                DB::table('mobile_variant_runs')->where('id', $runId)->update(['phase' => 'agni_planning',
                    'status' => 'running', 'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

                return $this->show($runId);
            }, 3);
        } finally {
            if ($releaseAdmission !== null) $releaseAdmission();
            $stepLock->release();
        }
    }

    private function repairOwnerMatches(stdClass $run, array $state, bool $active, ?string $owner): bool
    {
        if ($active) return $owner === $run->id;
        return $owner === null || (! empty($state['queued_by_server']) && $owner === ($state['resume_manual_id'] ?? null)
            && $this->manualStillWaiting($run, $owner));
    }

    private function agniModelRepairSequence(stdClass $run, array $state, bool $active = false): ?int
    {
        if (! isset($run->stock_master_id)) return null;
        $account = $state['plan']['accounts'][self::ACCOUNT_KEYS[0]] ?? [];
        $plan = $state['agni_plan'] ?? null;
        $pin = $state['source_pin'] ?? null;
        if ($run->operation !== 'add'
            || ($active
                ? ($run->status !== 'running' || ! in_array($run->phase, ['agni_planning', 'agni_mutating'], true)
                    || ! isset($state['agni_repair_sequence'])
                    || ($run->phase === 'agni_mutating'
                        && (($state['agni_kinds'] ?? null) !== ['add_model'] || ($state['agni_cursor'] ?? null) !== 0)))
                : ($run->phase !== 'blocked' || $run->status !== 'blocked'
                    || ! in_array($account['reason_code'] ?? null, ['marketplace_rejected', 'preflight_blocked'], true)
                    || (($account['reason_code'] ?? null) === 'preflight_blocked' && ! isset($state['agni_repair_sequence']))))
            || ($state['agni_kinds'][$state['agni_cursor'] ?? -1] ?? null) !== 'add_model'
            || ! is_array($plan) || ! is_array($pin) || ($plan['product_id'] ?? null) !== $run->source_product_id
            || (($state['plan']['source'] ?? []) + ['variant' => $state['plan']['source_variant'] ?? null]) !== $pin
            || ($plan['stock'] ?? null) !== ($state['agni_stock_qty'] ?? null)
            || ($state['agni_kinds'] ?? null) !== array_keys($plan['mutations'] ?? [])
            || hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)) !== ($state['agni_fingerprint'] ?? null)
            || hash('sha256', json_encode($pin, JSON_THROW_ON_ERROR)) !== ($state['source_fingerprint'] ?? null)
            || ($pin['product_id'] ?? null) !== $run->source_product_id
            || ($plan['shop_id'] ?? null) !== ($pin['shop_id'] ?? null)
            || (($plan['image_id'] ?? null) !== null
                && (! is_string($state['agni_image_id'] ?? null) || $state['agni_image_id'] === ''))
            || ! $this->repairOwnerMatches($run, $state, $active,
                DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)->value('run_id'))
            || DB::table('marketplace_listings')->where('stock_master_id', $run->stock_master_id)->exists()) {
            return null;
        }
        $stock = DB::table('stock_master')->where('id', $run->stock_master_id)->value('stock_qty');
        if ($stock === null || (int) $stock !== $state['agni_stock_qty']) return null;
        $attempts = DB::table('mobile_variant_attempts')->where('run_id', $run->id)->get();
        $latestModel = null;
        $verifiedImage = $verifiedTier = $busyTierRejected = false;
        foreach ($attempts as $attempt) {
            if ($attempt->account_key !== self::ACCOUNT_KEYS[0]) return null;
            if ($attempt->mutation_kind === 'upload_image' && $attempt->sequence === 1 && $attempt->outcome === 'verified') {
                $verifiedImage = true;
            } elseif ($attempt->mutation_kind === 'update_tier_variation' && $attempt->sequence >= 1
                && $attempt->outcome === 'verified') {
                $verifiedTier = true;
            } elseif ($attempt->mutation_kind === 'update_tier_variation' && $attempt->sequence >= 1
                && $attempt->outcome === 'rejected' && isset($state['agni_tier_retry_sequence'])
                && (json_decode($attempt->result ?? '{}', true)['reason'] ?? null)
                    === 'Shopee menolak update_tier_variation (kode product.error_busi, HTTP 200).') {
                $busyTierRejected = true;
            } elseif ($attempt->mutation_kind === 'add_model' && $attempt->outcome === 'rejected') {
                if ($latestModel === null || $attempt->sequence > $latestModel) $latestModel = $attempt->sequence;
            } else {
                return null;
            }
        }
        if ((($plan['image_id'] ?? null) !== null && ! $verifiedImage)
            || ($busyTierRejected && ! $verifiedTier && ($state['agni_tier_verified_on_retry'] ?? false) !== true)
            || (in_array('update_tier_variation', $state['agni_kinds'], true) && ! $verifiedTier)
            || $latestModel === null || $latestModel < 1 || $latestModel >= 100) return null;

        $next = $latestModel + 1;
        return $active && (int) $state['agni_repair_sequence'] !== $next ? null : $next;
    }

    private const CORRECTION_PHASES = [
        'seller_sku' => 'prepare', 'variation_values' => 'prepare',
        'sku_measurements' => 'tiktok_preparing',
        'images.agni' => 'agni_submitting', 'images.gita' => 'gita_preparing', 'images.tiktok' => 'tiktok_preparing',
    ];

    // Operator recovery for a queued run which stopped before either destination was touched.
    public function resumeUnsentTargets(string $runId): bool
    {
        $original = DB::table('mobile_variant_runs')->where('id', $runId)->firstOrFail();
        $claim = Cache::lock('mobile-variant-step:'.$runId, 900);
        if (! $claim->get()) return false;
        $release = null;
        try {
            return DB::transaction(function () use ($original, $runId, $claim, &$release) {
                $guard = MobileVariantInterlock::lockSource($original->source_product_id);
                $query = DB::table('mobile_variant_runs')->where('id', $runId);
                $run = $query->lockForUpdate()->firstOrFail();
                $state = json_decode($run->state, true, flags: JSON_THROW_ON_ERROR);
                if ($run->phase !== 'completed' || $run->status !== 'partial' || empty($state['queued_by_server'])
                    || $guard->delete_run_id !== null || ! $this->repairOwnerMatches($run, $state, false, $guard->run_id)
                    || ! DB::table('mobile_variant_queue')->where('run_id', $runId)->exists()
                    || DB::table('mobile_variant_attempts')->where('run_id', $runId)
                        ->whereIn('account_key', [self::ACCOUNT_KEYS[1], self::ACCOUNT_KEYS[2]])->exists()
                    || DB::table('marketplace_listings')->where('stock_master_id', $run->stock_master_id)
                        ->whereIn('account_key', [self::ACCOUNT_KEYS[1], self::ACCOUNT_KEYS[2]])->exists()) return false;
                foreach (['gita' => self::ACCOUNT_KEYS[1], 'tiktok' => self::ACCOUNT_KEYS[2]] as $channel => $account) {
                    $target = $state['plan']['accounts'][$account] ?? [];
                    if (($target['status'] ?? null) !== 'blocked' || ($target['action'] ?? null) !== 'blocked'
                        || ($target['reason'] ?? null) !== 'Snapshot akun tidak lengkap.'
                        || isset($state[$channel.'_image_attempted_at']) || isset($state[$channel.'_image_id'])
                        || isset($state[$channel.'_plan'])) return false;
                    unset($state['plan']['accounts'][$account]['status'], $state['plan']['accounts'][$account]['message']);
                }
                $release = MobileVariantInterlock::claimSources([$run->source_product_id], shared: true);
                StockHubTiktokVariantInterlock::assertAdditionAvailable($run->source_product_id);
                StockHubTiktokVariantInterlock::assertRepairAvailable($run->source_product_id);
                $this->assertLinkedSource($run, $state);
                $this->assertStockUnchanged($this->lockedStockQuantity((int) $run->stock_master_id), $state['agni_stock_qty']);
                if (! $claim->isOwnedByCurrentProcess()) return false;
                DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)->update(['run_id' => $runId]);
                $query->update(['phase' => 'gita_preparing', 'status' => 'running',
                    'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                return true;
            });
        } finally {
            if ($release) $release();
            $claim->release();
        }
    }

    public function retryGita(string $runId): array
    {
        $runId = strtolower($runId);
        $claim = Cache::lock('mobile-variant-step:'.$runId, 900);
        abort_unless($claim->get(), 409, 'Proses varian sedang berjalan.');
        try {
            return DB::transaction(function () use ($runId, $claim) {
                $run = DB::table('mobile_variant_runs')->where('id', $runId)->lockForUpdate()->first();
                abort_unless($run, 404, 'Proses varian tidak ditemukan.');
                $state = json_decode($run->state, true, flags: JSON_THROW_ON_ERROR);
                $gita = $state['plan']['accounts'][self::ACCOUNT_KEYS[1]] ?? [];
                abort_unless($run->phase === 'blocked' && $run->status === 'blocked'
                    && ($state['correction']['field'] ?? null) === 'sku_measurements'
                    && ($state['correction']['resume'] ?? null) === 'tiktok_preparing'
                    && ($gita['action'] ?? null) === 'blocked' && ($gita['status'] ?? null) === 'blocked'
                    && ($gita['reason'] ?? null) === 'Produk Gita yang terkait telah dihapus.'
                    && ! isset($state['gita_image_attempted_at'])
                    && ! DB::table('mobile_variant_attempts')->where('run_id', $runId)
                        ->where('account_key', self::ACCOUNT_KEYS[1])->exists()
                    && DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)
                        ->lockForUpdate()->value('run_id') === $runId
                    && $claim->isOwnedByCurrentProcess(), 409, 'Proses Gita belum aman untuk dicoba ulang.');
                $this->assertLinkedSource($run, $state);
                $this->assertStockUnchanged($this->lockedStockQuantity((int) $run->stock_master_id), $state['agni_stock_qty']);
                unset($state['correction'], $state['message'], $state['plan']['accounts'][self::ACCOUNT_KEYS[1]]['status'],
                    $state['plan']['accounts'][self::ACCOUNT_KEYS[1]]['message']);
                DB::table('mobile_variant_runs')->where('id', $runId)->update(['phase' => 'gita_preparing',
                    'status' => 'running', 'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                return $this->show($runId);
            }, 3);
        } finally {
            $claim->release();
        }
    }

    public function retryTiktok(string $runId): array
    {
        abort_unless(Str::isUuid($runId), 404);
        $runId = strtolower($runId);
        $original = DB::table('mobile_variant_runs')->where('id', $runId)->first();
        abort_unless($original, 404, 'Proses varian tidak ditemukan.');
        $claim = Cache::lock('mobile-variant-step:'.$runId, 900);
        abort_unless($claim->get(), 409, 'Proses varian sedang berjalan.');
        $releaseAdmission = null;
        try {
            return DB::transaction(function () use ($runId, $original, $claim, &$releaseAdmission) {
                $guard = MobileVariantInterlock::lockSource($original->source_product_id);
                abort_unless($guard->run_id === null, 409, 'Produk ini memiliki proses varian lain.');
                $releaseAdmission = MobileVariantInterlock::claimSources([$original->source_product_id], shared: true);
                $run = DB::table('mobile_variant_runs')->where('id', $runId)->lockForUpdate()->firstOrFail();
                $state = json_decode($run->state, true, flags: JSON_THROW_ON_ERROR);
                $accounts = $state['plan']['accounts'] ?? [];
                $tiktok = $accounts[self::ACCOUNT_KEYS[2]] ?? [];
                $gita = $accounts[self::ACCOUNT_KEYS[1]] ?? [];
                $attemptRows = DB::table('mobile_variant_attempts')->where('run_id', $runId)
                    ->where('account_key', self::ACCOUNT_KEYS[2])->get(['mutation_kind', 'sequence', 'outcome', 'result']);
                $attempts = $attemptRows->keyBy('mutation_kind');
                $imageAttempt = $attempts->get('upload_image');
                $editAttempt = $attempts->get('partial_edit');
                $unsent = $attemptRows->count() === 1 && $editAttempt === null
                    && ($tiktok['reason'] ?? null) === 'Snapshot akun tidak lengkap.';
                $oldPlan = $state['tiktok_plan'] ?? null;
                $rejected = $attemptRows->count() === 2 && $editAttempt?->sequence === 1
                    && $editAttempt?->outcome === 'rejected'
                    && (json_decode($editAttempt->result ?? '{}', true)['reason'] ?? null)
                        === 'TikTok menolak produk (kode 36009004). Periksa kategori, atribut, dan data produk.'
                    && ($tiktok['reason_code'] ?? null) === 'marketplace_rejected'
                    && is_array($oldPlan)
                    && hash('sha256', json_encode($oldPlan, JSON_THROW_ON_ERROR)) === ($state['tiktok_fingerprint'] ?? null)
                    && ($oldPlan['body']['category_version'] ?? null) !== 'v2';
                abort_unless($run->source_product_id === $original->source_product_id
                    && $run->phase === 'completed' && $run->status === 'partial'
                    && ($accounts[self::ACCOUNT_KEYS[0]]['status'] ?? null) === 'verified'
                    && ($gita['status'] ?? null) === 'verified'
                    && ($tiktok['action'] ?? null) === 'add' && ($tiktok['status'] ?? null) === 'blocked'
                    && is_string($state['tiktok_image_id'] ?? null) && $state['tiktok_image_id'] !== ''
                    && $imageAttempt?->sequence === 1 && $imageAttempt?->outcome === 'verified'
                    && ($unsent || $rejected) && $claim->isOwnedByCurrentProcess(),
                    409, 'Percobaan TikTok belum aman untuk dilanjutkan.');
                $this->assertLinkedSource($run, $state);
                abort_unless(DB::table('marketplace_listings')->where(['stock_master_id' => $run->stock_master_id,
                    'account_key' => self::ACCOUNT_KEYS[1], 'remote_product_id' => $gita['product_id'],
                    'remote_variant_id' => $gita['variant_id']])->whereRaw('is_active IS TRUE')->exists(),
                    409, 'Relasi Gita berubah.');
                $this->assertStockUnchanged($this->lockedStockQuantity((int) $run->stock_master_id), $state['agni_stock_qty']);
                abort_if(DB::table('marketplace_listings')->where(['stock_master_id' => $run->stock_master_id,
                    'account_key' => self::ACCOUNT_KEYS[2]])->exists(), 409, 'Relasi TikTok sudah berubah.');
                if ($rejected) $state['tiktok_edit_sequence'] = 2;
                unset($state['message'], $state['plan']['accounts'][self::ACCOUNT_KEYS[2]]['status'],
                    $state['plan']['accounts'][self::ACCOUNT_KEYS[2]]['message'],
                    $state['plan']['accounts'][self::ACCOUNT_KEYS[2]]['reason'],
                    $state['plan']['accounts'][self::ACCOUNT_KEYS[2]]['reason_code']);
                DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)->update(['run_id' => $runId]);
                DB::table('mobile_variant_runs')->where('id', $runId)->update(['phase' => 'tiktok_preparing',
                    'status' => 'running', 'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                return $this->show($runId);
            }, 3);
        } finally {
            if ($releaseAdmission !== null) $releaseAdmission();
            $claim->release();
        }
    }

    public function correct(string $runId, array $input): array
    {
        $runId = strtolower($runId);
        return DB::transaction(function () use ($runId, $input) {
            $query = DB::table('mobile_variant_runs')->where('id', $runId);
            $run = $query->lockForUpdate()->first();
            abort_unless($run, 404, 'Proses varian tidak ditemukan.');
            $state = json_decode($run->state, true, flags: JSON_THROW_ON_ERROR);
            $field = $this->correctionField($run, $state);
            abort_unless($field !== null && DB::table('mobile_variant_guards')->where('run_id', $runId)->lockForUpdate()->first(),
                409, 'Proses ini tidak menunggu koreksi.');
            $resume = self::CORRECTION_PHASES[$field];
            $channel = str_starts_with($field, 'images.') ? substr($field, 7) : 'agni';
            $account = self::ACCOUNT_KEYS[array_search($channel, ['agni', 'gita', 'tiktok'], true)];
            $draft = $state['input'];
            if (str_starts_with($field, 'images.')) {
                abort_unless(array_keys($input) === ['images'] && is_array($input['images'])
                    && array_keys($input['images']) === [$channel], 422, 'Field koreksi tidak sesuai.');
                Validator::make($input, [$field => ['required', 'uuid']])->validate();
                $asset = strtolower($input['images'][$channel]);
                $this->images->validateForDraft([$asset], $run->request_key);
                $draft['images'][$channel] = $asset;
                unset($state['plan']['accounts'][$account]['status'], $state['plan']['accounts'][$account]['reason']);
                if ($channel === 'agni' && isset($state['agni_tier_retry_sequence'])
                    && ($state['agni_plan']['image_id'] ?? null) === null) {
                    $state['agni_tier_image_correction'] = true;
                }
            } elseif ($field === 'sku_measurements') {
                $allowed = array_flip($state['correction']['fields']);
                abort_if(array_diff_key($allowed, $input) || array_diff_key($input, $allowed), 422, 'Field koreksi tidak sesuai.');
                $draft = array_replace($draft, $input);
                unset($state['plan']['accounts'][self::ACCOUNT_KEYS[2]]['status']);
            } else {
                abort_unless(array_keys($input) === [$field], 422, 'Field koreksi tidak sesuai.');
                $draft[$field] = $input[$field];
                unset($state['plan'], $state['source_pin'], $state['source_fingerprint']);
            }
            $state['input'] = $this->input->normalize($draft);
            $state['correction_revision'] = ($state['correction_revision'] ?? 0) + 1;
            unset($state['correction'], $state['message']);
            $query->update(['status' => 'running', 'phase' => $resume, 'state' => json_encode($state, JSON_THROW_ON_ERROR),
                'updated_at' => now()]);
            return $this->show($runId);
        }, 3);
    }

    public function replacementAsset(string $runId, UploadedFile $image): array
    {
        $run = DB::table('mobile_variant_runs')->where('id', strtolower($runId))->first();
        abort_unless($run, 404, 'Proses varian tidak ditemukan.');
        $field = $this->correctionField($run, json_decode($run->state, true, flags: JSON_THROW_ON_ERROR));
        abort_unless(str_starts_with($field ?? '', 'images.')
            && DB::table('mobile_variant_guards')->where('run_id', $run->id)->exists(), 409, 'Proses ini tidak menunggu koreksi gambar.');
        return $this->images->store($image, $run->request_key);
    }

    private function correctionField(stdClass $run, array $state): ?string
    {
        $field = $state['correction']['field'] ?? null;
        if ($run->phase !== 'blocked' || ! is_string($field) || ! isset(self::CORRECTION_PHASES[$field])
            || self::CORRECTION_PHASES[$field] !== ($state['correction']['resume'] ?? null)) {
            return null;
        }
        $account = match ($field) {
            'images.gita' => self::ACCOUNT_KEYS[1], 'images.tiktok', 'sku_measurements' => self::ACCOUNT_KEYS[2], default => self::ACCOUNT_KEYS[0],
        };
        $allowed = ($field === 'images.agni' && $this->canCorrectAgniTierImage($run, $state))
            || $this->canCorrectAccount($run->id, $state, $account);
        return $allowed ? $field : null;
    }

    private function canCorrectAgniTierImage(stdClass $run, array $state): bool
    {
        $sequence = $state['agni_tier_retry_sequence'] ?? null;
        if ($run->operation !== 'add' || ! is_int($sequence) || $sequence < 2
            || ! isset($run->stock_master_id, $state['agni_plan'], $state['source_pin'])
            || ($state['agni_plan']['image_id'] ?? null) !== null || isset($state['agni_image_attempted_at'])
            || DB::table('mobile_variant_guards')->where('source_product_id', $run->source_product_id)->value('run_id') !== $run->id
            || DB::table('marketplace_listings')->where('stock_master_id', $run->stock_master_id)->exists()) return false;
        $stock = DB::table('stock_master')->where('id', $run->stock_master_id)->value('stock_qty');
        if ($stock === null || (int) $stock !== ($state['agni_stock_qty'] ?? null)) return false;
        $attempts = DB::table('mobile_variant_attempts')->where('run_id', $run->id)->orderBy('sequence')->get();
        if ($attempts->count() !== $sequence - 1) return false;
        foreach ($attempts as $i => $attempt) {
            if ($attempt->account_key !== self::ACCOUNT_KEYS[0] || $attempt->mutation_kind !== 'update_tier_variation'
                || $attempt->sequence !== $i + 1 || $attempt->outcome !== 'rejected'
                || (json_decode($attempt->result ?? '{}', true)['reason'] ?? null)
                    !== 'Shopee menolak update_tier_variation (kode product.error_busi, HTTP 200).') return false;
        }
        return true;
    }

    private function canCorrectAccount(string $runId, array $state, string $account): bool
    {
        foreach (['agni', 'gita', 'tiktok'] as $channel) {
            if (isset($state[$channel.'_image_attempted_at']) && ! isset($state[$channel.'_image_id'])) {
                return false;
            }
        }
        return ! DB::table('mobile_variant_attempts')->where('run_id', $runId)
            ->where(fn ($q) => $q->where('account_key', $account)->orWhereNull('outcome')->orWhereNotIn('outcome', ['verified', 'rejected']))
            ->exists();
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
        $releaseTarget = null;
        try {
            if ($current['phase'] === 'prepare' && !DB::table('mobile_variant_guards')
                ->where('source_product_id', $current['source_product_id'])
                ->where('run_id', $runId)->whereNull('delete_run_id')->exists()) {
                throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException(
                    'Draf dijeda. Selesaikan atau batalkan penghapusan terlebih dahulu.');
            }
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
                $contractError = $contractField = null;
                if ($run->phase === 'prepare') {
                    $state['plan'] = $this->preparePlan($state['input']);
                } elseif ($run->operation === 'add') {
                    // Check the current source contract before creating the physical stock owner.
                    try {
                        app(MobileVariantShopeeGateway::class)->prepare(self::ACCOUNT_KEYS[0], $state['input'], $state['source_pin']);
                    } catch (MobileVariantCorrectionRequired $e) {
                        $contractField = $e->fields[0];
                        $contractError = $e->getMessage();
                    } catch (DomainException|\RuntimeException|HttpClientException $e) {
                        if ($e instanceof QueryException || $e instanceof MarketplaceOperationBusy) {
                            throw $e;
                        }
                        if ($this->retryableAgniRead($e)) {
                            return $this->retryableAgniSnapshot($run->id, $e);
                        }
                        $contractError = 'Kontrak produk atau varian Agni tidak sesuai.';
                    }
                }
                $lease->renew();

                return DB::transaction(function () use ($run, $state, $claim, $contractError, $contractField, &$releaseTarget) {
                    $query = DB::table('mobile_variant_runs')->where('id', $run->id);
                    $locked = $query->lockForUpdate()->firstOrFail();
                    if ($locked->phase !== $run->phase || ! $claim->isOwnedByCurrentProcess()) {
                        return $this->snapshot($locked);
                    }
                    $stocks = app(MobileVariantStockMaster::class);
                    $plan = $state['plan'];
                    $gita = $plan['accounts'][self::ACCOUNT_KEYS[1]];
                    if ($run->phase === 'prepare' && isset($gita['shop_id'], $gita['product_id'])) {
                        // A matching parent SKU can establish the destination before either listing exists.
                        $releaseTarget = MobileVariantInterlock::claimGitaTarget($gita['shop_id'], $gita['product_id']);
                    }
                    $status = 'running';
                    try {
                        abort_if($contractError !== null, 409, $contractError ?? '');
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
                        $reason = $plan['source']['reason'] ?? $state['message'];
                        $field = $contractField ?? match ($reason) {
                            'SKU dimiliki varian lain.', 'SKU sudah digunakan.', 'SKU telah dimiliki stok lain.' => 'seller_sku',
                            'Kombinasi variasi sudah digunakan.' => 'variation_values',
                            default => null,
                        };
                        if ($field !== null && $locked->stock_master_id === null) {
                            $state['correction'] = ['field' => $field, 'resume' => 'prepare'];
                        } else {
                            $this->releaseSource($run);
                        }
                    }
                    $query->update(['phase' => $phase, 'status' => $status,
                        'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

                    return $this->show($run->id);
                }, 3);
            } finally {
                if ($releaseTarget !== null) {
                    $releaseTarget();
                }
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
        $refreshIncomplete = ($target['action'] ?? null) === 'blocked'
            && in_array($target['reason'] ?? null, ['Snapshot akun tidak lengkap.', MobileVariantScanBudget::EXHAUSTED,
                'Produk Gita yang terkait telah dihapus.', 'Kontrak paket SKU TikTok tidak valid.'], true);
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
        $readingCatalog = false;
        try {
            $this->assertLinkedSource($run, $state);
            abort_if(($target['action'] ?? 'blocked') === 'blocked' && ! $refreshIncomplete,
                409, $target['reason'] ?? "Identitas {$label} tidak sesuai.");
            $budget = new MobileVariantScanBudget($tiktok ? 360 : 180);
            $draft['verified_source'] = ['shop_id' => $source['shop_id'], 'variant_id' => $source['variant_id']];
            if (! $tiktok) {
                $draft['verified_source']['variation_values'] = $state['agni_plan']['variation_values'] ?? $draft['variation_values'];
            }
            $readingCatalog = true;
            $snapshot = $tiktok ? $gateway->snapshot($draft, $budget) : $gateway->snapshot($account, $draft, $budget);
            $budget->check();
            $readingCatalog = false;
            // After Agni is linked, use its proven model to resolve the stock owner even for an original add.
            $identityDraft = array_replace($draft, ['operation' => 'edit', 'source_variant_id' => $source['variant_id']]);
            $identity = app(MobileVariantIdentity::class)->prepare($identityDraft, [
                $agni => ['variants' => [['id' => $source['variant_id'], 'seller_sku' => $state['source_pin']['variant']['seller_sku'] ?? $draft['seller_sku']]]],
                $account => $snapshot,
            ])['accounts'][$account];
            abort_if($identity['action'] === 'blocked', 409, $identity['reason'] ?? "Identitas {$label} tidak sesuai.");
            if ($refreshIncomplete) {
                $state['plan']['accounts'][$account] = $target = $identity;
            } else {
                foreach (['action', 'shop_id', 'product_id', 'variant_id'] as $field) {
                    abort_unless($identity[$field] === $target[$field], 409, "Identitas produk atau varian {$label} berubah.");
                }
            }
            if ($identity['action'] === 'skip') {
                $lease->renew();
                return $finish($state, 'skipped', $identity['reason']);
            }
            MobileVariantInterlock::assertDeletionTargetAvailable($account, $identity['product_id'], $identity['shop_id']);
            if ($tiktok && $identity['action'] === 'edit' && ! empty($snapshot['addition_contract']['invalid_fields'])) {
                $lease->renew();
                return $finish($state, 'blocked', 'Ukuran paket SKU TikTok lama belum lengkap. Periksa ukuran di Seller Center.');
            }
            if ($tiktok && $identity['action'] === 'add') {
                $contract = $snapshot['addition_contract'];
                if ($contract['reason'] !== null) {
                    $lease->renew();
                    $state['plan']['accounts'][$account]['reason'] = $contract['reason'];
                    return $finish($state, 'blocked', $contract['reason']);
                }
                $gateway->assertAdditionContract($draft, $contract);
            }
            $quantity = DB::transaction(fn () => $this->lockedStockQuantity((int) $run->stock_master_id));
            $asset = $draft['images'][$channel] ?? null;
            if ($asset !== null && ! isset($state[$imageKey])) {
                try {
                    $bytes = $this->images->readForUpload($asset, $run->request_key);
                } catch (HttpExceptionInterface $e) {
                    if ($e->getStatusCode() !== 404) {
                        throw $e;
                    }
                    $lease->renew();
                    if (! $this->canCorrectAccount($run->id, $state, $account)) {
                        return $finish($state, 'blocked', "Gambar varian {$label} tidak tersedia.");
                    }
                    $state['correction'] = ['field' => 'images.'.$channel, 'resume' => $channel.'_preparing'];
                    $state['plan']['accounts'][$account]['status'] = 'blocked';
                    return $this->saveTarget($run, $state, $claim, 'blocked');
                }
                $assetInput = ['bytes' => $bytes, 'shop_id' => $identity['shop_id']];
                if (! $tiktok) {
                    $gateway->checkGitaSource($identity['shop_id'], $source['shop_id'], $source['product_id'],
                        $source['variant_id'], $draft['seller_sku'], $draft['verified_source']['variation_values']);
                }
                $upload = $tiktok ? $gateway->prepareUpload($assetInput) : $gateway->prepareUpload($account, $assetInput);
                $state[$marker] = now()->toISOString();
                $lease->renew();
                if (! $this->claimImageUpload($run, $state, $claim, $channel) || ! $claim->isOwnedByCurrentProcess()) {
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
                $plan = $tiktok ? $gateway->prepare($draft, $identity, $snapshot) : $gateway->prepare($account, $draft, $identity);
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
        } catch (MobileVariantCorrectionRequired $e) {
            $lease->renew();
            if (! $tiktok || ! $this->canCorrectAccount($run->id, $state, $account)) {
                return $finish($state, 'blocked', $e->getMessage());
            }
            $state['correction'] = ['field' => 'sku_measurements', 'fields' => $e->fields, 'resume' => 'tiktok_preparing'];
            $state['plan']['accounts'][$account]['status'] = 'blocked';
            return $this->saveTarget($run, $state, $claim, 'blocked');
        } catch (DomainException|\RuntimeException|HttpClientException $e) {
            if ($e instanceof QueryException || $e instanceof MarketplaceOperationBusy) {
                throw $e;
            }
            if ($readingCatalog && ! empty($state['queued_by_server'])
                && (! ($e instanceof DomainException) || $e instanceof MobileVariantIncompleteRead)
                && ($state['catalog_retries'][$channel] ?? 0) < 2) {
                $state['catalog_retries'][$channel] = ($state['catalog_retries'][$channel] ?? 0) + 1;
                $lease->renew();
                return $this->saveTarget($run, $state, $claim, $run->phase)
                    + ['step_notice' => "Pembacaan katalog {$label} terputus. Server akan memeriksa ulang."];
            }
            $state['plan']['accounts'][$account]['reason'] = $this->safeTargetSnapshotReason($account, $e)
                ?? 'Snapshot akun tidak lengkap.';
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
                'seller_sku' => $state['input']['seller_sku']])->whereRaw('is_active IS TRUE')->exists(), 409, 'Relasi sumber Agni berubah.');
    }

    private function saveTarget(stdClass $run, array $state, Lock $claim, string $phase): array
    {
        return DB::transaction(function () use ($run, $state, $claim, $phase) {
            $query = DB::table('mobile_variant_runs')->where('id', $run->id);
            $locked = $query->lockForUpdate()->firstOrFail();
            if ($locked->phase === $run->phase && $claim->isOwnedByCurrentProcess()) {
                $status = match (true) {
                    $phase === 'blocked' => 'blocked',
                    $phase === 'gita_mutating' && ($state['plan']['accounts'][self::ACCOUNT_KEYS[1]]['status'] ?? null) === 'submitted_unverified',
                    $phase === 'agni_mutating' && ($state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['status'] ?? null) === 'submitted_unverified' => 'submitted_unverified',
                    default => 'running',
                };
                $this->settleImageAttempt($run, $state);
                $query->update(['phase' => $phase, 'status' => $status, 'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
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
        $sequence = $state['tiktok_edit_sequence'] ?? 1;
        abort_unless(is_int($sequence) && $sequence >= 1 && $sequence <= 100, 409, 'Urutan percobaan TikTok tidak valid.');
        if (DB::transactionLevel() > 0 || ! $claim->isOwnedByCurrentProcess()
            || $state['tiktok_fingerprint'] !== hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR))) {
            return $this->snapshot($run);
        }
        $gateway = app(MobileVariantTiktokGateway::class);
        $attempts = app(MobileVariantAttemptService::class);
        $verify = fn () => $gateway->verify($plan);
        $previous = DB::table('mobile_variant_attempts')->where(['run_id' => $run->id, 'account_key' => $account,
            'mutation_kind' => 'partial_edit', 'sequence' => $sequence])->first();
        $coordinationLost = false;
        if ($previous !== null) {
            $result = $attempts->reconcile($run->id, $account, 'partial_edit', $sequence, $verify);
            // A worker can stop after durable proof but before linking. Confirm that proof is still current.
            if ($previous->outcome === 'verified') {
                $fresh = $verify();
                $stored = $result['result'];
                $sameVariant = isset($fresh['variant_id'], $stored['variant_id'], $fresh['product_id'])
                    && $fresh['variant_id'] === $stored['variant_id'] && $fresh['product_id'] === $plan['product_id']
                    && $fresh['product_id'] === ($stored['product_id'] ?? null);
                $outcome = match ($sameVariant ? ($fresh['status'] ?? null) : null) {
                    'verified' => 'verified', 'blocked' => 'rejected', default => 'submitted_unverified',
                };
                $result = ['outcome' => $outcome, 'result' => $sameVariant ? $fresh : []];
            }
        } elseif (($plan['action'] ?? null) === 'add' && ! isset($plan['addition_contract'])) {
            // Unsent plans from older workers may have copied arbitrary sibling measurements.
            $lease->renew();
            return $this->saveTarget($run, $state, $claim, 'tiktok_preparing');
        } else {
            $result = $attempts->dispatch($run->id, $account, 'partial_edit', $sequence,
                function () use ($run, $state, $plan, $gateway, $lease, $claim, &$coordinationLost) {
                    MobileVariantInterlock::assertDeletionTargetAvailable(self::ACCOUNT_KEYS[2], $plan['product_id'], $plan['shop_id']);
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
            $state['plan']['accounts'][$account]['reason_code'] = $result['outcome'] === 'rejected' ? 'marketplace_rejected' : 'preflight_blocked';
            $newRejection = $result['outcome'] === 'rejected' && $previous?->outcome === 'verified' ? $proof : null;
            return $this->finishTiktok($run, $state, $claim, 'blocked', 'Perubahan varian TikTok tidak dapat diterapkan.',
                rejectedReadback: $newRejection);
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

    private function finishTiktok(stdClass $run, array $state, Lock $claim, string $status, string $message,
        ?string $retryPhase = null, ?array $rejectedReadback = null): array
    {
        return DB::transaction(function () use ($run, $state, $claim, $status, $message, $retryPhase, $rejectedReadback) {
            $query = DB::table('mobile_variant_runs')->where('id', $run->id);
            $locked = $query->lockForUpdate()->firstOrFail();
            if ($locked->phase !== $run->phase || ! $claim->isOwnedByCurrentProcess()) {
                return $this->snapshot($locked);
            }
            if ($rejectedReadback !== null) {
                DB::table('mobile_variant_attempts')->where(['run_id' => $run->id, 'account_key' => self::ACCOUNT_KEYS[2],
                    'mutation_kind' => 'partial_edit', 'sequence' => $state['tiktok_edit_sequence'] ?? 1, 'outcome' => 'verified'])
                    ->update(['outcome' => 'rejected', 'result' => json_encode($rejectedReadback, JSON_THROW_ON_ERROR)]);
            }
            $accounts = &$state['plan']['accounts'];
            $accounts[self::ACCOUNT_KEYS[2]]['status'] = $status;
            $accounts[self::ACCOUNT_KEYS[2]]['message'] = $message;
            $terminal = true;
            foreach (self::ACCOUNT_KEYS as $account) {
                $terminal = $terminal && in_array($accounts[$account]['status'] ?? null, ['verified', 'skipped', 'blocked'], true);
            }
            $this->settleImageAttempt($run, $state, $status === 'blocked');
            $uncertain = DB::table('mobile_variant_attempts')->where('run_id', $run->id)
                ->where(fn ($q) => $q->whereNull('outcome')->orWhereNotIn('outcome', ['verified', 'rejected']))->exists();
            if ($terminal && ! $uncertain) {
                $this->releaseSource($run);
                $phase = 'completed';
                $statuses = array_column($accounts, 'status');
                $partial = in_array('blocked', $statuses, true)
                    || (! empty($state['queued_by_server']) && in_array('skipped', $statuses, true));
                $runStatus = $partial ? 'partial' : 'completed';
            } else {
                $phase = $retryPhase ?? 'awaiting_reconciliation';
                $runStatus = $status === 'under_review' ? 'under_review' : 'submitted_unverified';
            }
            $query->update(['phase' => $phase, 'status' => $runStatus,
                'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            if ($phase === 'completed') app(MobileVariantCatalogProjector::class)->project($run->id);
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
                'seller_sku' => $plan['seller_sku'], 'is_active' => DB::raw('TRUE'), 'created_at' => now(), 'updated_at' => now()]);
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
            $verified = app(MobileVariantShopeeGateway::class)->verify($account, $this->withGitaSource($plan, $state));
        } catch (MobileVariantIncompleteRead) {
            return $this->waitForShopeeReadback($run, $state, $claim, $account);
        } catch (DomainException) {
            $lease->renew();
            return $this->finishGita($run, $state, $claim, 'blocked', 'Identitas atau kontrak varian Gita tidak sesuai.');
        } catch (\RuntimeException|HttpClientException $e) {
            if ($e instanceof QueryException) {
                throw $e;
            }
            return $this->waitForShopeeReadback($run, $state, $claim, $account);
        }
        if (($verified['verified'] ?? false) !== true || $verified['product_id'] !== $plan['product_id']
            || $verified['variant_id'] !== $variant || $verified['seller_sku'] !== $plan['seller_sku']) {
            return $this->waitForShopeeReadback($run, $state, $claim, $account);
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

    private function withGitaSource(array $plan, array $state): array
    {
        $source = $state['plan']['source'] ?? [];
        return $plan + ['source_product_id' => $source['product_id'] ?? null, 'source_shop_id' => $source['shop_id'] ?? null,
            'source_variant_id' => $source['variant_id'] ?? null,
            'source_variation_values' => $state['agni_plan']['variation_values'] ?? $state['input']['variation_values'] ?? []];
    }

    private function waitForShopeeReadback(stdClass $run, array $state, Lock $claim, string $account): array
    {
        $state['plan']['accounts'][$account]['status'] = 'submitted_unverified';
        $state['plan']['accounts'][$account]['message'] = 'Menunggu verifikasi perubahan varian.';
        return $this->saveTarget($run, $state, $claim, $run->phase);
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
        $plan = $gita ? $this->withGitaSource($state['gita_plan'], $state) : $state['agni_plan'];
        $gateway = app(MobileVariantShopeeGateway::class);
        $attempts = app(MobileVariantAttemptService::class);
        $sequence = ! $gita && $kind === 'add_model' ? ($state['agni_repair_sequence'] ?? 1)
            : (! $gita && $kind === 'update_tier_variation' ? ($state['agni_tier_retry_sequence'] ?? 1) : 1);
        $verify = fn () => $gateway->verifyMutation($account, $plan, $kind);
        $exists = DB::table('mobile_variant_attempts')->where([
            'run_id' => $run->id, 'account_key' => $account, 'mutation_kind' => $kind, 'sequence' => $sequence,
        ])->exists();
        $coordinationLost = false;
        $retryableRead = false;
        $retryableReadException = null;
        $result = $exists
            ? $attempts->reconcile($run->id, $account, $kind, $sequence, $verify)
            : $attempts->dispatch($run->id, $account, $kind, $sequence,
                function () use ($gateway, $account, $plan, $kind, $lease, $claim, $run, $state, $gita, &$coordinationLost, &$retryableRead, &$retryableReadException) {
                    try {
                        if ($gita) MobileVariantInterlock::assertDeletionTargetAvailable($account, $plan['product_id'], $plan['shop_id']);
                        $send = $gateway->prepareSubmission($account, [...$plan, 'kind' => $kind]);
                    } catch (\Throwable $e) {
                        $retryableRead = ! $gita && $this->retryableAgniRead($e);
                        if ($retryableRead) $retryableReadException = $e;
                        throw $e;
                    }
                    try {
                        $lease->renew();
                        abort_unless($claim->isOwnedByCurrentProcess(), 409);
                    } catch (\Throwable $exception) {
                        $coordinationLost = true;
                        throw $exception;
                    }
                    DB::transaction(function () use ($run, $gita, $state, $account, $kind, $plan) {
                        if ($gita) {
                            $this->assertLinkedSource($run, $state);
                            $this->targetListing($run, $account, $plan);
                        }
                        if (in_array($kind, ['add_model', 'update_stock'], true)) {
                            $this->assertStockUnchanged($this->lockedStockQuantity((int) $run->stock_master_id), $plan['stock']);
                        }
                    });

                    return $send;
                }, $verify);

        if ($result['outcome'] === 'submitted_unverified') {
            $state['plan']['accounts'][$account]['status'] = 'submitted_unverified';
            $state['plan']['accounts'][$account]['message'] = $gita
                ? 'Menunggu verifikasi perubahan varian Gita.' : 'Menunggu verifikasi perubahan varian Agni.';
            $lease->renew();
            return $this->saveTarget($run, $state, $claim, $run->phase);
        }
        if ($result['outcome'] === 'not_sent' && ($coordinationLost || $retryableRead)) {
            return $retryableRead
                ? $this->retryableAgniSnapshot($run->id, $retryableReadException)
                : $this->show($run->id);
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
                $updates['status'] = 'running';
                if ($gita || ($state['plan']['accounts'][$account]['status'] ?? null) === 'submitted_unverified') {
                    $state['plan']['accounts'][$account]['status'] = 'running';
                    unset($state['plan']['accounts'][$account]['message']);
                }
                if (isset($result['result']['variant_id'])) {
                    $state[$channel.'_verified_variant_id'] = $result['result']['variant_id'];
                }
            } else {
                $state['plan']['accounts'][$account]['reason_code'] = $result['outcome'] === 'rejected' ? 'marketplace_rejected' : 'preflight_blocked';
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
                $this->releaseSource($run);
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

            return $this->waitForShopeeReadback($run, $state, $claim, $account);
        }
        if (($verified['verified'] ?? false) !== true || $verified['variant_id'] !== $variantId) {
            return $this->waitForShopeeReadback($run, $state, $claim, $account);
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
                    'phase' => 'gita_preparing', 'status' => 'running', 'state' => json_encode($state, JSON_THROW_ON_ERROR),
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
                if (isset($state['correction_revision'])) {
                    $this->revalidateAgniSource($gateway, $run, $state);
                }
                try {
                    $bytes = $this->images->readForUpload($assetId, $run->request_key);
                } catch (HttpExceptionInterface $e) {
                    if ($e->getStatusCode() !== 404) {
                        throw $e;
                    }
                    $state['correction'] = ['field' => 'images.agni', 'resume' => 'agni_submitting'];
                    abort(409, 'Gambar varian Agni tidak tersedia. Pilih kembali gambar varian.');
                }
                $upload = $gateway->prepareUpload(self::ACCOUNT_KEYS[0], ['bytes' => $bytes, 'shop_id' => $state['source_pin']['shop_id']]);
                $lease->renew();
                $state['agni_image_attempted_at'] = now()->toISOString();
                if (! $this->claimImageUpload($run, $state, $claim) || ! $claim->isOwnedByCurrentProcess()) {
                    return $this->show($run->id);
                }
                try {
                    $next['agni_image_id'] = $upload();
                } catch (DomainException|\RuntimeException|HttpClientException $e) {
                    if ($e instanceof QueryException) {
                        throw $e;
                    }
                    $message = self::AGNI_IMAGE_UNCONFIRMED;
                }
            } else {
                $identity = $this->revalidateAgniSource($gateway, $run, $state);
                $plan = $gateway->prepare(self::ACCOUNT_KEYS[0], $draft + [
                    'stock' => $quantity, 'image_id' => $state['agni_image_id'] ?? null,
                ], $identity, true);
                abort_if(isset($state['agni_repair_sequence']) && array_keys($plan['mutations']) !== ['add_model'],
                    409, 'Opsi varian Agni berubah. Periksa kembali produk sebelum mencoba lagi.');
                $tierApplied = false;
                if (isset($state['agni_tier_retry_sequence'])) {
                    $unchanged = $this->sameAgniTierRetryPlan($state['agni_plan'], $plan)
                        || (($state['agni_tier_image_correction'] ?? false) === true
                            && is_string($state['agni_image_id'] ?? null)
                            && $this->sameAgniTierImageCorrectionPlan($state['agni_plan'], $plan, $state['agni_image_id']));
                    $tierApplied = ! $unchanged && array_keys($plan['mutations']) === ['add_model']
                        && ($plan['mutations']['add_model'] ?? null) === ($state['agni_plan']['mutations']['add_model'] ?? null)
                        && ($gateway->verifyMutation(self::ACCOUNT_KEYS[0], $state['agni_plan'],
                            'update_tier_variation')['verified'] ?? false) === true;
                    abort_unless($unchanged || $tierApplied, 409,
                        'Opsi varian Agni berubah. Periksa kembali produk sebelum mencoba lagi.');
                }
                $next = [
                    'agni_plan' => $plan, 'agni_kinds' => array_keys($plan['mutations']), 'agni_cursor' => 0,
                    'agni_fingerprint' => hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)),
                ];
                if ($tierApplied) $next['agni_tier_verified_on_retry'] = true;
            }
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }
            $message = $e->getMessage();
        } catch (MobileVariantCorrectionRequired $e) {
            if ($e->fields === ['images.agni'] && ($this->canCorrectAgniTierImage($run, $state)
                || $this->canCorrectAccount($run->id, $state, self::ACCOUNT_KEYS[0]))) {
                $state['correction'] = ['field' => 'images.agni', 'resume' => 'agni_submitting'];
                $message = $e->getMessage();
            } else {
                $message = 'Data varian Agni tidak dapat dipastikan. Periksa kembali produk dan varian.';
            }
        } catch (DomainException|\RuntimeException|HttpClientException $e) {
            if ($e instanceof QueryException) {
                throw $e;
            }
            if ($this->retryableAgniRead($e)) {
                return $this->retryableAgniSnapshot($run->id, $e);
            }
            $message = 'Data varian Agni tidak dapat dipastikan. Periksa kembali produk dan varian.';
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
                if ($message === self::AGNI_IMAGE_UNCONFIRMED) {
                    $state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['status'] = 'submitted_unverified';
                } elseif (! isset($state['correction'])) {
                    if (isset($state['agni_repair_sequence']) || isset($state['agni_tier_retry_sequence'])) {
                        $state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['status'] = 'blocked';
                        $state['plan']['accounts'][self::ACCOUNT_KEYS[0]]['reason_code'] = 'preflight_blocked';
                    }
                    $this->releaseSource($run);
                }
            }
            $status = match ($message) {
                null => 'running', self::AGNI_IMAGE_UNCONFIRMED => 'submitted_unverified', default => 'blocked',
            };
            $this->settleImageAttempt($run, $state);
            $query->update(['phase' => $phase, 'status' => $status,
                'state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

            return $this->show($run->id);
        }, 3);
    }

    private function sameAgniTierRetryPlan(array $old, array $fresh): bool
    {
        foreach ([$old, $fresh] as $plan) {
            $models = $plan['mutations']['update_tier_variation']['model_list'] ?? null;
            $ids = $plan['existing_model_ids'] ?? null;
            if (! is_array($models) || ! array_is_list($models) || ! is_array($ids) || ! array_is_list($ids)) {
                return false;
            }
            foreach ($models as $model) {
                if (! is_array($model) || ! isset($model['model_id'])) return false;
            }
        }
        $sortModels = fn (array &$plan) => usort($plan['mutations']['update_tier_variation']['model_list'],
            fn (array $left, array $right) => strcmp((string) $left['model_id'], (string) $right['model_id']));
        $sortModels($old);
        $sortModels($fresh);
        sort($old['existing_model_ids'], SORT_STRING);
        sort($fresh['existing_model_ids'], SORT_STRING);

        return $old === $fresh;
    }

    private function sameAgniTierImageCorrectionPlan(array $old, array $fresh, string $imageId): bool
    {
        if (($old['image_id'] ?? null) !== null || ($fresh['image_id'] ?? null) !== $imageId
            || ($fresh['image_tier'] ?? null) !== 0) return false;
        $key = $old['tier_before']['tier_key'] ?? null;
        $list = match ($key) {
            'standardise_tier_variation' => 'variation_option_list',
            'tier_variation' => 'option_list',
            default => null,
        };
        $index = $old['mutations']['add_model']['model_list'][0]['tier_index'][0] ?? null;
        if ($list === null || ! is_int($index) || $index < 0) return false;
        $before = $old['mutations']['update_tier_variation'][$key][0][$list][$index] ?? null;
        $after = $fresh['mutations']['update_tier_variation'][$key][0][$list][$index] ?? null;
        if (! is_array($before) || ! is_array($after)) return false;
        if ($key === 'standardise_tier_variation') {
            if (isset($before['image_id']) || ($after['image_id'] ?? null) !== $imageId) return false;
            unset($fresh['mutations']['update_tier_variation'][$key][0][$list][$index]['image_id']);
        } else {
            if (isset($before['image']) || ($after['image']['image_id'] ?? null) !== $imageId) return false;
            unset($fresh['mutations']['update_tier_variation'][$key][0][$list][$index]['image']);
        }
        $fresh['image_id'] = null;
        $fresh['image_tier'] = null;

        return $this->sameAgniTierRetryPlan($old, $fresh);
    }

    private function retryableAgniRead(\Throwable $exception): bool
    {
        return $exception instanceof MobileVariantIncompleteRead || $exception instanceof HttpClientException
            || ($exception instanceof \RuntimeException && ! $exception instanceof HttpExceptionInterface && ! $exception instanceof QueryException);
    }

    private function retryableAgniSnapshot(string $runId, ?\Throwable $exception): array
    {
        $waiting = $this->show($runId);
        if ($exception instanceof MarketplaceTokenExpired) {
            $waiting['step_notice'] = 'Token Shopee Agni kedaluwarsa. Segarkan token di Akun Marketplace, lalu lanjutkan proses.';
        }

        return $waiting;
    }

    private function claimImageUpload(stdClass $run, array $state, Lock $claim, string $channel = 'agni'): bool
    {
        if (DB::transactionLevel() > 0) {
            return false;
        }

        return DB::transaction(function () use ($run, $state, $claim, $channel) {
            $query = DB::table('mobile_variant_runs')->where('id', $run->id);
            $locked = $query->lockForUpdate()->firstOrFail();
            $current = json_decode($locked->state, true, flags: JSON_THROW_ON_ERROR);
            $key = $this->imageAttemptKey($run->id, $channel);
            if ($locked->phase !== $run->phase || isset($current[$channel.'_image_attempted_at'])
                || ! $claim->isOwnedByCurrentProcess() || DB::table('mobile_variant_attempts')->where($key)->exists()) {
                return false;
            }
            DB::table('mobile_variant_attempts')->insert($key + [
                'id' => (string) Str::uuid(), 'attempted_at' => now(), 'outcome' => 'attempted',
            ]);
            $query->update(['state' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

            return true;
        }, 3);
    }

    private function imageAttemptKey(string $runId, string $channel): array
    {
        $account = match ($channel) {
            'agni' => self::ACCOUNT_KEYS[0], 'gita' => self::ACCOUNT_KEYS[1], 'tiktok' => self::ACCOUNT_KEYS[2],
        };
        return ['run_id' => $runId, 'account_key' => $account, 'mutation_kind' => 'upload_image', 'sequence' => 1];
    }

    // Commit the receipt or uncertainty in the same transaction as the account's state transition.
    private function settleImageAttempt(stdClass $run, array $state, bool $rejected = false): void
    {
        $channel = match ($run->phase) {
            'agni_submitting' => 'agni', 'gita_preparing' => 'gita', 'tiktok_preparing' => 'tiktok', default => null,
        };
        if ($channel === null || ! isset($state[$channel.'_image_attempted_at'])) {
            return;
        }
        $outcome = isset($state[$channel.'_image_id']) ? 'verified' : ($rejected ? 'rejected' : 'submitted_unverified');
        DB::table('mobile_variant_attempts')->where($this->imageAttemptKey($run->id, $channel))
            ->where('outcome', 'attempted')->update(['outcome' => $outcome]);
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
        $targetReasons = [];
        foreach (self::ACCOUNT_KEYS as $key) {
            $budget = new MobileVariantScanBudget($key === self::ACCOUNT_KEYS[2] ? 360 : 180);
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
                } elseif (($reason = $this->safeTargetSnapshotReason($key, $e)) !== null) {
                    $targetReasons[$key] = $reason;
                }
            }
        }

        $plan = app(MobileVariantIdentity::class)->prepare($draft, $snapshots);
        foreach ($expired as $key) {
            $plan['accounts'][$key]['reason'] = MobileVariantScanBudget::EXHAUSTED;
        }
        foreach ($targetReasons as $key => $reason) {
            $plan['accounts'][$key]['reason'] = $reason;
        }
        $plan['source'] = $plan['accounts'][self::ACCOUNT_KEYS[0]];
        $plan['source_variant'] = $draft['operation'] === 'edit'
            ? collect($snapshots[self::ACCOUNT_KEYS[0]]['variants'] ?? [])
                ->first(fn (array $variant) => (string) $variant['id'] === $draft['source_variant_id'])
            : null;

        return $plan;
    }

    private function safeTargetSnapshotReason(string $key, \Throwable $error): ?string
    {
        if (! $error instanceof DomainException) return null;
        return match ([$key, $error->getMessage()]) {
            [self::ACCOUNT_KEYS[1], 'Produk Gita yang terkait telah dihapus.'] => 'Produk Gita yang terkait telah dihapus.',
            [self::ACCOUNT_KEYS[2], 'Kontrak paket SKU TikTok tidak valid.'] => 'Kontrak paket SKU TikTok tidak valid.',
            default => null,
        };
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

    private function publicAccounts(array $state): array
    {
        $accounts = [];
        foreach (self::ACCOUNT_KEYS as $key) {
            $row = $state['plan']['accounts'][$key] ?? null;
            if (! is_array($row)) {
                continue;
            }
            $public = ['account_key' => $key];
            foreach (['shop_id', 'product_id', 'variant_id'] as $field) {
                if (array_key_exists($field, $row)) {
                    $id = $row[$field];
                    $public[$field] = is_string($id) && preg_match('/^[0-9]{1,64}$/D', $id) ? $id : null;
                }
            }
            if (in_array($row['action'] ?? null, ['add', 'edit', 'skip', 'blocked'], true)) {
                $public['action'] = $row['action'];
            }
            if (in_array($row['status'] ?? null, ['running', 'blocked', 'verified', 'skipped', 'submitted_unverified', 'under_review'], true)) {
                $public['status'] = $row['status'];
            }
            if (isset($row['seller_sku']) && $row['seller_sku'] === ($state['input']['seller_sku'] ?? null)
                && is_string($row['seller_sku']) && preg_match('/^[\pL\pN ._-]{1,255}$/uD', $row['seller_sku'])) {
                $public['seller_sku'] = $row['seller_sku'];
            }
            if (array_key_exists('reason', $row)) {
                $public['reason'] = in_array($row['reason'], [null, MobileVariantScanBudget::EXHAUSTED,
                    'Snapshot akun tidak lengkap.', 'Relasi produk tidak sesuai.', 'Pemilik stok varian sumber tidak ditemukan.',
                    'Produk Gita yang terkait telah dihapus.', 'Kontrak paket SKU TikTok tidak valid.',
                    'ID varian ambigu.', 'Kombinasi variasi sudah digunakan.', 'Identitas varian tidak sesuai.',
                    'SKU sudah digunakan.', 'SKU dimiliki varian lain.', 'Produk varian tidak diketahui.',
                    'Produk tujuan tidak ditemukan.', 'Relasi varian dimiliki stok lain.', self::AGNI_STOCK_CHANGED,
                    'Opsi varian Agni berubah. Periksa kembali produk sebelum mencoba lagi.',
                    MobileVariantTiktokGateway::UNSUPPORTED_PRESALE], true)
                    ? $row['reason'] : 'Periksa kembali data varian toko.';
            }
            if (($public['status'] ?? null) === 'blocked' && in_array($row['reason_code'] ?? null, ['marketplace_rejected', 'preflight_blocked'], true)) {
                $public['reason_code'] = $row['reason_code'];
            }
            if (isset($row['message'])) {
                $public['message'] = match ($public['status'] ?? null) {
                    'under_review' => 'Perubahan varian sedang ditinjau TikTok.',
                    'submitted_unverified' => 'Menunggu verifikasi perubahan varian.',
                    'verified' => 'Varian telah diverifikasi.',
                    'skipped' => 'Produk tujuan tidak ditemukan.',
                    'blocked' => ($public['reason_code'] ?? null) === 'marketplace_rejected' ? 'Marketplace menolak perubahan varian.' : 'Periksa kembali data varian toko.',
                    default => 'Varian sedang diproses.',
                };
            }
            $accounts[$key] = $public;
        }
        return $accounts;
    }

    private function publicProgress(stdClass $run, array $state, array $accounts): array
    {
        $progress = [['account' => null, 'step' => 'draft', 'status' => 'verified', 'message' => 'Draf varian dibuat.']];
        foreach (self::ACCOUNT_KEYS as $key) {
            $account = $accounts[$key] ?? null;
            if (($account['action'] ?? null) !== 'blocked') continue;
            $reason = $account['reason'] ?? 'Identitas akun belum dapat dipastikan.';
            $progress[] = ['account' => $key, 'step' => 'account_snapshot', 'status' => 'blocked',
                'message' => 'Pemeriksaan akun tertahan: '.$reason.' Belum ada perubahan yang dikirim.'];
        }
        if (isset($run->stock_master_id)) {
            $progress[] = ['account' => null, 'step' => 'stock_recording', 'status' => 'verified',
                'message' => $run->operation === 'add' ? 'Stok awal tercatat di Stock Master.'
                    : 'Varian memakai stok yang sudah ada di Stock Master.'];
        }
        $steps = [
            'upload_image' => 'Unggah foto varian', 'update_tier_variation' => 'Perbarui pilihan variasi',
            'add_model' => 'Tambah model varian', 'update_model' => 'Ubah model varian',
            'update_price' => 'Ubah harga varian', 'update_stock' => 'Ubah stok varian',
            'partial_edit' => 'Ubah varian TikTok',
        ];
        $accountsWithAttempts = [];
        $accountsWithRejection = [];
        $attempts = DB::table('mobile_variant_attempts')->where('run_id', $run->id)
            ->orderBy('attempted_at')->orderBy('sequence')->orderBy('id')
            ->get(['account_key', 'mutation_kind', 'sequence', 'outcome', 'result']);
        foreach (self::ACCOUNT_KEYS as $key) {
            foreach ($attempts as $attempt) {
                if ($attempt->account_key !== $key || ! isset($steps[$attempt->mutation_kind])) continue;
                $accountsWithAttempts[$key] = true;
                $status = match ($attempt->outcome) {
                    'verified' => 'verified', 'rejected' => 'rejected',
                    'submitted_unverified', 'attempted', null => 'submitted_unverified',
                    default => 'blocked',
                };
                if (in_array($status, ['rejected', 'blocked'], true)) $accountsWithRejection[$key] = true;
                $safeError = null;
                if ($status === 'rejected' && str_starts_with($key, 'shopee-')) {
                    $result = json_decode($attempt->result ?? '{}', true);
                    $reason = is_array($result) ? ($result['reason'] ?? null) : null;
                    if (is_string($reason) && preg_match('/^Shopee menolak '.preg_quote($attempt->mutation_kind, '/').
                        ' \(kode ([a-z][a-z0-9_-]{1,31}\.[a-z0-9_.-]{1,79}), HTTP ([1-4][0-9]{2})\)\.$/D', $reason, $matches)) {
                        $safeError = ' (kode '.$matches[1].', HTTP '.$matches[2].')';
                    }
                }
                $sequence = $attempt->sequence > 1 ? ' (percobaan '.$attempt->sequence.')' : '';
                $message = $steps[$attempt->mutation_kind].$sequence.match ($status) {
                    'verified' => ' — terverifikasi.',
                    'rejected' => ' — ditolak marketplace'.($safeError ?? '; alasan rinci respons lama tidak tersedia').'.',
                    'submitted_unverified' => ' — hasil belum pasti, periksa status.',
                    default => ' — perlu diperiksa.',
                };
                $progress[] = ['account' => $key, 'step' => $attempt->mutation_kind,
                    'status' => $status, 'message' => $message];
            }
            $account = $accounts[$key] ?? null;
            if ($account === null || ($account['action'] ?? null) === 'blocked') continue;
            $status = $account['status'] ?? null;
            if ($status === 'blocked' && (! isset($accountsWithRejection[$key])
                || ($account['reason_code'] ?? null) === 'preflight_blocked')) {
                $reason = $account['reason'] ?? 'Periksa kembali data varian toko.';
                $progress[] = ['account' => $key, 'step' => 'account_result', 'status' => 'blocked',
                    'message' => 'Proses varian tertahan: '.$reason];
            } elseif ($status === 'skipped' && ! isset($accountsWithAttempts[$key])) {
                $progress[] = ['account' => $key, 'step' => 'account_result', 'status' => 'skipped',
                    'message' => 'Produk tujuan dilewati; tidak ada perubahan yang dikirim.'];
            } elseif ($status === 'verified' && ! isset($accountsWithAttempts[$key])) {
                $progress[] = ['account' => $key, 'step' => 'account_result', 'status' => 'verified',
                    'message' => 'Varian telah diverifikasi.'];
            }
        }

        return $progress;
    }

    private function snapshot(stdClass $run): array
    {
        $state = json_decode($run->state, true, flags: JSON_THROW_ON_ERROR);
        $field = $this->correctionField($run, $state);
        $accounts = $this->publicAccounts($state);
        $canRetrySource = $this->canRetrySourcePreparation($run, $state);
        $busyTierSequence = $this->busyAgniTierRetrySequence($run, $state);
        $canRetryBusyTier = $busyTierSequence !== null;
        $canRepairAgni = $this->agniModelRepairSequence($run, $state) !== null;
        $canAmendAgni = $this->agniModelRepairSequence($run, $state, true) !== null;
        $message = match (true) {
            $field === 'seller_sku' && ($state['message'] ?? null) === 'SKU telah dimiliki stok lain.'
                => 'SKU penjual sudah dipakai produk lain di Stock Master. Isi SKU yang unik.',
            $field === 'seller_sku' => 'Periksa kembali SKU varian.',
            $field === 'variation_values' => 'Periksa kembali kombinasi variasi.',
            $field === 'sku_measurements' => 'Lengkapi ukuran paket untuk SKU TikTok baru.',
            $field === 'images.agni' && ($state['message'] ?? null) === 'Foto opsi varian Shopee perlu diunggah.'
                => 'Unggah foto untuk opsi warna baru Shopee Agni, lalu simpan koreksi.',
            $field !== null => 'Pilih kembali gambar varian untuk toko ini.',
            $canRetrySource => 'Pemeriksaan katalog Agni belum lengkap. Periksa ulang katalog Agni.',
            $canRetryBusyTier && $busyTierSequence > 2
                => 'Shopee masih menolak setelah dua percobaan. Periksa produk di Seller Centre, lalu coba lagi saat siap.',
            $canRetryBusyTier => 'Shopee sedang sibuk memperbarui pilihan variasi. Periksa ulang katalog Agni lalu coba lagi.',
            ($state['message'] ?? null) === self::AGNI_IMAGE_UNCONFIRMED => self::AGNI_IMAGE_UNCONFIRMED,
            $run->status === 'under_review' => 'Perubahan varian sedang ditinjau TikTok.',
            $run->status === 'submitted_unverified' => 'Menunggu verifikasi perubahan varian.',
            ($accounts[self::ACCOUNT_KEYS[0]]['reason_code'] ?? null) === 'marketplace_rejected' => 'Shopee menolak perubahan varian Agni.',
            ($state['message'] ?? null) === self::AGNI_STOCK_CHANGED => self::AGNI_STOCK_CHANGED,
            $run->phase === 'blocked' => 'Periksa kembali data produk dan varian.',
            default => null,
        };
        return [
            'run_id' => $run->id,
            ...$this->queueInfo($run, $state),
            'can_cancel_draft' => $this->canCancelDraft($run, $state),
            'status' => in_array($run->status, ['cancelled', 'queued', 'draft', 'running', 'blocked', 'partial', 'completed',
                'under_review', 'submitted_unverified'], true) ? $run->status : 'blocked',
            'phase' => in_array($run->phase, ['cancelled', 'queued', 'prepare', 'stock_recording', 'agni_submitting', 'agni_planning',
                'agni_mutating', 'gita_preparing', 'gita_planning', 'gita_mutating', 'tiktok_preparing', 'tiktok_planning',
                'tiktok_mutating', 'awaiting_reconciliation', 'completed', 'blocked'], true) ? $run->phase : 'blocked',
            'source_product_id' => $run->source_product_id,
            'source_variant_id' => $run->source_variant_id,
            'operation' => $run->operation,
            'stock_master_id' => isset($run->stock_master_id) ? (int) $run->stock_master_id : null,
            'can_retry_agni' => $canRetrySource || $canRetryBusyTier || $this->canRetryAgni($run, $state),
            'can_repair_agni' => $canRepairAgni,
            'can_amend_agni' => $canAmendAgni,
            'can_pause_for_deletion' => MobileVariantInterlock::canPauseForDeletion($run, $state),
            'agni_amendment_submitted' => ($state['agni_amendment_confirmed'] ?? false) === true,
            'agni_repair' => $canRepairAgni || $canAmendAgni
                ? ['price' => $state['input']['prices']['agni'], 'sku_weight' => $state['input']['sku_weight'] ?? null] : null,
            'progress' => $this->publicProgress($run, $state, $accounts),
            'required_fields' => $field === 'sku_measurements' ? $state['correction']['fields'] : ($field === null ? [] : [$field]),
            'accounts' => $accounts ?: (object) [],
            'message' => $message ?? match ($run->phase) {
                'cancelled' => 'Draf varian dibatalkan.',
                'queued' => 'Varian tersimpan di server dan masuk antrean.',
                'stock_recording' => 'Identitas varian telah diperiksa.',
                'agni_submitting' => isset($state['agni_image_attempted_at']) ? self::AGNI_IMAGE_UNCONFIRMED : 'Stok varian siap.',
                'agni_planning' => isset($state['agni_tier_retry_sequence'])
                    ? 'Katalog Agni akan diperiksa ulang sebelum mencoba pilihan variasi.'
                    : 'Gambar varian Agni telah diunggah.',
                'agni_mutating' => 'Rencana perubahan varian Agni siap.',
                'gita_preparing' => 'Varian Agni telah diverifikasi dan stok terhubung.',
                'tiktok_preparing', 'tiktok_planning' => 'Data varian TikTok sedang diperiksa.',
                'gita_planning', 'gita_mutating' => 'Perubahan varian Gita sedang diproses.',
                'tiktok_mutating', 'awaiting_reconciliation' => 'Perubahan varian siap diverifikasi.',
                'completed' => 'Proses varian selesai. Periksa hasil setiap toko.',
                default => 'Draf varian tersimpan.',
            },
        ];
    }
}
