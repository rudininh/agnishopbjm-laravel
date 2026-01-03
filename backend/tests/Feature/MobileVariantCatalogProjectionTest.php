<?php

namespace Tests\Feature;

use App\Services\MobileVariantCatalogProjector;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileVariantCatalogProjectionTest extends TestCase
{
    use RefreshDatabase;

    private const AGNI = 'shopee-agnishopbjm';
    private const GITA = 'shopee-gitacollectionbjm';
    private const TIKTOK = 'tiktok-agnishopbjm';

    private string $runId;
    private int $stockId;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('stock_master', function (Blueprint $table) {
            $table->id();
            $table->string('internal_sku');
            $table->string('variant_name');
            $table->integer('stock_qty');
        });
        Schema::create('shopee_product', function (Blueprint $table) {
            $table->id();
            $table->string('item_id');
            $table->string('shop_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('shopee_product_model', function (Blueprint $table) {
            $table->id();
            $table->string('item_id');
            $table->string('model_id');
            $table->string('name');
            $table->string('model_sku');
            $table->integer('price');
            $table->integer('stock');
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
            $table->string('sku_id');
            $table->string('sku_name');
            $table->string('seller_sku');
            $table->integer('price');
            $table->integer('stock_qty');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        DB::table('shopee_tokens')->insert([
            ['account_key' => self::AGNI, 'shop_id' => 11, 'is_active' => true, 'created_at' => now()],
            ['account_key' => self::GITA, 'shop_id' => 22, 'is_active' => true, 'created_at' => now()],
        ]);
        DB::table('shopee_product')->insert([
            ['item_id' => '100', 'shop_id' => '11', 'name' => 'Peci', 'created_at' => now(), 'updated_at' => now()],
            ['item_id' => '200', 'shop_id' => '22', 'name' => 'Peci', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('tiktok_products')->insert(['product_id' => '300', 'product_name' => 'Peci',
            'sku_id' => '399', 'sku_name' => 'Lama', 'seller_sku' => 'LEGACY', 'price' => 1000,
            'stock_qty' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->stockId = DB::table('stock_master')->insertGetId(['internal_sku' => 'INT-100-MANDAI',
            'variant_name' => 'MANDAI', 'stock_qty' => 1]);
        $this->runId = (string) Str::uuid();
        $input = ['seller_sku' => 'INT-100-MANDAI', 'variation_values' => [['name' => 'Warna', 'value' => 'MANDAI']],
            'prices' => ['agni' => 20000, 'gita' => 21000, 'tiktok' => 22000]];
        $accounts = [self::AGNI => ['status' => 'verified'], self::GITA => ['status' => 'verified'],
            self::TIKTOK => ['status' => 'verified']];
        $state = ['input' => $input, 'plan' => ['accounts' => $accounts, 'variant_name' => 'MANDAI'],
            'agni_plan' => ['account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100',
                'seller_sku' => 'INT-100-MANDAI', 'price' => 20000, 'stock' => 1],
            'gita_plan' => ['account_key' => self::GITA, 'shop_id' => '22', 'product_id' => '200',
                'seller_sku' => 'INT-100-MANDAI', 'price' => 21000, 'stock' => 1],
            'tiktok_plan' => ['account_key' => self::TIKTOK, 'shop_id' => '33', 'product_id' => '300',
                'seller_sku' => 'INT-100-MANDAI', 'stock' => 1]];
        DB::table('mobile_variant_runs')->insert(['id' => $this->runId, 'request_key' => (string) Str::uuid(),
            'request_hash' => str_repeat('a', 64), 'source_product_id' => '100', 'stock_master_id' => $this->stockId,
            'operation' => 'add', 'status' => 'completed', 'phase' => 'completed',
            'state' => json_encode($state), 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[self::AGNI, 'shopee', '100', '101'], [self::GITA, 'shopee', '200', '201'],
            [self::TIKTOK, 'tiktok', '300', '301']] as [$account, $channel, $product, $variant]) {
            DB::table('marketplace_listings')->insert(['stock_master_id' => $this->stockId, 'account_key' => $account,
                'channel' => $channel, 'remote_product_id' => $product, 'remote_variant_id' => $variant,
                'remote_identity_hash' => hash('sha256', $account.$variant), 'seller_sku' => 'INT-100-MANDAI',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_projects_each_verified_shopee_thumbnail_once_and_preserves_cached_images(): void
    {
        $query = DB::table('mobile_variant_runs')->where('id', $this->runId);
        $state = json_decode($query->value('state'), true);
        $state['agni_plan']['image_id'] = 'sg-123-agni';
        $state['gita_plan']['image_id'] = 'sg-456-gita';
        $state['agni_verified_variant_id'] = '101';
        $state['gita_verified_variant_id'] = '201';
        $query->update(['state' => json_encode($state)]);
        $projector = app(MobileVariantCatalogProjector::class);
        $projector->project($this->runId);
        $this->assertDatabaseHas('shopee_product_image', ['item_id' => '100', 'model_id' => '101',
            'image_url' => 'https://down-id.img.susercontent.com/file/sg-123-agni']);
        $this->assertDatabaseHas('shopee_product_image', ['item_id' => '200', 'model_id' => '201',
            'image_url' => 'https://down-id.img.susercontent.com/file/sg-456-gita']);
        DB::table('shopee_product_image')->where('model_id', '101')->update(['image_url' => '/cached-images/abc.jpg']);
        $projector->project($this->runId);
        $this->assertDatabaseCount('shopee_product_image', 2);
        $this->assertDatabaseHas('shopee_product_image', ['model_id' => '101', 'image_url' => '/cached-images/abc.jpg']);
    }

    public function test_completed_run_projects_exact_verified_variant_to_three_saved_catalogs_without_changing_stock_master(): void
    {
        app(MobileVariantCatalogProjector::class)->project($this->runId);
        app(MobileVariantCatalogProjector::class)->project($this->runId);

        $this->assertDatabaseHas('shopee_product_model', ['item_id' => '100', 'model_id' => '101',
            'name' => 'MANDAI', 'model_sku' => 'INT-100-MANDAI', 'price' => 20000, 'stock' => 1]);
        $this->assertDatabaseHas('shopee_product_model', ['item_id' => '200', 'model_id' => '201',
            'name' => 'MANDAI', 'model_sku' => 'INT-100-MANDAI', 'price' => 21000, 'stock' => 1]);
        $this->assertDatabaseHas('tiktok_products', ['product_id' => '300', 'sku_id' => '301',
            'sku_name' => 'MANDAI', 'seller_sku' => 'INT-100-MANDAI', 'price' => 22000, 'stock_qty' => 1]);
        $this->assertSame(1, DB::table('shopee_product_model')->where('item_id', '100')->count());
        $this->assertDatabaseHas('stock_master', ['id' => $this->stockId, 'stock_qty' => 1]);
        $this->getJson('/api/mobile/products/detail?product_id=100')->assertOk()
            ->assertJsonPath('data.variants.0.variant_name', 'MANDAI')
            ->assertJsonPath('data.variants.0.destinations.'.self::GITA.'.variant_state', 'present')
            ->assertJsonPath('data.variants.0.destinations.'.self::TIKTOK.'.variant_state', 'present');
    }

    public function test_unverified_account_is_not_projected_as_present(): void
    {
        DB::table('marketplace_listings')->where('account_key', self::TIKTOK)->update(['is_active' => false]);

        app(MobileVariantCatalogProjector::class)->project($this->runId);

        $this->assertDatabaseMissing('tiktok_products', ['product_id' => '300', 'seller_sku' => 'INT-100-MANDAI']);
    }
}
