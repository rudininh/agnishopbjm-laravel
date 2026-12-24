<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MobileAgniCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        DB::table('shopee_tokens')->insert([
            ['account_key' => 'shopee-agnishopbjm', 'shop_id' => 11, 'is_active' => true, 'created_at' => now()],
            ['account_key' => 'shopee-gitacollectionbjm', 'shop_id' => 22, 'is_active' => true, 'created_at' => now()],
        ]);

        Schema::create('shopee_product', function (Blueprint $table) {
            $table->id();
            $table->string('item_id');
            $table->string('shop_id');
            $table->string('name');
            $table->integer('price_min')->default(0);
            $table->integer('stock')->default(0);
            $table->string('status')->nullable();
            $table->boolean('is_active')->nullable()->default(true);
            $table->timestamps();
        });
        Schema::create('shopee_product_model', function (Blueprint $table) {
            $table->id();
            $table->string('item_id');
            $table->string('model_id');
            $table->string('name');
            $table->string('model_sku')->nullable();
            $table->integer('price')->default(0);
            $table->integer('stock')->nullable();
            $table->timestamps();
        });
        Schema::create('shopee_product_image', function (Blueprint $table) {
            $table->id();
            $table->string('item_id');
            $table->string('model_id')->nullable();
            $table->string('image_url')->nullable();
            $table->timestamps();
        });
        Schema::create('tiktok_products', function (Blueprint $table) {
            $table->id();
            $table->string('product_id');
            $table->string('product_name');
            $table->string('sku_id')->nullable();
            $table->string('sku_name')->nullable();
            $table->string('seller_sku')->nullable();
            $table->integer('price')->default(0);
            $table->integer('stock_qty')->nullable();
            $table->string('image_url')->nullable();
            $table->string('account_key')->default('tiktok-agnishopbjm');
            $table->boolean('is_active')->nullable()->default(true);
            $table->timestamps();
        });
    }

    public function test_list_contains_only_saved_shopee_agni_products(): void
    {
        $this->product('10', '11', 'Agni product');
        $this->product('20', '22', 'Gita product');
        DB::table('tiktok_products')->insert(['product_id' => '30', 'product_name' => 'TikTok product', 'seller_sku' => 'TT-30']);

        $response = $this->getJson('/api/mobile/products');

        $response->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.product_id', '10');
        $this->assertArrayNotHasKey('variants', $response->json('data.0'));
        Http::assertNothingSent();
    }

    public function test_variant_stock_is_compared_per_exact_sku_with_zero_preserved(): void
    {
        $this->product('10', '11', 'Agni product');
        $this->model('10', '101', 'Red', 'RED', 0);
        $this->model('10', '102', 'Blue', 'BLUE', 5);
        $this->product('20', '22', 'Gita product');
        $this->model('20', '201', 'Red', 'RED', 0);
        $this->tiktok('30', '301', 'RED', 0);
        $this->tiktok('30', '302', 'BLUE', 3);

        $this->getJson('/api/mobile/products')
            ->assertOk()
            ->assertJsonPath('data.0.shopee_stock', 5)
            ->assertJsonPath('data.0.destinations.tiktok-agnishopbjm.product_state', 'present')
            ->assertJsonPath('data.0.destinations.tiktok-agnishopbjm.variant_state', 'complete')
            ->assertJsonPath('data.0.destinations.tiktok-agnishopbjm.stock_same_count', 1)
            ->assertJsonPath('data.0.destinations.tiktok-agnishopbjm.stock_different_count', 1)
            ->assertJsonPath('data.0.destinations.shopee-gitacollectionbjm.missing_count', 1);

        $this->getJson('/api/mobile/products/detail?product_id=10')
            ->assertOk()
            ->assertJsonPath('data.variants.0.destinations.tiktok-agnishopbjm.stock_state', 'different')
            ->assertJsonPath('data.variants.0.destinations.tiktok-agnishopbjm.stock', 3)
            ->assertJsonPath('data.variants.1.destinations.tiktok-agnishopbjm.stock_state', 'same')
            ->assertJsonPath('data.variants.1.destinations.tiktok-agnishopbjm.stock', 0)
            ->assertJsonPath('data.variants.0.destinations.shopee-gitacollectionbjm.variant_state', 'missing_variant');
        Http::assertNothingSent();
    }

    public function test_unavailable_target_catalog_is_unknown_instead_of_missing(): void
    {
        $this->product('10', '11', 'Agni product');
        $this->model('10', '101', 'Red', 'RED', 0);

        $this->getJson('/api/mobile/products')
            ->assertOk()
            ->assertJsonPath('data.0.destinations.tiktok-agnishopbjm.product_state', 'unknown')
            ->assertJsonPath('data.0.destinations.shopee-gitacollectionbjm.product_state', 'unknown');
    }

    public function test_nullable_active_target_rows_have_their_stock_compared(): void
    {
        $this->product('10', '11', 'Agni product');
        $this->model('10', '101', 'Red', 'RED', 0);
        $this->product('20', '22', 'Gita product');
        $this->model('20', '201', 'Red', 'RED', 0);
        $this->tiktok('30', '301', 'RED', 0);
        DB::table('shopee_product')->where('item_id', '20')->update(['is_active' => null]);
        DB::table('tiktok_products')->where('product_id', '30')->update(['is_active' => null]);

        $this->getJson('/api/mobile/products')
            ->assertOk()
            ->assertJsonPath('data.0.destinations.tiktok-agnishopbjm.stock_same_count', 1)
            ->assertJsonPath('data.0.destinations.shopee-gitacollectionbjm.stock_same_count', 1);
    }

    public function test_confirmed_missing_product_is_distinct_from_unknown_catalog(): void
    {
        $this->product('10', '11', 'Agni product');
        $this->model('10', '101', 'Red', 'RED', 2);
        $this->product('20', '22', 'Gita unrelated');
        $this->model('20', '201', 'Other', 'OTHER', 2);
        $this->tiktok('30', '301', 'OTHER', 2);

        $this->getJson('/api/mobile/products')
            ->assertOk()
            ->assertJsonPath('data.0.destinations.tiktok-agnishopbjm.product_state', 'missing')
            ->assertJsonPath('data.0.destinations.shopee-gitacollectionbjm.product_state', 'missing');
        $this->getJson('/api/mobile/products/detail?product_id=10')
            ->assertOk()
            ->assertJsonPath('data.variants.0.destinations.tiktok-agnishopbjm.variant_state', 'missing_product');
    }

    public function test_duplicate_source_sku_does_not_claim_target_presence(): void
    {
        $this->product('10', '11', 'Agni first');
        $this->model('10', '101', 'Red', 'RED', 2);
        $this->product('11', '11', 'Agni second');
        $this->model('11', '111', 'Red', 'RED', 2);
        $this->tiktok('30', '301', 'RED', 2);

        $this->getJson('/api/mobile/products?search=Agni%20first')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.destinations.tiktok-agnishopbjm.product_state', 'unknown');
    }

    public function test_search_matches_mixed_case_words_in_any_order_and_literal_sku_characters(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA case_sensitive_like = ON');
            $this->beforeApplicationDestroyed(fn () => DB::statement('PRAGMA case_sensitive_like = OFF'));
        }
        $this->product('10', '11', 'PECI Rajut Lokal/kopiah');
        $this->model('10', '101', 'Biru Tua', 'INT_10-BIRU', 1);
        $this->model('10', '102', 'Putih', 'INT-10-PUTIH', 1);
        $this->product('20', '11', 'Kemeja');
        $this->model('20', '201', 'Coklat', 'INT-10-BIRU', 2);
        $this->product('30', '22', 'Peci');
        foreach (['peci', 'PeCi', 'KOPIAH', 'lokal   peci', 'biru peci', 'int_10-biru', 'peci 10'] as $term) {
            $this->getJson('/api/mobile/products?search='.rawurlencode($term))->assertOk()
                ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.product_id', '10');
        }
        foreach (['%', 'peci kemeja', 'biru putih'] as $term) {
            $this->getJson('/api/mobile/products?search='.rawurlencode($term))->assertOk()->assertJsonPath('pagination.total', 0);
        }
    }

    public function test_search_and_pagination_include_inactive_source_but_exclude_deleted(): void
    {
        $this->product('10', '11', 'Active Agni');
        $this->product('11', '11', 'Inactive Agni');
        $this->product('12', '11', 'Deleted Agni');
        DB::table('shopee_product')->where('item_id', '11')->update(['is_active' => false]);
        DB::table('shopee_product')->where('item_id', '12')->update(['status' => 'DELETED']);

        $this->getJson('/api/mobile/products?per_page=1&page=2')
            ->assertOk()->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('data.0.product_id', '11')
            ->assertJsonPath('data.0.is_active', false);
        $this->getJson('/api/mobile/products?search=Deleted')->assertOk()->assertJsonPath('pagination.total', 0);
        $this->getJson('/api/mobile/products?search=Inactive')->assertOk()->assertJsonPath('pagination.total', 1);
    }

    public function test_gita_product_cannot_be_opened_as_agni_source(): void
    {
        $this->product('20', '22', 'Gita product');

        $this->getJson('/api/mobile/products/detail?product_id=20')->assertNotFound();
    }

    public function test_missing_source_shop_identity_does_not_mix_accounts(): void
    {
        DB::table('shopee_tokens')->where('account_key', 'shopee-agnishopbjm')->delete();
        $this->product('20', '22', 'Gita product');

        $this->getJson('/api/mobile/products')->assertStatus(503);
    }

    public function test_price_save_changes_only_price_and_keeps_unknown_stock(): void
    {
        $this->product('10', '11', 'Agni product');
        $this->model('10', '101', 'Red', 'RED', 0);
        DB::table('shopee_product_model')->where('model_id', '101')->update(['stock' => null]);

        $this->postJson('/api/mobile/products/update-stock-price', [
            'marketplace' => 'shopee', 'product_id' => '10', 'variant_id' => '101',
            'price' => 2400, 'cost_price' => 500,
        ])->assertOk();

        $model = DB::table('shopee_product_model')->where('model_id', '101')->first();
        $this->assertSame(2400, (int) $model->price);
        $this->assertNull($model->stock);
        $this->assertSame(1, (int) DB::table('shopee_product')->where('item_id', '10')->value('stock'));
    }

    public function test_both_legacy_price_routes_observe_the_active_variant_run_until_its_guard_is_released(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum');
        $this->product('10', '11', 'Agni product');
        $this->model('10', '101', 'Red', 'RED', 5);
        $this->postJson('/api/mobile/variant-runs', [
            'source_product_id' => '00010', 'operation' => 'add', 'request_key' => (string) \Illuminate\Support\Str::uuid(),
            'variation_values' => [['name' => 'Color', 'value' => 'Black']], 'seller_sku' => 'BLACK',
            'prices' => ['agni' => 1000], 'initial_stock' => 0,
        ])->assertOk();
        $price = ['marketplace' => 'shopee', 'product_id' => '10', 'variant_id' => '101', 'price' => 2400, 'cost_price' => 500];
        $this->postJson('/api/mobile/products/update-stock-price', $price)->assertConflict();
        $this->postJson('/api/mobile/products/update-cost-price', $price)->assertConflict();
        $this->assertSame(0, (int) DB::table('shopee_product_model')->value('price'));

        DB::table('mobile_variant_guards')->where('source_product_id', '10')->update(['run_id' => null]);
        $this->postJson('/api/mobile/products/update-stock-price', $price)->assertOk();
        $this->postJson('/api/mobile/products/update-cost-price', [...$price, 'cost_price' => 600])->assertOk();
        $model = DB::table('shopee_product_model')->first();
        $this->assertSame(2400, (int) $model->price);
        $this->assertSame(600, (int) $model->cost_price);
        Http::assertNothingSent();
    }

    public function test_price_write_is_blocked_during_active_variant_deletion(): void
    {
        $this->product('10', '11', 'Agni product');
        $this->model('10', '101', 'Red', 'RED', 5);
        $runId = (string) \Illuminate\Support\Str::uuid();
        DB::table('mobile_variant_deletion_runs')->insert([
            'id' => $runId, 'request_key' => (string) \Illuminate\Support\Str::uuid(),
            'source_product_id' => '10', 'source_variant_id' => '101',
            'status' => 'running', 'phase' => 'gita', 'state' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('mobile_variant_guards')->insert([
            'source_product_id' => '10', 'delete_run_id' => $runId,
        ]);

        $this->postJson('/api/mobile/products/update-stock-price', [
            'marketplace' => 'shopee', 'product_id' => '10', 'variant_id' => '101',
            'price' => 2400, 'cost_price' => 500,
        ])->assertConflict();
        $this->assertSame(0, (int) DB::table('shopee_product_model')->where('model_id', '101')->value('price'));
    }

    public function test_price_save_rejects_other_accounts_and_stock_writes(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum');
        $this->product('20', '22', 'Gita product');
        $this->model('20', '201', 'Red', 'RED', 5);

        $payload = ['marketplace' => 'shopee', 'product_id' => '20', 'variant_id' => '201', 'price' => 2400, 'cost_price' => 500];
        $this->postJson('/api/mobile/products/update-stock-price', $payload)->assertNotFound();
        $this->postJson('/api/mobile/products/update-stock-price', [
            ...$payload, 'product_id' => '10', 'stock' => 0,
        ])->assertUnprocessable();
        $this->postJson('/api/mobile/products/update-stock-price', [
            ...$payload, 'marketplace' => 'tiktok',
        ])->assertUnprocessable();
        $this->assertSame(0, (int) DB::table('shopee_product_model')->where('model_id', '201')->value('price'));
        $this->assertSame(5, (int) DB::table('shopee_product_model')->where('model_id', '201')->value('stock'));
    }

    public function test_price_changes_are_available_without_login(): void
    {
        $this->product('10', '11', 'Agni product');
        $this->model('10', '101', 'Red', 'RED', 5);

        $this->postJson('/api/mobile/products/update-stock-price', [
            'marketplace' => 'shopee', 'product_id' => '10', 'variant_id' => '101', 'price' => 2400, 'cost_price' => 500,
        ])->assertOk();
        $this->assertSame(2400, (int) DB::table('shopee_product_model')->where('model_id', '101')->value('price'));
        $this->assertSame(500, (int) DB::table('shopee_product_model')->where('model_id', '101')->value('cost_price'));
    }

    public function test_cost_price_only_route_cannot_change_a_gita_variant(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum');
        $this->product('20', '22', 'Gita product');
        $this->model('20', '201', 'Red', 'RED', 5);

        $this->postJson('/api/mobile/products/update-cost-price', [
            'marketplace' => 'shopee', 'product_id' => '20', 'variant_id' => '201', 'cost_price' => 500,
        ])->assertNotFound();
    }

    private function product(string $itemId, string $shopId, string $name): void
    {
        DB::table('shopee_product')->insert([
            'item_id' => $itemId,
            'shop_id' => $shopId,
            'name' => $name,
            'stock' => 1,
            'price_min' => 1000,
            'is_active' => true,
        ]);
    }

    private function model(string $itemId, string $modelId, string $name, string $sku, int $stock): void
    {
        DB::table('shopee_product_model')->insert([
            'item_id' => $itemId,
            'model_id' => $modelId,
            'name' => $name,
            'model_sku' => $sku,
            'stock' => $stock,
        ]);
    }

    private function tiktok(string $productId, string $skuId, string $sku, int $stock): void
    {
        DB::table('tiktok_products')->insert([
            'product_id' => $productId,
            'product_name' => 'TikTok product',
            'sku_id' => $skuId,
            'sku_name' => $sku,
            'seller_sku' => $sku,
            'stock_qty' => $stock,
        ]);
    }
}
