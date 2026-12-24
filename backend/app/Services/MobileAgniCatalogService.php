<?php

namespace App\Services;

use DomainException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MobileAgniCatalogService
{
    private const SOURCE = 'shopee-agnishopbjm';
    private const TIKTOK = 'tiktok-agnishopbjm';
    private const GITA = 'shopee-gitacollectionbjm';

    public function sourceShopId(): ?string
    {
        return $this->shopId(self::SOURCE);
    }

    private function shopId(string $account): ?string
    {
        $shops = DB::table('shopee_tokens')
            ->where('account_key', $account)
            ->whereRaw('is_active = true')
            ->pluck('shop_id')
            ->filter(fn ($shop) => (int) $shop > 0)
            ->map(fn ($shop) => (string) $shop)
            ->unique()
            ->values();

        return $shops->count() === 1 ? $shops[0] : null;
    }

    public function page(string $search, int $perPage, int $page): LengthAwarePaginator
    {
        $shopId = $this->sourceShopId();
        if ($shopId === null) {
            throw new DomainException('Akun Shopee AgniShopBJM belum dapat diidentifikasi.');
        }

        $images = DB::table('shopee_product_image')
            ->select('item_id', DB::raw('MIN(image_url) as image_url'))
            ->whereNull('model_id')
            ->groupBy('item_id');

        $query = DB::table('shopee_product as sp')
            ->leftJoinSub($images, 'spi', 'spi.item_id', '=', 'sp.item_id')
            ->where('sp.shop_id', $shopId)
            ->where(function ($query) {
                $query->whereNull('sp.status')->orWhere('sp.status', '!=', 'DELETED');
            })
            ->select([
                DB::raw('CAST(sp.item_id AS TEXT) as product_id'),
                DB::raw('CAST(sp.item_id AS TEXT) as shopee_product_id'),
                'sp.name as product_name',
                'sp.shop_id',
                'sp.price_min as shopee_price',
                'sp.stock as shopee_stock',
                'sp.is_active',
                'sp.updated_at',
                'spi.image_url as shopee_image',
            ]);

        $words = array_unique(preg_split('/\s+/u', $search, 32, PREG_SPLIT_NO_EMPTY) ?: []);
        if ($words) {
            $patterns = array_map(static fn ($word) => '%'.strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']).'%', $words);
            $title = "LOWER(sp.name) LIKE LOWER(?) ESCAPE '!'";
            $query->where(function ($matches) use ($patterns, $title) {
                // Products without models can still match on their title alone.
                $matches->where(function ($product) use ($patterns, $title) {
                    foreach ($patterns as $pattern) $product->whereRaw($title, [$pattern]);
                })->orWhereExists(function ($models) use ($patterns, $title) {
                    // All words must describe the same product and variant.
                    $models->selectRaw('1')->from('shopee_product_model as m')->whereColumn('m.item_id', 'sp.item_id');
                    foreach ($patterns as $pattern) {
                        $models->where(function ($word) use ($title, $pattern) {
                            $word->whereRaw($title, [$pattern])
                                ->orWhereRaw("LOWER(m.name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                                ->orWhereRaw("LOWER(m.model_sku) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
                        });
                    }
                });
            });
        }

        $products = $query->orderByDesc('sp.updated_at')->orderBy('sp.item_id')->paginate($perPage, ['*'], 'page', $page);
        $compared = $this->compare($products->items());
        $products->setCollection(collect($compared)->map(function (array $row) {
            unset($row['variants']);

            return $row;
        }));

        return $products;
    }

    public function detail(string $productId): ?array
    {
        $shopId = $this->sourceShopId();
        if ($shopId === null) {
            throw new DomainException('Akun Shopee AgniShopBJM belum dapat diidentifikasi.');
        }
        $product = DB::table('shopee_product')
            ->where('shop_id', $shopId)
            ->where('item_id', $productId)
            ->where(function ($query) {
                $query->whereNull('status')->orWhere('status', '!=', 'DELETED');
            })->first();
        if (! $product) {
            return null;
        }

        $compared = $this->compare([$product]);
        $detail = $compared[0];
        $detail['product_id'] = (string) $product->item_id;
        $detail['product_name'] = $product->name;
        $detail['marketplace'] = 'shopee';
        $detail['main_image'] = DB::table('shopee_product_image')
            ->where('item_id', $productId)->whereNull('model_id')->value('image_url');

        return $detail;
    }

    private function compare(array $products): array
    {
        if ($products === []) {
            return [];
        }
        $ids = array_map(fn ($product) => (string) ($product->item_id ?? $product->product_id), $products);
        $images = DB::table('shopee_product_image')
            ->select('item_id', 'model_id', DB::raw('MIN(image_url) as image_url'))
            ->whereIn('item_id', $ids)->whereNotNull('model_id')
            ->groupBy('item_id', 'model_id');
        $models = DB::table('shopee_product_model as m')
            ->leftJoinSub($images, 'mi', function ($join) {
                $join->on('mi.item_id', '=', 'm.item_id')->on('mi.model_id', '=', 'm.model_id');
            })
            ->whereIn('m.item_id', $ids)
            ->select('m.item_id', 'm.model_id as variant_id', 'm.name as variant_name',
                'm.model_sku as seller_sku', 'm.price',
                Schema::hasColumn('shopee_product_model', 'cost_price') ? 'm.cost_price' : DB::raw('NULL as cost_price'),
                'm.stock', 'mi.image_url')
            ->orderBy('m.name')->get()->groupBy('item_id');

        $coverageInput = [];
        foreach ($products as $product) {
            $id = (string) ($product->item_id ?? $product->product_id);
            $coverageInput[] = [
                'item_id' => $id,
                'shop_id' => (string) ($product->shop_id ?? $this->sourceShopId()),
                'models' => ($models[$id] ?? collect())->map(fn ($model) => [
                    'model_id' => (string) $model->variant_id,
                    'model_sku' => $model->seller_sku,
                    'name' => $model->variant_name,
                ])->all(),
            ];
        }
        $coverage = app(MarketplaceVariantCoverageService::class)->forProducts($coverageInput);
        $targets = $this->targetRows($coverage);

        $result = [];
        foreach ($products as $product) {
            $id = (string) ($product->item_id ?? $product->product_id);
            $variants = ($models[$id] ?? collect())->map(fn ($model) => (array) $model)->all();
            $destinations = [];
            foreach ([self::TIKTOK, self::GITA] as $account) {
                $state = $coverage[$id][$account] ?? ['state' => 'unknown'];
                $targetId = (string) ($state['target_product_id'] ?? '');
                $targetRows = $targetId !== '' ? ($targets[$account][$targetId] ?? []) : [];
                $same = 0;
                $different = 0;
                foreach ($variants as &$variant) {
                    $comparison = $this->variantState($variant, $state, $targetRows);
                    $variant['destinations'][$account] = $comparison;
                    $same += $comparison['stock_state'] === 'same' ? 1 : 0;
                    $different += $comparison['stock_state'] === 'different' ? 1 : 0;
                }
                unset($variant);
                $sourceCount = count($variants);
                $destinations[$account] = [
                    'product_state' => in_array($state['state'], ['complete', 'missing_variants'], true) ? 'present'
                        : ($state['state'] === 'missing_product' ? 'missing' : 'unknown'),
                    'variant_state' => $state['state'],
                    'source_count' => $sourceCount,
                    'existing_count' => $state['existing_count'] ?? null,
                    'missing_count' => $state['missing_count'] ?? null,
                    'stock_same_count' => $same,
                    'stock_different_count' => $different,
                    'stock_unknown_count' => $sourceCount - $same - $different,
                    'updated_at' => collect($targetRows)->pluck('updated_at')->filter()->max(),
                ];
            }
            $row = (array) $product;
            $row['product_id'] = $id;
            $row['is_active'] = (bool) ($row['is_active'] ?? true);
            if ($variants !== []) {
                $row['shopee_stock'] = collect($variants)->contains(fn ($variant) => $variant['stock'] === null || ! is_numeric($variant['stock']))
                    ? null
                    : array_sum(array_map(fn ($variant) => (int) $variant['stock'], $variants));
            }
            $row['destinations'] = $destinations;
            $row['variants'] = array_values($variants);
            $result[] = $row;
        }

        return $result;
    }

    private function variantState(array $variant, array $coverage, array $targetRows): array
    {
        if ($coverage['state'] === 'missing_product') {
            return ['variant_state' => 'missing_product', 'stock_state' => 'unknown', 'stock' => null];
        }
        if (! in_array($coverage['state'], ['complete', 'missing_variants'], true)) {
            return ['variant_state' => 'unknown', 'stock_state' => 'unknown', 'stock' => null];
        }
        if (in_array((string) $variant['variant_id'], array_map('strval', $coverage['missing_model_ids'] ?? []), true)) {
            return ['variant_state' => 'missing_variant', 'stock_state' => 'unknown', 'stock' => null];
        }
        $sku = trim((string) ($variant['seller_sku'] ?? ''));
        $matches = array_values(array_filter($targetRows, fn ($row) => trim((string) $row->seller_sku) === $sku));
        if (count($matches) !== 1) {
            return ['variant_state' => 'unknown', 'stock_state' => 'unknown', 'stock' => null];
        }
        $stock = $matches[0]->stock;
        $comparable = $variant['stock'] !== null && is_numeric($variant['stock']) && $stock !== null && is_numeric($stock);

        return [
            'variant_state' => 'present',
            'stock_state' => $comparable ? ((int) $variant['stock'] === (int) $stock ? 'same' : 'different') : 'unknown',
            'stock' => $stock === null ? null : (int) $stock,
        ];
    }

    private function targetRows(array $coverage): array
    {
        $ids = [self::TIKTOK => [], self::GITA => []];
        foreach ($coverage as $states) {
            foreach ($ids as $account => $_) {
                $id = (string) ($states[$account]['target_product_id'] ?? '');
                if ($id !== '') {
                    $ids[$account][$id] = true;
                }
            }
        }
        $rows = [self::TIKTOK => [], self::GITA => []];
        if ($ids[self::TIKTOK] !== []) {
            $query = DB::table('tiktok_products')->whereIn('product_id', array_map('strval', array_keys($ids[self::TIKTOK])));
            if (Schema::hasColumn('tiktok_products', 'account_key')) {
                $query->where('account_key', self::TIKTOK);
            }
            if (Schema::hasColumn('tiktok_products', 'is_active')) {
                $query->whereRaw('COALESCE(is_active, true) = true');
            }
            $rows[self::TIKTOK] = $query->get(['product_id', 'seller_sku', 'stock_qty as stock', 'updated_at'])
                ->groupBy('product_id')->map(fn ($group) => $group->all())->all();
        }
        $gitaShop = $this->shopId(self::GITA);
        if ($gitaShop !== null && $gitaShop !== $this->sourceShopId() && $ids[self::GITA] !== []) {
            $rows[self::GITA] = DB::table('shopee_product as p')
                ->join('shopee_product_model as m', 'm.item_id', '=', 'p.item_id')
                ->where('p.shop_id', $gitaShop)->whereIn('p.item_id', array_keys($ids[self::GITA]))
                ->whereRaw('COALESCE(p.is_active, true) = true')
                ->get(['p.item_id as product_id', 'm.model_sku as seller_sku', 'm.stock', 'p.updated_at'])
                ->groupBy('product_id')->map(fn ($group) => $group->all())->all();
        }

        return $rows;
    }
}
