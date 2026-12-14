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
}
