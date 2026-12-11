<?php

namespace Tests\Feature;

use App\Services\MobileVariantRunService;
use App\Services\MobileVariantShopeeGateway;
use App\Services\MobileVariantTiktokGateway;
use DomainException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MobileVariantSourcePrepareTest extends TestCase
{
    use RefreshDatabase;

    public static function balances(): array
    {
        return [[0], [7]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['shopee_mass_upload.stb_control_url' => '']);
        Schema::create('stock_master', function (Blueprint $table) {
            $table->id();
            $table->string('internal_sku')->unique();
            $table->string('shopee_seller_sku')->nullable();
            $table->string('product_name')->nullable();
            $table->string('variant_name')->nullable();
            $table->integer('stock_qty');
            $table->timestamps();
        });
    }

    private function runDraft(array $extra = []): string
    {
        return app(MobileVariantRunService::class)->start($extra + [
            'request_key' => (string) Str::uuid(), 'operation' => 'add', 'source_product_id' => '11',
            'seller_sku' => 'NEW', 'variation_values' => [['name' => 'Color', 'value' => 'Red']],
            'prices' => ['agni' => 200],
        ])['run_id'];
    }

    private function snapshots(array $variants, ?callable $duringRead = null, ?\Exception $targetFailure = null,
        ?\Exception $tiktokFailure = null): void
    {
        [$agni, $gita] = MobileVariantRunService::ACCOUNT_KEYS;
        $gateway = $this->mock(MobileVariantShopeeGateway::class);
        $gateway->shouldReceive('snapshot')->once()->with($agni, \Mockery::type('array'), \Mockery::type(\App\Services\MobileVariantScanBudget::class))
            ->andReturnUsing(function () use ($variants, $duringRead) {
                if ($duringRead) {
                    $duringRead();
                }
                return ['shop_id' => '1', 'product_id' => '11', 'product_name' => 'Fresh',
                    'variants' => $variants, 'sku_owners' => []];
            });
        $gateway->shouldReceive('snapshot')->once()->with($gita, \Mockery::type('array'), \Mockery::type(\App\Services\MobileVariantScanBudget::class))
            ->andThrow($targetFailure ?? new DomainException('Ambiguous target'));
        $tiktok = $this->mock(MobileVariantTiktokGateway::class);
        if ($tiktokFailure) $tiktok->shouldReceive('snapshot')->once()->andThrow($tiktokFailure);
        else $tiktok->shouldReceive('snapshot')->once()
            ->andReturn(['shop_id' => '3', 'product_id' => null, 'variants' => [], 'sku_owners' => []]);
    }

    #[DataProvider('balances')]
    public function test_add_pins_fresh_identities_and_records_stock_once(int $qty): void
    {
        $id = $this->runDraft(['initial_stock' => $qty]);
        $this->snapshots([], function () use ($id) {
            $this->assertSame('prepare', app(MobileVariantRunService::class)->step($id)['phase']);
        }, $qty === 0 ? new \Illuminate\Http\Client\ConnectionException('Target unavailable') : null);
        app(MobileVariantShopeeGateway::class)->shouldReceive('prepare')->once()->andReturn([]);
        $service = app(MobileVariantRunService::class);
        $prepared = $service->step($id);
        $this->assertSame('stock_recording', $prepared['phase']);
        $state = json_decode(DB::table('mobile_variant_runs')->where('id', $id)->value('state'), true);
        $this->assertSame('1', $state['source_pin']['shop_id']);
        $this->assertSame('11', $state['source_pin']['product_id']);
        $this->assertSame(['add','blocked','skip'], array_values(array_column($state['plan']['accounts'], 'action')));
        $this->assertDatabaseCount('stock_master', 0);
        $ready = $service->step($id);
        $this->assertSame('agni_submitting', $ready['phase']);
        $this->assertSame($ready, $service->show($id));
        $this->assertDatabaseHas('stock_master', ['id' => $ready['stock_master_id'], 'stock_qty' => $qty, 'product_name' => 'Fresh']);
        $this->assertDatabaseCount('stock_adjustments', $qty ? 1 : 0);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_conflicting_source_blocks_before_stock_recording(): void
    {
        $id = $this->runDraft(['initial_stock' => 5]);
        $this->snapshots([['id' => '22', 'seller_sku' => 'NEW', 'variation_values' => []]]);
        $service = app(MobileVariantRunService::class);
        $this->assertSame('blocked', $service->step($id)['status']);
        $this->assertSame('blocked', $service->step($id)['status']);
        $this->assertDatabaseCount('stock_master', 0);
    }

    public function test_known_target_snapshot_failures_explain_deleted_gita_parent_and_invalid_tiktok_package(): void
    {
        $id = $this->runDraft(['initial_stock' => 0]);
        $this->snapshots([], null, new DomainException('Produk Gita yang terkait telah dihapus.'),
            new DomainException('Kontrak paket SKU TikTok tidak valid.'));

        $prepared = app(MobileVariantRunService::class)->step($id);
        $this->assertSame('stock_recording', $prepared['phase']);
        $this->assertSame('Produk Gita yang terkait telah dihapus.',
            $prepared['accounts'][MobileVariantRunService::ACCOUNT_KEYS[1]]['reason']);
        $this->assertSame('Kontrak paket SKU TikTok tidak valid.',
            $prepared['accounts'][MobileVariantRunService::ACCOUNT_KEYS[2]]['reason']);
        $this->assertStringContainsString('Produk Gita yang terkait telah dihapus.', $prepared['progress'][1]['message']);
        $this->assertStringContainsString('Kontrak paket SKU TikTok tidak valid.', $prepared['progress'][2]['message']);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_stock_master_sku_conflict_explains_why_a_unique_seller_sku_is_required(): void
    {
        DB::table('stock_master')->insert(['internal_sku' => 'NEW', 'stock_qty' => 10]);
        $id = $this->runDraft(['initial_stock' => 0]);
        $this->snapshots([]);

        $blocked = app(MobileVariantRunService::class)->step($id);
        $this->assertSame('blocked', $blocked['phase']);
        $this->assertSame(['seller_sku'], $blocked['required_fields']);
        $this->assertSame('SKU penjual sudah dipakai produk lain di Stock Master. Isi SKU yang unik.', $blocked['message']);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_expired_source_scan_is_persisted_and_cannot_open_stock_on_reload(): void
    {
        $id = $this->runDraft(['initial_stock' => 5]);
        $this->snapshots([], fn () => $this->travel(181)->seconds());
        $first = app(MobileVariantRunService::class)->step($id);
        $this->assertSame('blocked', $first['phase']);
        $this->assertStringContainsString('waktu', $first['accounts'][MobileVariantRunService::ACCOUNT_KEYS[0]]['reason']);
        $this->assertSame($first, app(MobileVariantRunService::class)->show($id));
        $this->assertSame($first, app(MobileVariantRunService::class)->step($id));
        $this->assertDatabaseCount('stock_master', 0);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    public function test_edit_retains_mapped_stock_and_ledger(): void
    {
        $stock = DB::table('stock_master')->insertGetId(['internal_sku' => 'OLD', 'stock_qty' => 8]);
        DB::table('marketplace_listings')->insert(['stock_master_id' => $stock,
            'account_key' => MobileVariantRunService::ACCOUNT_KEYS[0], 'channel' => 'shopee',
            'remote_product_id' => '11', 'remote_variant_id' => '22',
            'remote_identity_hash' => hash('sha256', 'existing'), 'is_active' => true]);
        $id = $this->runDraft(['operation' => 'edit', 'source_variant_id' => '22']);
        $this->snapshots([['id' => '22', 'seller_sku' => 'OLD', 'variation_values' => []]]);
        $service = app(MobileVariantRunService::class);
        $service->step($id);
        $state = json_decode(DB::table('mobile_variant_runs')->where('id', $id)->value('state'), true);
        $this->assertSame('OLD', $state['source_pin']['variant']['seller_sku']);
        $ready = $service->step($id);
        $this->assertSame('agni_submitting', $ready['phase']);
        $this->assertSame($stock, $ready['stock_master_id']);
        $this->assertDatabaseHas('stock_master', ['id' => $stock, 'stock_qty' => 8, 'internal_sku' => 'OLD']);
        $this->assertDatabaseCount('stock_adjustments', 0);
    }
}
