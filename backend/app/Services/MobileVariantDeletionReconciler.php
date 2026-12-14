<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MobileVariantDeletionReconciler
{
    public function markVerified(string $accountKey, string $productId, string $variantId, int $stockMasterId, ?string $shopId = null): void
    {
        DB::transaction(function () use ($accountKey, $productId, $variantId, $stockMasterId, $shopId): void {
            DB::table('marketplace_listings')->where([
                'account_key' => $accountKey, 'remote_product_id' => $productId,
                'remote_variant_id' => $variantId, 'stock_master_id' => $stockMasterId,
            ])->update(['is_active' => DB::raw('FALSE'), 'updated_at' => now()]);

            $mapping = DB::table('sku_mappings')->where('stock_master_id', $stockMasterId);
            if ($accountKey === 'tiktok-agnishopbjm') {
                $this->clearLegacyStockReference('tiktok', $stockMasterId, $productId, $variantId);
                $mapping->where('tiktok_product_id', $productId)->where('tiktok_sku_id', $variantId)
                    ->update(['tiktok_product_id' => null, 'tiktok_sku_id' => null, 'tiktok_sku_name' => null, 'updated_at' => now()]);
                if (Schema::hasTable('tiktok_products')) {
                    $cache = DB::table('tiktok_products')->where('product_id', $productId)->where('sku_id', $variantId);
                    if (Schema::hasColumn('tiktok_products', 'account_key')) $cache->where('account_key', $accountKey);
                    $cache->update(['is_active' => DB::raw('FALSE'), 'updated_at' => now()]);
                }
                return;
            }

            if ($accountKey === 'shopee-agnishopbjm') {
                $this->clearLegacyStockReference('shopee', $stockMasterId, $productId, $variantId);
                $mapping->where('shopee_item_id', $productId)->where('shopee_model_id', $variantId)
                    ->update(['shopee_item_id' => null, 'shopee_model_id' => null, 'updated_at' => now()]);
            }
            if ($shopId !== null && Schema::hasTable('shopee_product') && Schema::hasTable('shopee_product_model')
                && DB::table('shopee_product')->where('shop_id', $shopId)->where('item_id', $productId)->exists()) {
                DB::table('shopee_product_model')->where('item_id', $productId)->where('model_id', $variantId)->delete();
            }
        });
    }

    private function clearLegacyStockReference(string $channel, int $stockMasterId, string $productId, string $variantId): void
    {
        $product = $channel.'_product_id';
        $variant = $channel.'_sku';
        if (Schema::hasColumns('stock_master', [$product, $variant])) {
            DB::table('stock_master')->where(['id' => $stockMasterId, $product => $productId, $variant => $variantId])
                ->update([$product => null, $variant => null, 'updated_at' => now()]);
        }
    }
}
