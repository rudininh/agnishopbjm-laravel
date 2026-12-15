<?php

namespace Tests\Feature;

use App\Services\MarketplaceTokenRefreshService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileVariantDeletionTokenRefreshTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->artisan('migrate')->assertExitCode(0);
    }

    public function test_prepare_stops_when_a_required_account_cannot_refresh(): void
    {
        $this->mock(MarketplaceTokenRefreshService::class)->shouldReceive('refreshDueTokens')->once()->andReturn([
            'status' => 'warning', 'failed' => 1, 'items' => [
                ['account_key' => 'shopee-agnishopbjm', 'status' => 'ok'],
                ['account_key' => 'shopee-gitacollectionbjm', 'status' => 'error'],
                ['account_key' => 'tiktok-agnishopbjm', 'status' => 'ok'],
            ],
        ]);

        $this->postJson('/api/mobile/variant-deletions/'.Str::uuid().'/prepare')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Penyegaran token Shopee GitaCollectionBJM gagal. Periksa koneksi akun marketplace.');
    }

    public function test_prepare_reaches_run_after_all_accounts_have_usable_tokens(): void
    {
        $this->mock(MarketplaceTokenRefreshService::class)->shouldReceive('refreshDueTokens')->once()->andReturn([
            'status' => 'ok', 'failed' => 0, 'items' => [
                ['account_key' => 'shopee-agnishopbjm', 'status' => 'ok'],
                ['account_key' => 'shopee-gitacollectionbjm', 'status' => 'ok'],
                ['account_key' => 'tiktok-agnishopbjm', 'status' => 'ok'],
            ],
        ]);

        $this->postJson('/api/mobile/variant-deletions/'.Str::uuid().'/prepare')->assertNotFound();
    }

    public function test_step_stops_before_dispatch_when_agni_token_refresh_fails(): void
    {
        $this->mock(MarketplaceTokenRefreshService::class)->shouldReceive('refreshDueTokens')->once()->andReturn([
            'status' => 'warning', 'failed' => 1, 'items' => [
                ['account_key' => 'shopee-agnishopbjm', 'status' => 'error'],
                ['account_key' => 'shopee-gitacollectionbjm', 'status' => 'ok'],
                ['account_key' => 'tiktok-agnishopbjm', 'status' => 'ok'],
            ],
        ]);

        $this->postJson('/api/mobile/variant-deletions/'.Str::uuid().'/step')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Penyegaran token Shopee AgniShopBJM gagal. Periksa koneksi akun marketplace.');
        $this->assertDatabaseCount('mobile_variant_deletion_attempts', 0);
    }

    public function test_step_checks_the_run_after_all_tokens_are_refreshed(): void
    {
        $this->mock(MarketplaceTokenRefreshService::class)->shouldReceive('refreshDueTokens')->once()->andReturn([
            'status' => 'ok', 'failed' => 0, 'items' => [
                ['account_key' => 'shopee-agnishopbjm', 'status' => 'ok'],
                ['account_key' => 'shopee-gitacollectionbjm', 'status' => 'ok'],
                ['account_key' => 'tiktok-agnishopbjm', 'status' => 'ok'],
            ],
        ]);

        $this->postJson('/api/mobile/variant-deletions/'.Str::uuid().'/step')->assertNotFound();
    }
}
