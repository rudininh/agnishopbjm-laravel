<?php

namespace Tests\Feature;

use App\Services\MarketplaceTokenRefreshService;
use App\Services\MobileVariantShopeeGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileVariantTokenRefreshTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->artisan('migrate')->assertExitCode(0);
        Http::preventStrayRequests();
    }

    public function test_opening_add_or_edit_form_refreshes_all_accounts_before_reading_agni_tiers(): void
    {
        $this->mock(MarketplaceTokenRefreshService::class)->shouldReceive('refreshDueTokens')->once()
            ->andReturn($this->refreshResult('shopee-gitacollectionbjm', 'error'));
        $this->mock(MobileVariantShopeeGateway::class)->shouldNotReceive('tierDefinitions');

        $this->getJson('/api/mobile/variant-runs/source/100/tiers')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Penyegaran token Shopee GitaCollectionBJM gagal. Periksa koneksi akun marketplace.');
        Http::assertNothingSent();
    }

    public function test_add_or_edit_step_stops_before_marketplace_work_if_tiktok_refresh_fails(): void
    {
        $runId = $this->postJson('/api/mobile/variant-runs', [
            'request_key' => (string) Str::uuid(), 'operation' => 'add', 'source_product_id' => '100',
            'variation_values' => [['name' => 'Warna', 'value' => 'Biru']],
            'seller_sku' => 'INT-100-BIRU', 'prices' => ['agni' => 50000], 'initial_stock' => 0,
        ])->assertOk()->json('data.run_id');
        $this->mock(MarketplaceTokenRefreshService::class)->shouldReceive('refreshDueTokens')->once()
            ->andReturn($this->refreshResult('tiktok-agnishopbjm', 'error'));

        $this->postJson('/api/mobile/variant-runs/'.$runId.'/step')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Penyegaran token TikTok AgniShopBJM gagal. Periksa koneksi akun marketplace.');
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_tiers_are_read_after_all_tokens_are_ready(): void
    {
        $this->mock(MarketplaceTokenRefreshService::class)->shouldReceive('refreshDueTokens')->once()
            ->andReturn($this->refreshResult());
        $this->mock(MobileVariantShopeeGateway::class)->shouldReceive('tierDefinitions')
            ->once()->with('100')->andReturn(['tiers' => [['name' => 'Warna']], 'variants' => []]);

        $this->getJson('/api/mobile/variant-runs/source/100/tiers')->assertOk()
            ->assertJsonPath('data.tiers.0.name', 'Warna');
    }

    private function refreshResult(?string $failed = null, string $failure = 'error'): array
    {
        return ['status' => $failed ? 'warning' : 'ok', 'items' => array_map(
            static fn (string $key): array => ['account_key' => $key,
                'status' => $key === $failed ? $failure : 'ok'],
            ['shopee-agnishopbjm', 'shopee-gitacollectionbjm', 'tiktok-agnishopbjm']
        )];
    }
}
