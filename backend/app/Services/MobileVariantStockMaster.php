<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class MobileVariantStockMaster
{
    public function assertReady(array $plan): void
    {
        abort_unless(($plan['source']['action'] ?? null) === $plan['operation'], 409, 'Identitas sumber belum pasti.');
        foreach ($plan['accounts'] as $account) {
            abort_if($account['action'] === 'blocked', 409, $account['reason'] ?? 'Identitas belum pasti.');
        }
        $id = $plan['stock_master_id'] ?? null;
        $conflicts = DB::table('stock_master')->where(function ($query) use ($plan) {
            $query->where('internal_sku', $plan['seller_sku'])->orWhere('shopee_seller_sku', $plan['seller_sku']);
        });
        if ($plan['operation'] === 'edit') {
            abort_unless($id && DB::table('stock_master')->where('id', $id)->lockForUpdate()->first(), 409, 'Pemilik stok tidak ditemukan.');
            $conflicts->where('id', '<>', $id);
        }
        abort_if($conflicts->exists(), 409, 'SKU telah dimiliki stok lain.');
    }

    public function recordInitialStock(string $runId, array $plan): int
    {
        return DB::transaction(function () use ($runId, $plan) {
            $run = $this->lockedRun($runId, $plan);
            if ($run->stock_master_id !== null) {
                return (int) $run->stock_master_id;
            }
            $this->assertReady($plan);
            $id = $plan['stock_master_id'] ?? null;
            if ($plan['operation'] === 'add') {
                $qty = $plan['initial_stock'];
                $id = DB::table('stock_master')->insertGetId([
                    'internal_sku' => $plan['seller_sku'], 'stock_qty' => $qty,
                    'product_name' => $plan['product_name'], 'variant_name' => $plan['variant_name'],
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($qty > 0) {
                    DB::table('stock_adjustments')->insert([
                        'stock_master_id' => $id, 'delta' => $qty, 'before_quantity' => 0,
                        'after_quantity' => $qty, 'reason' => 'receiving', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            DB::table('mobile_variant_runs')->where('id', $runId)->update(['stock_master_id' => $id, 'updated_at' => now()]);

            return (int) $id;
        }, 3);
    }

    public function linkVerifiedAgni(string $runId, array $plan, array $verified): int
    {
        return DB::transaction(function () use ($runId, $plan, $verified) {
            $run = $this->lockedRun($runId, $plan);
            $id = $run->stock_master_id;
            $product = (string) ($verified['product_id'] ?? '');
            $variant = (string) ($verified['variant_id'] ?? '');
            abort_unless($id && $product === (string) $run->source_product_id && ctype_digit($variant)
                && $verified['seller_sku'] === $plan['seller_sku']
                && ($run->operation === 'add' || $variant === (string) $run->source_variant_id), 409, 'Verifikasi Agni tidak sesuai.');
            $stock = DB::table('stock_master')->where('id', $id);
            abort_unless($stock->lockForUpdate()->first(), 409, 'Pemilik stok tidak ditemukan.');
            $account = MobileVariantRunService::ACCOUNT_KEYS[0];
            $listing = DB::table('marketplace_listings')->where('stock_master_id', $id)->where('account_key', $account);
            $existing = $listing->lockForUpdate()->first();
            abort_if($existing && ((string) $existing->remote_product_id !== $product
                || (string) $existing->remote_variant_id !== $variant), 409, 'Relasi Agni berubah.');
            abort_if(! $existing && $run->operation === 'edit', 409, 'Relasi Agni tidak ditemukan.');
            $values = ['seller_sku' => $plan['seller_sku'], 'updated_at' => now()];
            if ($existing) {
                $listing->update($values);
            } else {
                DB::table('marketplace_listings')->insert($values + ['stock_master_id' => $id, 'account_key' => $account,
                    'channel' => 'shopee', 'remote_product_id' => $product, 'remote_variant_id' => $variant,
                    'remote_identity_hash' => hash('sha256', json_encode(['shopee', $product, $variant], JSON_THROW_ON_ERROR)),
                    'is_active' => true, 'created_at' => now()]);
            }
            $stock->update(['internal_sku' => $plan['seller_sku'], 'shopee_seller_sku' => $plan['seller_sku'],
                'shopee_product_id' => $product, 'shopee_sku' => $variant, 'updated_at' => now()]);

            return (int) $id;
        }, 3);
    }

    private function lockedRun(string $id, array $plan): object
    {
        $row = DB::table('mobile_variant_runs')->where('id', $id)->lockForUpdate()->first();
        abort_unless($row, 404);
        $input = json_decode($row->state, true, flags: JSON_THROW_ON_ERROR)['input'];
        foreach (['request_key', 'operation', 'source_product_id', 'source_variant_id', 'seller_sku', 'initial_stock'] as $key) {
            if (array_key_exists($key, $input)) {
                abort_unless($input[$key] === ($plan[$key] ?? null), 409, 'Rencana berbeda dari draf.');
            }
        }

        return $row;
    }
}
