<?php

namespace App\Http\Controllers;

use App\Services\MobileStockAdjustmentService;
use App\Services\MobileAgniCatalogService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class MobileProductController extends Controller
{
    public function index(Request $request, MobileAgniCatalogService $catalog): JsonResponse
    {
        try {
            $search = trim((string) $request->input('search', ''));
            $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
            $page = max(1, (int) $request->input('page', 1));

            $products = $catalog->page($search, $perPage, $page);

            return response()->json([
                'success' => true,
                'data' => $products->items(),
                'pagination' => [
                    'current_page' => $products->currentPage(),
                    'last_page' => $products->lastPage(),
                    'per_page' => $products->perPage(),
                    'total' => $products->total(),
                ],
            ]);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 503);
        } catch (\Throwable $exception) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memuat produk: '.$exception->getMessage(),
            ], 500);
        }
    }

    public function show(Request $request, MobileAgniCatalogService $catalog): JsonResponse
    {
        try {
            $productId = trim((string) $request->input('product_id', ''));
            if ($productId === '') {
                return response()->json(['success' => false, 'message' => 'Product ID wajib diisi.'], 422);
            }
            $product = $catalog->detail($productId);
            if ($product === null) {
                return response()->json(['success' => false, 'message' => 'Produk Shopee AgniShopBJM tidak ditemukan.'], 404);
            }

            return response()->json([
                'success' => true,
                'data' => $product,
            ]);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 503);
        } catch (\Throwable $exception) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memuat detail produk: '.$exception->getMessage(),
            ], $exception->getCode() >= 400 && $exception->getCode() < 600 ? $exception->getCode() : 500);
        }
    }

    public function updateStockPrice(Request $request, MobileAgniCatalogService $catalog): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'marketplace' => 'required|in:shopee',
                'product_id' => 'required|string',
                'variant_id' => 'required|string',
                'stock' => 'prohibited',
                'price' => 'required|numeric|min:0',
                'cost_price' => 'nullable|numeric|min:0',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data tidak valid',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $productId = (string) $request->input('product_id');
            $variantId = (string) $request->input('variant_id');
            $price = (float) $request->input('price');
            $costPrice = $request->filled('cost_price') ? (float) $request->input('cost_price') : null;

            $shopId = $catalog->sourceShopId();
            if ($shopId === null) {
                return response()->json(['success' => false, 'message' => 'Akun Shopee AgniShopBJM belum dapat diidentifikasi.'], 503);
            }
            $isSource = DB::table('shopee_product')->where('item_id', $productId)->where('shop_id', $shopId)
                ->where(function ($query) {
                    $query->whereNull('status')->orWhere('status', '!=', 'DELETED');
                })->exists();
            if (! $isSource) {
                return response()->json(['success' => false, 'message' => 'Produk Shopee AgniShopBJM tidak ditemukan.'], 404);
            }

            $this->ensureMobileProductColumns();
            $data = ['price' => $price, 'updated_at' => now()];
            if ($costPrice !== null) {
                $data['cost_price'] = $costPrice;
            }
            $updated = DB::table('shopee_product_model')
                ->where('item_id', $productId)->where('model_id', $variantId)->update($data);
            if ($updated < 1) {
                return response()->json(['success' => false, 'message' => 'Varian Shopee AgniShopBJM tidak ditemukan.'], 404);
            }

            return response()->json([
                'success' => true,
                'message' => 'Harga berhasil diperbarui',
                'data' => ['product_id' => $productId, 'variant_id' => $variantId, 'price' => $price, 'cost_price' => $costPrice],
            ]);
        } catch (\Throwable $exception) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memperbarui harga: '.$exception->getMessage(),
            ], 500);
        }
    }

    public function updateCostPrice(Request $request, MobileAgniCatalogService $catalog): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'marketplace' => 'required|in:shopee',
                'product_id' => 'required|string',
                'variant_id' => 'required|string',
                'cost_price' => 'required|numeric|min:0',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data tidak valid',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $productId = (string) $request->input('product_id');
            $variantId = (string) $request->input('variant_id');
            $costPrice = (float) $request->input('cost_price');

            $shopId = $catalog->sourceShopId();
            if ($shopId === null) {
                return response()->json(['success' => false, 'message' => 'Akun Shopee AgniShopBJM belum dapat diidentifikasi.'], 503);
            }
            $isSource = DB::table('shopee_product')->where('item_id', $productId)->where('shop_id', $shopId)
                ->where(function ($query) {
                    $query->whereNull('status')->orWhere('status', '!=', 'DELETED');
                })->exists();
            if (! $isSource) {
                return response()->json(['success' => false, 'message' => 'Produk Shopee AgniShopBJM tidak ditemukan.'], 404);
            }

            $this->ensureMobileProductColumns();
            $updated = DB::table('shopee_product_model')
                ->where('item_id', $productId)->where('model_id', $variantId)
                ->update(['cost_price' => $costPrice, 'updated_at' => now()]);
            if ($updated < 1) {
                return response()->json(['success' => false, 'message' => 'Varian Shopee AgniShopBJM tidak ditemukan.'], 404);
            }

            return response()->json([
                'success' => true,
                'message' => 'Harga modal berhasil diupdate',
            ]);
        } catch (\Throwable $exception) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal update harga modal: '.$exception->getMessage(),
            ], $exception->getCode() >= 400 && $exception->getCode() < 600 ? $exception->getCode() : 500);
        }
    }

    public function profitCalculation(Request $request): JsonResponse
    {
        try {
            $this->ensureMobileProductColumns();

            $marketplace = (string) $request->input('marketplace', 'shopee');
            $productId = (string) $request->input('product_id');
            $variantId = (string) $request->input('variant_id');

            $variant = $marketplace === 'tiktok'
                ? $this->tiktokVariantQuery($productId, $variantId)->first()
                : DB::table('shopee_product_model')
                    ->where('item_id', $productId)
                    ->where('model_id', $variantId)
                    ->first();

            abort_if(! $variant, 404, 'Varian tidak ditemukan.');

            $price = (float) ($variant->price ?? 0);
            $costPrice = (float) ($variant->cost_price ?? 0);
            $grossProfit = $price - $costPrice;

            return response()->json([
                'success' => true,
                'data' => [
                    'price' => $price,
                    'cost_price' => $costPrice,
                    'gross_profit' => $grossProfit,
                    'gross_profit_margin' => $price > 0 ? round(($grossProfit / $price) * 100, 2) : 0,
                ],
            ]);
        } catch (\Throwable $exception) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghitung profit: '.$exception->getMessage(),
            ], $exception->getCode() >= 400 && $exception->getCode() < 600 ? $exception->getCode() : 500);
        }
    }

    public function searchStockMaster(Request $request, MobileStockAdjustmentService $service): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Data tidak valid',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();

        $results = $service->search(
            (string) ($data['search'] ?? ''),
            (int) ($data['per_page'] ?? 20),
        );

        return response()->json([
            'success' => true,
            'data' => $results->items(),
            'pagination' => [
                'current_page' => $results->currentPage(),
                'last_page' => $results->lastPage(),
                'per_page' => $results->perPage(),
                'total' => $results->total(),
            ],
        ]);
    }

    public function adjustStockMaster(Request $request, MobileStockAdjustmentService $service): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'stock_master_id' => ['required', 'integer', 'min:1'],
            'delta' => ['required', 'integer', 'not_in:0'],
            'reason' => ['required', 'in:receiving,sale,return,damaged,correction'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Data tidak valid',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();

        try {
            $adjustment = $service->adjust(
                (int) $data['stock_master_id'],
                (int) $data['delta'],
                (string) $data['reason'],
                $data['note'] ?? null,
                $request->user()?->email,
            );
        } catch (DomainException|InvalidArgumentException $exception) {
            $status = $exception->getMessage() === 'Varian Stock Master tidak ditemukan.' ? 404 : 422;

            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], $status);
        }

        return response()->json([
            'success' => true,
            'message' => 'Penyesuaian stok Stock Master tercatat. Marketplace belum diperbarui otomatis.',
            'data' => $adjustment,
        ]);
    }

    public function stockMasterAdjustmentHistory(Request $request, MobileStockAdjustmentService $service): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'stock_master_id' => ['required', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Data tidak valid',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();

        return response()->json([
            'success' => true,
            'data' => $service->history(
                (int) $data['stock_master_id'],
                (int) ($data['limit'] ?? 20),
            )->values(),
        ]);
    }

    private function buildProductQuery(string $search, string $marketplace)
    {
        $shopeeImages = DB::table('shopee_product_image')
            ->select('item_id', DB::raw('MIN(image_url) as image_url'))
            ->whereNull('model_id')
            ->groupBy('item_id');

        $shopeeQuery = DB::table('shopee_product as sp')
            ->leftJoinSub($shopeeImages, 'spi', 'spi.item_id', '=', 'sp.item_id')
            ->select([
                DB::raw("'shopee' as marketplace"),
                DB::raw('CAST(sp.item_id AS TEXT) as product_id'),
                DB::raw('CAST(sp.item_id AS TEXT) as shopee_product_id'),
                DB::raw('NULL as tiktok_product_id'),
                'sp.name as product_name',
                'sp.price_min as shopee_price',
                'sp.stock as shopee_stock',
                'spi.image_url as shopee_image',
                DB::raw('NULL as tiktok_price'),
                DB::raw('NULL as tiktok_stock'),
                DB::raw('NULL as tiktok_image'),
                'sp.updated_at',
            ])
            ->whereRaw('COALESCE(sp.is_active, true) = true')
            ->where(function ($query) {
                $query->whereNull('sp.status')->orWhere('sp.status', '!=', 'DELETED');
            });

        if ($search !== '') {
            $shopeeQuery->where(function ($query) use ($search) {
                $query->where('sp.name', 'like', "%{$search}%")
                    ->orWhereExists(function ($subQuery) use ($search) {
                        $subQuery->select(DB::raw(1))
                            ->from('shopee_product_model as spm')
                            ->whereColumn('spm.item_id', 'sp.item_id')
                            ->where(function ($modelQuery) use ($search) {
                                $modelQuery->where('spm.name', 'like', "%{$search}%")
                                    ->orWhere('spm.model_sku', 'like', "%{$search}%");
                            });
                    });
            });
        }

        $tiktokQuery = DB::table('tiktok_products as tp')
            ->select([
                DB::raw("'tiktok' as marketplace"),
                'tp.product_id',
                DB::raw('NULL as shopee_product_id'),
                'tp.product_id as tiktok_product_id',
                'tp.product_name',
                DB::raw('NULL as shopee_price'),
                DB::raw('NULL as shopee_stock'),
                DB::raw('NULL as shopee_image'),
                DB::raw('MIN(tp.price) as tiktok_price'),
                DB::raw('SUM(tp.stock_qty) as tiktok_stock'),
                DB::raw('MIN(tp.image_url) as tiktok_image'),
                DB::raw('MAX(tp.updated_at) as updated_at'),
            ])
            ->whereRaw('COALESCE(tp.is_active, true) = true')
            ->groupBy('tp.product_id', 'tp.product_name');

        if ($search !== '') {
            $tiktokQuery->where(function ($query) use ($search) {
                $query->where('tp.product_name', 'like', "%{$search}%")
                    ->orWhere('tp.sku_name', 'like', "%{$search}%")
                    ->orWhere('tp.seller_sku', 'like', "%{$search}%");
            });
        }

        if ($marketplace === 'shopee') {
            return $shopeeQuery->orderByDesc('sp.updated_at');
        }

        if ($marketplace === 'tiktok') {
            return $tiktokQuery->orderByDesc(DB::raw('MAX(tp.updated_at)'));
        }

        $unionQuery = $shopeeQuery->unionAll($tiktokQuery);

        return DB::query()
            ->fromSub($unionQuery, 'marketplace_products')
            ->orderByDesc('updated_at');
    }

    private function getShopeeProductDetail(string $productId): array
    {
        $product = DB::table('shopee_product')->where('item_id', $productId)->first();

        abort_if(! $product, 404, 'Produk tidak ditemukan.');

        $variants = DB::table('shopee_product_model as spm')
            ->leftJoin('shopee_product_image as spi', function ($join) {
                $join->on('spi.item_id', '=', 'spm.item_id')
                    ->on('spi.model_id', '=', 'spm.model_id');
            })
            ->where('spm.item_id', $productId)
            ->select([
                'spm.model_id as variant_id',
                'spm.name as variant_name',
                'spm.model_sku as seller_sku',
                'spm.price',
                'spm.cost_price',
                'spm.stock',
                DB::raw('MIN(spi.image_url) as image_url'),
            ])
            ->groupBy('spm.model_id', 'spm.item_id', 'spm.name', 'spm.model_sku', 'spm.price', 'spm.cost_price', 'spm.stock')
            ->orderBy('spm.name')
            ->get();

        $mainImage = DB::table('shopee_product_image')
            ->where('item_id', $productId)
            ->whereNull('model_id')
            ->value('image_url');

        return [
            'product_id' => (string) $product->item_id,
            'product_name' => $product->name,
            'marketplace' => 'shopee',
            'main_image' => $mainImage,
            'variants' => $variants->toArray(),
        ];
    }

    private function getTiktokProductDetail(string $productId): array
    {
        $product = DB::table('tiktok_products')
            ->where('product_id', $productId)
            ->orderByDesc('updated_at')
            ->first();

        abort_if(! $product, 404, 'Produk tidak ditemukan.');

        $variants = DB::table('tiktok_products')
            ->where('product_id', $productId)
            ->select([
                DB::raw("COALESCE(NULLIF(sku_id, ''), CAST(id AS TEXT)) as variant_id"),
                'sku_name as variant_name',
                'seller_sku',
                'price',
                'cost_price',
                'stock_qty as stock',
                'image_url',
            ])
            ->orderBy('sku_name')
            ->get();

        return [
            'product_id' => (string) $product->product_id,
            'product_name' => $product->product_name,
            'marketplace' => 'tiktok',
            'main_image' => $product->image_url,
            'variants' => $variants->toArray(),
        ];
    }

    private function updateShopeeVariant(string $productId, string $variantId, int $stock, float $price, ?float $costPrice): array
    {
        $data = [
            'price' => $price,
            'stock' => $stock,
            'updated_at' => now(),
        ];

        if ($costPrice !== null) {
            $data['cost_price'] = $costPrice;
        }

        $updated = DB::table('shopee_product_model')
            ->where('item_id', $productId)
            ->where('model_id', $variantId)
            ->update($data);

        abort_if($updated < 1, 404, 'Varian tidak ditemukan.');

        $totalStock = DB::table('shopee_product_model')
            ->where('item_id', $productId)
            ->sum('stock');

        DB::table('shopee_product')
            ->where('item_id', $productId)
            ->update(['stock' => $totalStock, 'updated_at' => now()]);

        return [
            'product_id' => $productId,
            'variant_id' => $variantId,
            'stock' => $stock,
            'price' => $price,
            'cost_price' => $costPrice,
        ];
    }

    private function updateTiktokVariant(string $productId, string $variantId, int $stock, float $price, ?float $costPrice): array
    {
        $data = [
            'price' => $price,
            'stock_qty' => $stock,
            'subtotal' => $price * $stock,
            'updated_at' => now(),
        ];

        if ($costPrice !== null) {
            $data['cost_price'] = $costPrice;
        }

        $updated = $this->tiktokVariantQuery($productId, $variantId)->update($data);

        abort_if($updated < 1, 404, 'Varian tidak ditemukan.');

        return [
            'product_id' => $productId,
            'variant_id' => $variantId,
            'stock' => $stock,
            'price' => $price,
            'cost_price' => $costPrice,
        ];
    }

    private function tiktokVariantQuery(string $productId, string $variantId)
    {
        return DB::table('tiktok_products')
            ->where('product_id', $productId)
            ->where(function ($query) use ($variantId) {
                $query->where('sku_id', $variantId);

                if (is_numeric($variantId)) {
                    $query->orWhere('id', (int) $variantId);
                }
            });
    }

    private function ensureMobileProductColumns(): void
    {
        if (Schema::hasTable('shopee_product_model') && ! Schema::hasColumn('shopee_product_model', 'cost_price')) {
            DB::statement('ALTER TABLE shopee_product_model ADD COLUMN cost_price NUMERIC(12,2) NULL');
        }

        if (Schema::hasTable('tiktok_products') && ! Schema::hasColumn('tiktok_products', 'cost_price')) {
            DB::statement('ALTER TABLE tiktok_products ADD COLUMN cost_price NUMERIC(12,2) NULL');
        }
    }
}
