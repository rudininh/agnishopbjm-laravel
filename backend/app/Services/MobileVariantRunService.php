<?php

namespace App\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

class MobileVariantRunService
{
    public const ACCOUNT_KEYS = ['shopee-agnishopbjm', 'shopee-gitacollectionbjm', 'tiktok-agnishopbjm'];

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
        return [
            'run_id' => $run->id,
            'status' => $run->status,
            'phase' => $run->phase,
            'source_product_id' => $run->source_product_id,
            'source_variant_id' => $run->source_variant_id,
            'operation' => $run->operation,
            'stock_master_id' => isset($run->stock_master_id) ? (int) $run->stock_master_id : null,
            'required_fields' => [],
            'accounts' => (object) [],
            'message' => 'Draf varian tersimpan.',
        ];
    }
}
