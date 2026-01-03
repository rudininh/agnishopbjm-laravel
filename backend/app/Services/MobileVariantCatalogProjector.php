<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Copies only verified mobile variant identities into the saved display catalogs. */
class MobileVariantCatalogProjector
{
    private const CHANNELS = [
        'shopee-agnishopbjm' => 'agni',
        'shopee-gitacollectionbjm' => 'gita',
        'tiktok-agnishopbjm' => 'tiktok',
    ];

    public function project(string $runId): void
    {
        DB::transaction(function () use ($runId): void {
            $run = DB::table('mobile_variant_runs')->where('id', $runId)->lockForUpdate()->first();
            if (! $run || $run->phase !== 'completed' || ! in_array($run->status, ['completed', 'partial'], true)
                || ! $run->stock_master_id) return;

            $state = json_decode($run->state, true, flags: JSON_THROW_ON_ERROR);
            $input = $state['input'] ?? [];
            $sku = $input['seller_sku'] ?? null;
            $name = trim((string) ($state['plan']['variant_name'] ?? ''));
            if (! is_string($sku) || trim($sku) === '' || $name === '') return;

            $stock = DB::table('stock_master')->where('id', $run->stock_master_id)->first(['stock_qty']);
            if (! $stock) return;
            foreach (self::CHANNELS as $account => $channel) {
                if (($state['plan']['accounts'][$account]['status'] ?? null) !== 'verified') continue;
                $plan = $state[$channel.'_plan'] ?? null;
                if (! is_array($plan) || ($plan['account_key'] ?? null) !== $account
                    || ($plan['seller_sku'] ?? null) !== $sku || (int) ($plan['stock'] ?? -1) !== (int) $stock->stock_qty) continue;
                $productId = (string) ($plan['product_id'] ?? '');
                if ($productId === '' || ! ctype_digit($productId)) continue;
                $listing = DB::table('marketplace_listings')->where('stock_master_id', $run->stock_master_id)
                    ->where('account_key', $account)->where('remote_product_id', $productId)
                    ->where('seller_sku', $sku)->whereRaw('is_active = true')->first(['remote_variant_id']);
                $variantId = (string) ($listing->remote_variant_id ?? '');
                if ($variantId === '' || ! ctype_digit($variantId)) continue;

                $price = $channel === 'tiktok' ? ($input['prices']['tiktok'] ?? null) : ($plan['price'] ?? null);
                if (! is_numeric($price) || (int) $price <= 0) continue;
                if ($channel === 'tiktok') {
                    $this->tiktok($productId, $variantId, $sku, $name, (int) $price, (int) $stock->stock_qty);
                } else {
                    $verifiedId = (string) ($state[$channel.'_verified_variant_id'] ?? $plan['variant_id'] ?? '');
                    $imageId = $verifiedId === $variantId ? ($plan['image_id'] ?? null) : null;
                    $this->shopee($productId, $variantId, (string) ($plan['shop_id'] ?? ''),
                        $sku, $name, (int) $price, (int) $stock->stock_qty, is_string($imageId) ? $imageId : null);
                }
            }
        }, 3);
    }

    private function shopee(string $productId, string $variantId, string $shopId,
        string $sku, string $name, int $price, int $stock, ?string $imageId): void
    {
        if (! Schema::hasTable('shopee_product') || ! Schema::hasTable('shopee_product_model')) return;
        $product = DB::table('shopee_product')->where('item_id', $productId)->where('shop_id', $shopId)->first();
        if (! $product) return;
        if (DB::table('shopee_product_model')->where('model_id', $variantId)->where('item_id', '<>', $productId)->exists()
            || DB::table('shopee_product_model')->where('item_id', $productId)->where('model_sku', $sku)
                ->where('model_id', '<>', $variantId)->exists()) return;

        $values = ['name' => $name, 'model_sku' => $sku, 'price' => $price, 'stock' => $stock, 'updated_at' => now()];
        if (Schema::hasColumn('shopee_product_model', 'original_price')) $values['original_price'] = $price;
        if (Schema::hasColumn('shopee_product_model', 'is_active')) $values['is_active'] = DB::raw('TRUE');
        DB::table('shopee_product_model')->updateOrInsert(
            ['item_id' => $productId, 'model_id' => $variantId],
            $values + ['created_at' => now()],
        );
        if ($imageId !== null && preg_match('/\A[A-Za-z0-9_-]{1,180}\z/', $imageId)
            && Schema::hasTable('shopee_product_image')) {
            $images = DB::table('shopee_product_image')->where('item_id', $productId)->where('model_id', $variantId);
            if (!(clone $images)->whereNotNull('image_url')->where('image_url', '<>', '')->exists()) {
                $images->updateOrInsert(['item_id' => $productId, 'model_id' => $variantId], [
                    'image_url' => 'https://down-id.img.susercontent.com/file/'.$imageId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        DB::table('shopee_product')->where('item_id', $productId)->where('shop_id', $shopId)->update(['updated_at' => now()]);
    }

    private function tiktok(string $productId, string $variantId, string $sku,
        string $name, int $price, int $stock): void
    {
        if (! Schema::hasTable('tiktok_products')) return;
        $query = DB::table('tiktok_products')->where('product_id', $productId);
        if (Schema::hasColumn('tiktok_products', 'account_key')) $query->where('account_key', 'tiktok-agnishopbjm');
        $parent = $query->first(['product_name']);
        if (! $parent || DB::table('tiktok_products')->where('sku_id', $variantId)->where('product_id', '<>', $productId)->exists()
            || (clone $query)->where('seller_sku', $sku)->where('sku_id', '<>', $variantId)->exists()) return;

        $values = ['sku_name' => $name, 'seller_sku' => $sku, 'price' => $price,
            'stock_qty' => $stock, 'updated_at' => now()];
        if (Schema::hasColumn('tiktok_products', 'is_active')) $values['is_active'] = DB::raw('TRUE');
        if (Schema::hasColumn('tiktok_products', 'account_key')) $values['account_key'] = 'tiktok-agnishopbjm';
        DB::table('tiktok_products')->updateOrInsert(
            ['product_id' => $productId, 'sku_id' => $variantId],
            $values + ['product_name' => $parent->product_name, 'created_at' => now()],
        );
    }
}
