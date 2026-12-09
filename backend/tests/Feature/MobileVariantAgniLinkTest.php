<?php

namespace Tests\Feature;

use App\Services\MarketplaceStockMirrorTransport;
use App\Services\MobileVariantRunService;
use App\Services\MobileVariantStockMaster;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MobileVariantAgniLinkTest extends TestCase
{
    private const AGNI = 'shopee-agnishopbjm';

    private string $runId;

    private array $requests = [];

    private array $model = [
        'model_id' => 202, 'tier_index' => [0], 'model_sku' => 'NEW',
        'price_info' => [['original_price' => 70000]],
        'stock_info_v2' => ['seller_stock' => [['stock' => 4]]],
    ];

    private string $image = 'new-image';

    private bool $unavailable = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shopee_mass_upload.stb_control_url' => '']);
        $this->artisan('migrate')->assertExitCode(0);
        Schema::create('stock_master', function (Blueprint $table) {
            $table->id();
            $table->string('internal_sku')->unique();
            $table->integer('stock_qty');
            foreach (['product_name', 'variant_name', 'shopee_product_id', 'shopee_sku', 'shopee_seller_sku'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });

        $transport = $this->getMockBuilder(MarketplaceStockMirrorTransport::class)
            ->disableOriginalConstructor()->onlyMethods(['context'])->getMock();
        $transport->method('context')->willReturnCallback(function (string $account): array {
            $this->assertSame(self::AGNI, $account);

            return ['shop_id' => '11', 'token' => 'fake-token', 'config' => [
                'host' => 'https://agni.invalid', 'partner_key' => 'fake-key', 'partner_id' => 1,
            ]];
        });
        $this->app->instance(MarketplaceStockMirrorTransport::class, $transport);
        Http::preventStrayRequests();
        Http::fake(['https://agni.invalid/*' => function (Request $request) {
            $this->assertSame('GET', $request->method());
            $endpoint = basename(parse_url($request->url(), PHP_URL_PATH));
            $this->requests[] = $endpoint;
            if ($this->unavailable) {
                throw new ConnectionException('Fake read timeout');
            }

            return Http::response(['error' => '', 'response' => match ($endpoint) {
                'get_item_list' => ['total_count' => 0, 'has_next_page' => false],
                'get_item_base_info' => ['item_list' => [[
                    'item_id' => 100, 'item_name' => 'Catalog', 'item_sku' => '', 'has_model' => true,
                ]]],
                'get_model_list' => [
                    'tier_variation' => [['name' => 'Color', 'option_list' => [[
                        'option' => 'Blue', 'image' => ['image_id' => $this->image],
                    ]]]],
                    'model' => [$this->model],
                ],
            }]);
        }]);
    }

    public static function mismatches(): array
    {
        return [['sku'], ['price'], ['stock'], ['image'], ['id']];
    }

    #[DataProvider('mismatches')]
    public function test_full_readback_mismatch_retains_guard_and_does_not_link(string $field): void
    {
        $this->completedRun();
        match ($field) {
            'sku' => $this->model['model_sku'] = 'OTHER',
            'price' => $this->model['price_info'][0]['original_price'] = 80000,
            'stock' => $this->model['stock_info_v2']['seller_stock'][0]['stock'] = 3,
            'image' => $this->image = 'different-image',
            'id' => $this->model['model_id'] = 303,
        };

        $waiting = $this->step();
        $this->assertSame('agni_mutating', $waiting['phase']);
        $this->assertSame('submitted_unverified', $waiting['status']);
        $this->assertSame('submitted_unverified', $waiting['accounts'][self::AGNI]['status'] ?? null);
        $this->assertSame(['get_item_base_info', 'get_model_list', ...($field === 'id' ? array_fill(0, 6, 'get_item_list') : [])], $this->requests);
        $this->assertDatabaseCount('marketplace_listings', 0);
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $this->runId]);
        $this->assertDatabaseHas('mobile_variant_attempts', ['run_id' => $this->runId, 'outcome' => 'verified']);
    }

    public function test_add_retries_unknown_readback_then_links_the_opening_stock_once(): void
    {
        $stockId = $this->completedRun();
        $this->unavailable = true;
        $this->assertSame('agni_mutating', $this->step()['phase']);
        $this->assertSame(array_fill(0, 3, 'get_item_base_info'), $this->requests);
        $this->assertDatabaseCount('marketplace_listings', 0);
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $this->runId]);

        $this->unavailable = false;
        $linked = $this->step();
        $this->assertSame('gita_preparing', $linked['phase']);
        $this->assertSame($stockId, $linked['stock_master_id']);
        $this->assertSame('verified', $linked['accounts'][self::AGNI]['status']);
        $this->assertSame('202', $linked['accounts'][self::AGNI]['variant_id']);
        $this->assertSame('verified', $this->state()['plan']['source']['status']);
        $this->assertSame('tiktok_preparing', $this->step()['phase']);
        $this->assertSame([...array_fill(0, 4, 'get_item_base_info'), 'get_model_list', ...array_fill(0, 6, 'get_item_list')], $this->requests);
        $this->assertDatabaseCount('stock_master', 1);
        $this->assertDatabaseCount('marketplace_listings', 1);
        $this->assertDatabaseCount('stock_adjustments', 1);
        $this->assertDatabaseCount('mobile_variant_attempts', 1);
        $this->assertDatabaseHas('marketplace_listings', [
            'stock_master_id' => $stockId, 'account_key' => self::AGNI,
            'remote_product_id' => '100', 'remote_variant_id' => '202', 'seller_sku' => 'NEW',
        ]);
        $this->assertDatabaseHas('stock_adjustments', [
            'stock_master_id' => $stockId, 'delta' => 4, 'before_quantity' => 0, 'after_quantity' => 4,
        ]);
    }

    public function test_edit_renames_the_existing_exact_owner_and_preserves_the_ledger(): void
    {
        $stockId = $this->completedRun('edit');
        $ledger = DB::table('stock_adjustments')->get()->toArray();
        $linked = $this->step();

        $this->assertSame('gita_preparing', $linked['phase']);
        $this->assertSame($stockId, $linked['stock_master_id']);
        $this->assertDatabaseCount('stock_master', 1);
        $this->assertDatabaseCount('marketplace_listings', 1);
        $this->assertDatabaseHas('stock_master', ['id' => $stockId, 'internal_sku' => 'NEW', 'stock_qty' => 4,
            'shopee_seller_sku' => 'NEW', 'shopee_product_id' => '100', 'shopee_sku' => '202']);
        $this->assertDatabaseHas('marketplace_listings', ['stock_master_id' => $stockId, 'seller_sku' => 'NEW']);
        $this->assertEquals($ledger, DB::table('stock_adjustments')->get()->toArray());
    }

    public function test_changed_source_pin_cannot_link_even_with_matching_remote_data(): void
    {
        $this->completedRun();
        $state = $this->state();
        $state['source_pin']['shop_id'] = '22';
        DB::table('mobile_variant_runs')->where('id', $this->runId)->update([
            'state' => json_encode($state, JSON_THROW_ON_ERROR),
        ]);

        $this->assertSame('agni_mutating', $this->step()['phase']);
        $this->assertDatabaseCount('marketplace_listings', 0);
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $this->runId]);
    }

    public function test_stock_master_quantity_change_cannot_link_a_stale_remote_quantity(): void
    {
        $id = $this->completedRun();
        DB::table('stock_master')->where('id', $id)->update(['stock_qty' => 8]);

        $this->assertSame('agni_mutating', $this->step()['phase']);
        $this->assertSame(['get_item_base_info', 'get_model_list', ...array_fill(0, 6, 'get_item_list')], $this->requests);
        $this->assertDatabaseCount('marketplace_listings', 0);
        $this->assertDatabaseHas('stock_master', ['id' => $id, 'stock_qty' => 8, 'shopee_sku' => null]);
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $this->runId]);
    }

    private function completedRun(string $operation = 'add'): int
    {
        $edit = $operation === 'edit';
        $sku = 'NEW';
        $draft = [
            'request_key' => (string) Str::uuid(), 'operation' => $operation, 'source_product_id' => '100',
            'seller_sku' => $sku, 'prices' => ['agni' => 70000],
            'variation_values' => [['name' => 'Color', 'value' => 'Blue']],
        ] + ($edit ? ['source_variant_id' => '202'] : ['initial_stock' => 4]);
        $source = [
            'account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100',
            'variant_id' => $draft['source_variant_id'] ?? null, 'action' => $operation, 'status' => 'ready',
        ];
        $stockId = null;
        if ($edit) {
            $stockId = DB::table('stock_master')->insertGetId([
                'internal_sku' => 'OLD', 'shopee_seller_sku' => 'OLD', 'stock_qty' => 4,
                'shopee_product_id' => '100', 'shopee_sku' => '202',
            ]);
            DB::table('marketplace_listings')->insert([
                'stock_master_id' => $stockId, 'account_key' => self::AGNI, 'channel' => 'shopee',
                'remote_product_id' => '100', 'remote_variant_id' => '202',
                'remote_identity_hash' => hash('sha256', '["shopee","100","202"]'), 'seller_sku' => 'OLD',
            ]);
            DB::table('stock_adjustments')->insert([
                'stock_master_id' => $stockId, 'delta' => 4, 'before_quantity' => 0,
                'after_quantity' => 4, 'reason' => 'receiving',
            ]);
        }
        $plan = $draft + ['source' => $source, 'accounts' => [self::AGNI => $source],
            'source_variant' => $edit ? ['id' => '202', 'seller_sku' => 'OLD', 'variation_values' => $draft['variation_values']] : null,
            'stock_master_id' => $stockId, 'product_name' => 'Catalog', 'variant_name' => 'Blue'];
        $this->runId = app(MobileVariantRunService::class)->start($draft)['run_id'];
        $stockId = app(MobileVariantStockMaster::class)->recordInitialStock($this->runId, $plan);
        $kind = $edit ? 'update_model' : 'add_model';
        $pin = $source + ['variant' => $plan['source_variant']];
        $agniPlan = array_diff_key($source, ['status' => null]) + [
            'seller_sku' => $sku, 'variation_values' => $draft['variation_values'], 'price' => 70000,
            'stock' => 4, 'image_id' => 'new-image', 'image_tier' => 0, 'metadata' => [],
            'mutations' => [$kind => ['item_id' => 100]],
        ];
        DB::table('mobile_variant_runs')->where('id', $this->runId)->update([
            'status' => 'running', 'phase' => 'agni_mutating',
            'state' => json_encode(array_replace($this->state(), [
                'plan' => $plan, 'source_pin' => $pin,
                'source_fingerprint' => hash('sha256', json_encode($pin, JSON_THROW_ON_ERROR)),
                'agni_plan' => $agniPlan, 'agni_kinds' => [$kind], 'agni_cursor' => 1,
                'agni_fingerprint' => hash('sha256', json_encode($agniPlan, JSON_THROW_ON_ERROR)),
                'agni_stock_qty' => 4, 'agni_verified_variant_id' => '202',
            ]), JSON_THROW_ON_ERROR),
        ]);
        DB::table('mobile_variant_attempts')->insert([
            'id' => (string) Str::uuid(), 'run_id' => $this->runId, 'account_key' => self::AGNI,
            'mutation_kind' => $kind, 'sequence' => 1, 'attempted_at' => now(), 'outcome' => 'verified',
        ]);

        return $stockId;
    }

    private function step(): array
    {
        return app(MobileVariantRunService::class)->step($this->runId);
    }

    private function state(): array
    {
        return json_decode(DB::table('mobile_variant_runs')->where('id', $this->runId)->value('state'), true, flags: JSON_THROW_ON_ERROR);
    }
}
