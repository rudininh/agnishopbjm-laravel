<?php

namespace Tests\Feature;

use App\Services\MobileVariantShopeeGateway;
use App\Services\MobileVariantTiktokGateway;
use App\Services\StockHubTiktokVariantGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileVariantDeletionRunTest extends TestCase
{
    private const AGNI = 'shopee-agnishopbjm';
    private const GITA = 'shopee-gitacollectionbjm';
    private const TIKTOK = 'tiktok-agnishopbjm';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->artisan('migrate')->assertExitCode(0);
        Http::preventStrayRequests();
        $this->mock(\App\Services\MarketplaceTokenRefreshService::class)
            ->shouldReceive('refreshDueTokens')->zeroOrMoreTimes()->andReturn([
                'status' => 'ok', 'failed' => 0, 'items' => [
                    ['account_key' => self::AGNI, 'status' => 'ok'],
                    ['account_key' => self::GITA, 'status' => 'ok'],
                    ['account_key' => self::TIKTOK, 'status' => 'ok'],
                ],
            ]);
    }

    public function test_replay_and_source_guard_require_the_same_request_and_identity(): void
    {
        $url = '/api/mobile/variant-deletions';
        $input = ['request_key' => (string) Str::uuid(), 'source_product_id' => '100', 'source_variant_id' => '201'];
        $id = $this->postJson($url, $input)->assertOk()->json('data.id');
        $this->postJson($url, $input)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson($url, array_merge($input, ['source_variant_id' => '202']))->assertConflict();
        $this->postJson($url, array_merge($input, ['request_key' => (string) Str::uuid()]))->assertConflict();
        $this->getJson("$url/source/100")->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson("$url/$id/confirm", ['revision' => str_repeat('0', 64), 'confirm_delete' => true])->assertConflict();
        $this->assertDatabaseCount('mobile_variant_deletion_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_lost_gita_response_recovers_without_replay_and_then_advances_in_order(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'lost');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'reconciliation_required');
        $this->assertSame([22], $writes);
        $this->postJson("$base/cancel")->assertConflict();
        $this->getJson($base)->assertOk()->assertJsonPath('data.accounts.'.self::GITA.'.status', 'verified')
            ->assertJsonPath('data.phase', self::TIKTOK);
        $this->assertSame([22], $writes);
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.accounts.'.self::TIKTOK.'.status', 'already_absent')
            ->assertJsonPath('data.phase', self::AGNI);
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'completed');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame([22, 11], $writes);
        $this->assertDatabaseHas('stock_master', ['internal_sku' => 'INT-100-GREEN', 'stock_qty' => 9]);
        $this->assertDatabaseCount('mobile_variant_deletion_attempts', 2);
    }

    public function test_absent_gita_parent_does_not_clear_a_historical_listing_without_shop_provenance(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'absent_gita_parent');

        $this->getJson($base)->assertOk()->assertJsonPath('data.status', 'blocked');

        $this->assertSame([], $writes);
        $this->assertDatabaseCount('mobile_variant_deletion_attempts', 0);
        $this->assertDatabaseHas('marketplace_listings', ['account_key' => self::GITA,
            'remote_product_id' => '200', 'remote_variant_id' => '301', 'is_active' => true]);
        $this->assertDatabaseHas('stock_master', ['internal_sku' => 'INT-100-GREEN', 'stock_qty' => 9]);
    }

    public function test_destination_rejection_releases_guard_and_never_dispatches_agni(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'rejected');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'blocked')
            ->assertJsonPath('data.accounts.'.self::GITA.'.status', 'rejected');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'blocked');
        $this->assertSame([22], $writes);
        $this->assertDatabaseHas('mobile_variant_guards', ['source_product_id' => '100', 'delete_run_id' => null]);
    }

    public function test_a_changed_target_variation_blocks_before_any_write(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'target_drift');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'blocked');
        $this->assertSame([], $writes);
    }

    public function test_agni_drift_before_first_destination_blocks_without_attempt(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'agni_drift');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'blocked');
        $this->assertSame([], $writes);
        $this->assertDatabaseCount('mobile_variant_deletion_attempts', 0);
    }

    public function test_uncertain_destination_is_reserved_after_local_mapping_is_removed(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'lost');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'reconciliation_required');
        DB::table('marketplace_listings')->where('account_key', self::GITA)->delete();

        \App\Services\MobileVariantInterlock::assertTargetAvailable(self::GITA, '200', '99');
        \App\Services\MobileVariantInterlock::assertTargetAvailable(self::TIKTOK, '200');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\ConflictHttpException::class);
        \App\Services\MobileVariantInterlock::assertTargetAvailable(self::GITA, '200', '22');
    }

    public function test_outstanding_orphan_attempt_blocks_preparation_without_a_mobile_attempt(): void
    {
        DB::table('orphan_variant_cleanup_guards')->insert([
            'product_key' => self::GITA.':200', 'run_id' => (string) Str::uuid(), 'status' => 'unverified',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $writes = [];
        $base = $this->preparedRun($writes, 'orphan_pending');
        $this->getJson($base)->assertOk()->assertJsonPath('data.status', 'blocked');
        $this->assertSame([], $writes);
        $this->assertDatabaseCount('mobile_variant_deletion_attempts', 0);
    }

    public function test_a_distinct_source_cannot_prepare_against_a_reserved_gita_parent(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'competing_target');
        $this->getJson($base)->assertOk()->assertJsonPath('data.status', 'blocked');
        $this->assertSame([], $writes);
        $this->assertDatabaseCount('mobile_variant_deletion_attempts', 0);
    }

    public function test_legacy_shopee_sku_writer_cannot_change_a_pinned_gita_parent(): void
    {
        $writes = [];
        $this->preparedRun($writes, 'legacy_shopee_sku');
        config(['shopee.account_key' => self::GITA, 'shopee.host' => 'https://shop.test']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\ConflictHttpException::class);
        app(\App\Services\MarketplaceApiService::class)->updateShopeeModelSku('200', '301', 'new-sku');
    }

    public function test_explicit_shopee_credentials_cannot_bypass_pins_after_token_deactivation(): void
    {
        $writes = [];
        $this->preparedRun($writes, 'legacy_shopee_sku');
        DB::table('shopee_tokens')->update(['is_active' => false]);

        foreach ([['11', '100'], ['22', '200']] as [$shop, $product]) {
            try {
                \App\Services\MobileVariantInterlock::duringShopeeWrite($shop, $product, static fn () => null);
                $this->fail('The pinned signed shop was admitted.');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                Http::assertNotSent(static fn ($request) => $request->method() === 'POST');
            }
        }
        $this->assertSame('unrelated', \App\Services\MobileVariantInterlock::duringShopeeWrite('99', '200', static fn () => 'unrelated'));
    }

    public function test_shop_change_during_source_preflight_blocks_without_journaling_an_attempt(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'destination_shop_drift');

        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'blocked');

        $this->assertSame([], $writes);
        $this->assertDatabaseCount('mobile_variant_deletion_attempts', 0);
    }

    public function test_generated_tiktok_payload_is_blocked_only_for_pinned_shop_and_product(): void
    {
        $writes = [];
        $this->preparedRun($writes, 'generated_payload');
        $input = ['product_id' => '300', 'shop_id' => '33', 'shop_cipher' => 'fake-cipher',
            'access_token' => 'fake-token', 'payload_json' => 'invalid'];
        $this->postJson('/api/tiktok/submit-generated-payload', $input)->assertConflict();
        $this->postJson('/api/tiktok/submit-generated-payload', [...$input, 'product_id' => '999'])->assertUnprocessable();
        $this->postJson('/api/tiktok/submit-generated-payload', [...$input, 'shop_id' => '99'])->assertUnprocessable();
        $this->assertSame([], $writes);
    }

    public function test_rotating_tiktok_image_urls_do_not_block_dispatch_or_readback(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'rotating_urls');
        $this->postJson("$base/step")->assertJsonPath('data.phase', self::TIKTOK);
        $this->postJson("$base/step")->assertJsonPath('data.phase', self::AGNI);
        $this->postJson("$base/step")->assertJsonPath('data.status', 'completed');
        $this->assertSame([22, 33, 11], $writes);
    }

    public function test_changed_tiktok_image_uri_still_blocks_before_dispatch(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'changed_uri');
        $this->postJson("$base/step")->assertJsonPath('data.phase', self::TIKTOK);
        $this->postJson("$base/step")->assertJsonPath('data.status', 'blocked');
        $this->assertSame([22], $writes);
    }

    public function test_pending_tiktok_audit_holds_agni_until_get_only_approved_readback(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'pending');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.phase', self::TIKTOK);
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'reconciliation_required')
            ->assertJsonPath('data.message', 'TikTok sedang meninjau perubahan varian. Tunggu persetujuan di Seller Center, lalu pilih Periksa Status. Penghapusan tidak dikirim ulang.');
        $this->assertSame([22, 33], $writes);
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.phase', self::AGNI);
        $this->assertSame([22, 33], $writes);
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame([22, 33, 11], $writes);
    }

    public function test_tiktok_survivor_weight_drift_blocks_agni_until_exact_readback(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'package_drift');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.phase', self::TIKTOK);
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'reconciliation_required');
        $this->assertSame([22, 33], $writes);
        $this->getJson($base)->assertOk()->assertJsonPath('data.phase', self::AGNI);
        $this->assertSame([22, 33], $writes);
    }

    private function manualAdd(): string
    {
        return $this->postJson('/api/mobile/variant-runs', [
            'request_key' => (string) Str::uuid(), 'operation' => 'add', 'source_product_id' => '100',
            'variation_values' => [['name' => 'Warna', 'value' => 'Biru']],
            'seller_sku' => 'INT-100-BIRU', 'prices' => ['agni' => 10000], 'initial_stock' => 0,
        ])->assertOk()->json('data.run_id');
    }

    public function test_manual_draft_survives_preview_confirmation_and_verified_deletion(): void
    {
        $manual = $this->manualAdd();
        $writes = [];
        $base = $this->preparedRun($writes, 'success');
        foreach (range(1, 3) as $step) {
            $result = $this->postJson("$base/step")->assertOk();
        }
        $result->assertJsonPath('data.status', 'completed');
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $manual, 'delete_run_id' => null]);
        $this->assertDatabaseHas('mobile_variant_runs', ['id' => $manual, 'phase' => 'prepare']);
    }

    public function test_unsent_manual_add_yields_to_deletion_and_returns_after_cancel(): void
    {
        $manual = $this->manualAdd();
        $row = DB::table('mobile_variant_runs')->where('id', $manual);
        $row->update(['status' => 'running']);
        $url = '/api/mobile/variant-deletions';
        $input = ['request_key' => (string) Str::uuid(), 'source_product_id' => '100', 'source_variant_id' => '201'];
        $this->getJson('/api/mobile/variant-runs/source/100')->assertJsonPath('data.can_pause_for_deletion', true);
        $lock = \Illuminate\Support\Facades\Cache::lock('mobile-variant-step:'.$manual, 900);
        $lock->get();
        try {
            $this->postJson($url, $input)->assertConflict();
        } finally {
            $lock->release();
        }
        $id = $this->postJson($url, $input)->assertOk()->json('data.id');
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => null, 'delete_run_id' => $id]);
        $this->postJson("/api/mobile/variant-runs/$manual/step")->assertConflict();
        $this->postJson("$url/$id/cancel")->assertOk();
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $manual, 'delete_run_id' => null]);
        $row->update(['phase' => 'stock_recording']);
        $this->postJson($url, array_merge($input, ['request_key' => (string) Str::uuid()]))->assertConflict();
        Http::assertNothingSent();
    }

    public function test_unused_preview_can_be_cancelled_and_releases_source_guard(): void
    {
        $url = '/api/mobile/variant-deletions';
        $input = ['request_key' => (string) Str::uuid(), 'source_product_id' => '100', 'source_variant_id' => '201'];
        $id = $this->postJson($url, $input)->assertOk()->json('data.id');
        $this->postJson("$url/$id/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson($url, array_merge($input, ['request_key' => (string) Str::uuid()]))->assertOk();
        Http::assertNothingSent();
    }

    public function test_malformed_rejection_is_uncertain_and_retains_guard(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'malformed');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'reconciliation_required');
        $this->postJson("$base/cancel")->assertConflict();
        $this->assertSame([22], $writes);
    }

    /** @dataProvider ambiguousShopeeResponses */
    public function test_ambiguous_shopee_response_remains_uncertain(string $scenario): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, $scenario);
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'reconciliation_required');
        $this->assertSame([22], $writes);
    }

    public static function ambiguousShopeeResponses(): array
    {
        return [['generic_shopee'], ['conflicting_shopee'], ['top_level_success_shopee']];
    }

    public function test_unclassified_tiktok_product_error_is_uncertain(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'generic_tiktok');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.phase', self::TIKTOK);
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'reconciliation_required');
        $this->assertSame([22, 33], $writes);
    }

    public function test_tiktok_refusal_with_top_level_success_is_uncertain(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'top_level_success_tiktok');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.phase', self::TIKTOK);
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'reconciliation_required');
        $this->assertSame([22, 33], $writes);
    }

    public function test_equivalent_tiktok_survivor_measurements_verify_after_marketplace_reformats_units(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'equivalent_units');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.phase', self::TIKTOK);
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.phase', self::AGNI);
        $this->assertSame([22, 33], $writes);
    }

    public function test_destructive_redirect_is_uncertain_and_is_not_followed(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'redirect');
        $this->postJson("$base/step")->assertOk()->assertJsonPath('data.status', 'reconciliation_required');
        Http::assertNotSent(static fn ($request) => str_contains($request->url(), '/redirected'));
        $this->assertSame([22], $writes);
    }

    public function test_option_update_is_journaled_before_send_and_only_read_on_next_cycle(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'success', true);
        $revision = $this->getJson($base)->json('data.revision');
        $this->postJson("$base/confirm", ['revision' => $revision, 'confirm_delete' => true])->assertOk();
        $gateway = $this->app->make(MobileVariantShopeeGateway::class);
        $gateway->shouldReceive('cleanupDeletedOptions')->once()->ordered()->andReturnUsing(
            function ($pin, $receipt, $record) {
                $this->assertSame(self::GITA, $pin['account_key']);
                $this->assertNull($receipt);
                $record(['contract' => 'expected']);
                throw new \RuntimeException('lost response');
            });
        $gateway->shouldReceive('cleanupDeletedOptions')->once()->ordered()->andReturnUsing(
            function ($pin, $receipt) {
                $this->assertSame(self::GITA, $pin['account_key']);
                $this->assertSame(['contract' => 'expected'], $receipt);
                return true;
            });
        $worker = app(\App\Services\MobileVariantAutoAdvanceService::class);
        $worker->processQueue();
        $this->getJson($base)->assertJsonPath('data.status', 'reconciliation_required');
        $worker->processQueue(maxSteps: 1);
        $this->getJson($base)->assertJsonPath('data.phase', self::TIKTOK);
        $this->assertSame([22], $writes);
    }

    public function test_queue_requires_confirmation_and_worker_reconciles_without_duplicate_deletes(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'lost', true);
        $this->app->make(MobileVariantShopeeGateway::class)->shouldReceive('cleanupDeletedOptions')
            ->twice()->andReturn(true);
        $worker = app(\App\Services\MobileVariantAutoAdvanceService::class);
        $this->assertSame(0, $worker->processQueue()['checked']);
        $preview = $this->getJson($base)->assertOk()->json('data');
        $payload = ['revision' => $preview['revision'], 'confirm_delete' => true];
        $this->postJson("$base/confirm", ['revision' => $preview['revision']])->assertUnprocessable();
        $this->postJson("$base/confirm", $payload)->assertOk()->assertJsonPath('data.queued_by_server', true);
        $this->postJson("$base/confirm", $payload)->assertOk();
        $this->postJson("$base/step")->assertConflict();
        $this->getJson('/api/mobile/variant-queue')->assertOk()->assertJsonPath('data.0.operation', 'delete')
            ->assertJsonPath('data.0.status', 'queued')->assertJsonPath('data.0.seller_sku', 'INT-100-GREEN');
        Http::assertNothingSent();
        $this->assertSame(1, $worker->processQueue()['advanced']);
        $this->assertSame([22], $writes);
        $this->getJson($base)->assertJsonPath('data.status', 'reconciliation_required');
        $worker->processQueue();
        $this->assertSame([22, 11], $writes);
        $this->getJson('/api/mobile/variant-queue')->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.accounts.'.self::AGNI.'.status', 'verified');
        $this->assertSame(0, $worker->processQueue()['checked']);
    }

    public function test_existing_live_preview_can_be_queued_and_cancelled_before_worker_dispatch(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'legacy_preview');
        $revision = $this->getJson($base)->json('data.revision');
        $this->postJson("$base/confirm", ['revision' => $revision, 'confirm_delete' => true, 'enqueue' => true])
            ->assertOk()->assertJsonPath('data.queued_by_server', true);
        $this->getJson('/api/mobile/variant-queue')->assertJsonPath('data.0.operation', 'delete');
        $this->postJson("$base/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(0, app(\App\Services\MobileVariantAutoAdvanceService::class)->processQueue()['checked']);
        $this->assertSame([], $writes);
    }

    public function test_queued_deletion_stops_if_owner_changed_after_confirmation(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'success', true);
        $revision = $this->getJson($base)->json('data.revision');
        $this->postJson("$base/confirm", ['revision' => $revision, 'confirm_delete' => true])->assertOk();
        DB::table('marketplace_listings')->where('account_key', self::AGNI)->update(['seller_sku' => 'OTHER']);
        app(\App\Services\MobileVariantAutoAdvanceService::class)->processQueue();
        $this->getJson($base)->assertJsonPath('data.status', 'blocked');
        $this->assertSame([], $writes);
    }

    public function test_legacy_exact_sku_preview_and_worker_use_verified_ids_without_creating_mappings(): void
    {
        $writes = [];
        $base = $this->preparedRun($writes, 'legacy_sku', true);
        $preview = $this->getJson($base)->assertOk()->assertJsonPath('data.status', 'ready')->json('data');
        $this->assertSame('INT-100-GREEN', $preview['seller_sku']);
        Http::assertNothingSent();
        $this->postJson("$base/confirm", ['revision' => $preview['revision'], 'confirm_delete' => true])->assertOk();
        $this->app->make(MobileVariantShopeeGateway::class)->shouldReceive('cleanupDeletedOptions')->twice()->andReturn(true);
        app(\App\Services\MobileVariantAutoAdvanceService::class)->processQueue();
        $this->getJson($base)->assertJsonPath('data.status', 'completed');
        $this->assertSame([22, 11], $writes);
        $this->assertDatabaseCount('marketplace_listings', 0);
    }

    public function test_legacy_duplicate_sku_is_refused_without_reserving_the_product(): void
    {
        $writes = [];
        $this->preparedRun($writes, 'legacy_duplicate', true);
        $this->assertDatabaseCount('mobile_variant_deletion_runs', 0);
        Http::assertNothingSent();
    }

    private function preparedRun(array &$writes, string $scenario, bool $queued = false): string
    {
        Schema::create('stock_master', function (Blueprint $table): void {
            $table->id();
            $table->string('internal_sku');
            $table->string('shopee_seller_sku')->nullable();
            $table->string('variant_name')->nullable();
            $table->integer('stock_qty');
        });
        $stock = DB::table('stock_master')->insertGetId(['internal_sku' => 'INT-100-GREEN', 'stock_qty' => 9]);
        $shops = [self::AGNI => 11, self::GITA => 22];
        $products = [11 => '100', 22 => '200'];
        $variants = [11 => '201', 22 => '301'];
        $removed = [];
        $reads = [];
        foreach ($shops as $account => $shop) {
            config(['marketplace_accounts.accounts.'.$account => [
                'enabled' => true, 'channel' => 'shopee', 'credentials' => [
                    'partner_id' => 123, 'partner_key' => 'test-secret', 'host' => 'https://shop.test', 'redirect_url' => 'https://local.test',
                ],
            ]]);
            DB::table('shopee_tokens')->insert([
                'account_key' => $account, 'shop_id' => $shop, 'access_token' => 'token-'.$shop,
                'is_active' => true, 'access_token_expire_at' => now()->addHour(),
            ]);
            DB::table('marketplace_listings')->insert([
                'account_key' => $account, 'channel' => 'shopee', 'stock_master_id' => $stock,
                'remote_product_id' => $products[$shop], 'remote_variant_id' => $variants[$shop],
                'remote_identity_hash' => hash('sha256', $account), 'seller_sku' => 'INT-100-GREEN', 'is_active' => true,
            ]);
        }
        if (in_array($scenario, ['legacy_sku', 'legacy_duplicate'], true)) {
            DB::table('marketplace_listings')->delete();
            Schema::table('stock_master', function (Blueprint $t) {
                $t->string('shopee_product_id')->nullable();
                $t->string('shopee_sku')->nullable();
                $t->timestamps();
            });
            DB::table('stock_master')->update(['shopee_product_id' => '200', 'shopee_sku' => '301', 'shopee_seller_sku' => 'INT-100-GREEN']);
            Schema::create('shopee_product', function (Blueprint $t) {
                $t->string('item_id'); $t->string('shop_id'); $t->string('status');
            });
            Schema::create('shopee_product_model', function (Blueprint $t) {
                $t->string('item_id'); $t->string('model_id'); $t->string('model_sku');
            });
            foreach ($products as $shop => $product) {
                DB::table('shopee_product')->insert(['shop_id' => $shop, 'item_id' => $product, 'status' => 'NORMAL']);
                DB::table('shopee_product_model')->insert(['item_id' => $product, 'model_id' => $variants[$shop], 'model_sku' => 'INT-100-GREEN']);
            }
            if ($scenario === 'legacy_duplicate') {
                DB::table('shopee_product_model')->insert(['item_id' => '100', 'model_id' => '202', 'model_sku' => 'INT-100-GREEN']);
            }
        }
        $rows = static function (int $shop) use ($variants, &$removed): array {
            $id = $variants[$shop];
            $models = [['model_id' => (int) $id + 1, 'model_name' => 'Blue', 'model_sku' => 'INT-100-BLUE']];
            if (! isset($removed[$shop])) {
                $models[] = ['model_id' => (int) $id, 'model_name' => 'Green', 'model_sku' => 'INT-100-GREEN'];
            }
            return $models;
        };
        $this->mock(MobileVariantShopeeGateway::class)->shouldReceive('snapshot')
            ->andReturnUsing(static function (string $account) use ($shops, $products, $rows, &$reads, $scenario): array {
                $shop = $shops[$account];
                if ($scenario === 'absent_gita_parent' && $account === self::GITA) {
                    return ['shop_id' => (string) $shop, 'product_id' => null, 'variants' => [], 'sku_owners' => []];
                }
                $reads[$shop] = ($reads[$shop] ?? 0) + 1;
                $drift = (($scenario === 'target_drift' && $shop === 22) || ($scenario === 'agni_drift' && $shop === 11)) && $reads[$shop] > 1;
                $variants = array_map(static fn (array $model): array => [
                    'id' => (string) $model['model_id'], 'seller_sku' => $model['model_sku'],
                    'variation_values' => [['name' => 'Color', 'value' => $drift && $model['model_name'] === 'Green' ? 'Red' : $model['model_name']]],
                ], $rows($shop));
                return ['shop_id' => (string) $shop, 'product_id' => $products[$shop], 'variants' => $variants, 'sku_owners' => []];
            });
        $tiktok = null;
        if (in_array($scenario, ['rotating_urls', 'changed_uri', 'pending', 'package_drift', 'equivalent_units', 'generic_tiktok', 'top_level_success_tiktok', 'generated_payload'], true)) {
            $tiktok = $this->tiktokFixture($stock, $scenario);
        } else {
            $this->mock(MobileVariantTiktokGateway::class)->shouldReceive('snapshot')->andReturn([
                'shop_id' => '33', 'product_id' => null, 'variants' => [], 'sku_owners' => [],
            ]);
        }
        Http::fake(function ($request, array $options) use (&$writes, &$removed, &$reads, $rows, $scenario, $tiktok): mixed {
            if (str_contains($request->url(), 'tt.test')) {
                if ($request->method() === 'GET') {
                    return Http::response(['code' => 0, 'data' => ['product' => $tiktok]]);
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertDatabaseHas('mobile_variant_deletion_attempts', ['account_key' => self::TIKTOK]);
                $this->assertSame(['402'], array_column($request['skus'], 'id'));
                $this->assertSame($tiktok['skus'][1]['inventory'], $request['skus'][0]['inventory']);
                $this->assertSame('v2', $request['category_version']);
                foreach (['sku_weight', 'sku_dimensions', 'pre_sale'] as $field) {
                    $this->assertSame($tiktok['skus'][1][$field], $request['skus'][0][$field]);
                }
                $writes[] = 33;
                if ($scenario === 'generic_tiktok') return Http::response(['code' => 12059999, 'message' => 'Unclassified error']);
                if ($scenario === 'top_level_success_tiktok') return Http::response(['code' => 12052217, 'status' => 'success']);
                return Http::response(['code' => 0, 'data' => []]);
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $shop = (int) $query['shop_id'];
            if (str_contains($request->url(), 'get_item_base_info')) {
                return Http::response(['error' => '', 'response' => ['item_list' => [[
                    'item_id' => (int) $request['item_id_list'], 'item_status' => 'NORMAL',
                ]]]]);
            }
            if ($request->method() === 'GET') {
                if ($scenario === 'destination_shop_drift' && $shop === 11 && $reads[11] > 1) {
                    DB::table('shopee_tokens')->where('account_key', self::GITA)->update(['shop_id' => 44]);
                }
                return Http::response(['error' => '', 'response' => ['model' => $rows($shop)]]);
            }
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseHas('mobile_variant_deletion_attempts', ['account_key' => $shop === 22 ? self::GITA : self::AGNI]);
            $writes[] = $shop;
            if ($shop === 22 && $scenario === 'rejected') {
                return Http::response(['error' => 'product.error_busi', 'message' => 'secret=https://shop.test']);
            }
            if ($shop === 22 && $scenario === 'malformed') {
                return Http::response(['error' => 'product.error_busi', 'message' => ['unexpected']]);
            }
            if ($shop === 22 && $scenario === 'generic_shopee') {
                return Http::response(['error' => 'product.error', 'message' => 'Unclassified error']);
            }
            if ($shop === 22 && $scenario === 'conflicting_shopee') {
                return Http::response(['error' => 'product.error_busi', 'response' => ['deleted' => true]]);
            }
            if ($shop === 22 && $scenario === 'top_level_success_shopee') {
                return Http::response(['error' => 'product.error_busi', 'deleted' => true]);
            }
            if ($shop === 22 && $scenario === 'redirect') {
                if (($options['allow_redirects'] ?? true) !== false) $writes[] = 'redirect_allowed';
                return Http::response('', 307, ['Location' => 'https://shop.test/redirected']);
            }
            $removed[$shop] = true;
            if ($shop === 22 && $scenario === 'lost') throw new ConnectionException('unexpected signed URL');
            return Http::response(['error' => '', 'response' => []]);
        });
        $base = '/api/mobile/variant-deletions';
        $response = $this->postJson($base, [
            ...($queued ? ['local_preview' => true, 'seller_sku' => 'INT-100-GREEN'] : []),
            'request_key' => (string) Str::uuid(), 'source_product_id' => '100', 'source_variant_id' => '201',
        ]);
        if ($scenario === 'legacy_duplicate') {
            $response->assertConflict();
            return $base;
        }
        $id = $response->assertOk()->json('data.id');
        $base .= '/'.$id;
        if ($queued) return $base;
        if ($scenario === 'competing_target') {
            $competitor = app(\App\Services\MobileVariantDeletionRunService::class)->start([
                'request_key' => (string) Str::uuid(), 'source_product_id' => '999', 'source_variant_id' => '998',
            ]);
            DB::table('mobile_variant_deletion_runs')->where('id', $competitor['id'])->update(['state' => json_encode([
                'plan' => ['pins' => [self::GITA => ['product_id' => '200', 'shop_id' => '22']]],
            ])]);
        }
        if (in_array($scenario, ['orphan_pending', 'competing_target', 'absent_gita_parent'], true)) {
            $this->postJson("$base/prepare")->assertOk();
            return $base;
        }
        $revision = $this->postJson("$base/prepare")->assertOk()->assertJsonPath('data.status', 'ready')->json('data.revision');
        if ($scenario === 'legacy_preview') return $base;
        $this->postJson("$base/confirm", ['revision' => str_repeat('0', 64), 'confirm_delete' => true])->assertConflict();
        $this->postJson("$base/confirm", ['revision' => $revision, 'confirm_delete' => true])->assertOk();
        $this->assertSame([], $writes);
        return $base;
    }

    private function tiktokFixture(int $stock, string $scenario): array
    {
        Schema::create('tiktok_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('account_key');
            $table->string('access_token');
            $table->string('shop_id');
            $table->timestamp('expire_at');
            $table->boolean('is_active');
        });
        Schema::create('tiktok_shops', function (Blueprint $table): void {
            $table->id();
            $table->string('shop_id');
            $table->string('cipher');
            $table->timestamps();
        });
        DB::table('tiktok_tokens')->insert([
            'account_key' => self::TIKTOK, 'access_token' => 'tt-token', 'shop_id' => '33', 'expire_at' => now()->addDay(), 'is_active' => true,
        ]);
        DB::table('tiktok_shops')->insert(['shop_id' => '33', 'cipher' => 'test-cipher']);
        config(['marketplace_accounts.accounts.'.self::TIKTOK => ['enabled' => true, 'channel' => 'tiktok', 'credentials' => [
            'app_key' => 'test-app', 'app_secret' => 'test-secret', 'auth_host' => 'https://tt.test', 'api_host' => 'https://tt.test',
            'redirect_url' => 'https://local.test', 'warehouse_id' => 'wh',
        ]]]);
        config(['tiktok.app_key' => 'test-app', 'tiktok.app_secret' => 'test-secret',
            'tiktok.auth_host' => 'https://tt.test', 'tiktok.api_host' => 'https://tt.test']);
        DB::table('marketplace_listings')->insert([
            'account_key' => self::TIKTOK, 'channel' => 'tiktok', 'stock_master_id' => $stock,
            'remote_product_id' => '300', 'remote_variant_id' => '401', 'remote_identity_hash' => hash('sha256', self::TIKTOK),
            'seller_sku' => 'INT-100-GREEN', 'is_active' => true,
        ]);
        $variants = $skus = [];
        foreach ([401 => 'Green', 402 => 'Blue'] as $id => $color) {
            $variants[] = ['id' => (string) $id, 'seller_sku' => 'INT-100-'.strtoupper($color),
                'variation_values' => [['name' => 'Color', 'value' => $color]]];
            $skus[] = ['id' => (string) $id, 'seller_sku' => 'INT-100-'.strtoupper($color),
                'sales_attributes' => [['id' => 'color', 'name' => 'Color', 'value_name' => $color]],
                'price' => ['currency' => 'IDR', 'sale_price' => '10000'],
                'sku_weight' => ['value' => '0.5', 'unit' => 'KILOGRAM'],
                'sku_dimensions' => ['length' => '5.08', 'width' => '2.54', 'height' => '2.54', 'unit' => 'CENTIMETER'],
                'pre_sale' => ['type' => 'NONE'],
                'inventory' => [['warehouse_id' => 'wh', 'quantity' => 2]]];
        }
        if (in_array($scenario, ['rotating_urls', 'changed_uri'], true)) {
            $snapshot = static function (string $version, string $uri) use ($skus, $variants): array {
                $skus[1]['sales_attributes'][0]['sku_img'] = ['uri' => $uri,
                    'urls' => ["https://example.test/img/$version"], 'thumb_urls' => ["https://example.test/thumb/$version"]];
                return ['shop_id' => '33', 'product_id' => '300', 'variants' => $variants, 'sku_owners' => [],
                    'detail' => ['id' => '300', 'skus' => $skus]];
            };
            $this->mock(MobileVariantTiktokGateway::class)->shouldReceive('snapshot')->andReturn(
                $snapshot('preview', 'img/blue'), $snapshot('send', $scenario === 'changed_uri' ? 'img/red' : 'img/blue'));
            $readback = $this->mock(StockHubTiktokVariantGateway::class);
            $readback->shouldReceive('assertTargetShop')->with('33');
            if ($scenario === 'rotating_urls') {
                $remaining = $snapshot('readback', 'img/blue')['detail']['skus'][1];
                $readback->shouldReceive('target')->with('300', true, '33')->once()->andReturn(['id' => '300', 'skus' => [$remaining]]);
            }
            return ['id' => '300', 'skus' => $skus];
        }
        $this->mock(MobileVariantTiktokGateway::class)->shouldReceive('snapshot')->andReturn([
            'shop_id' => '33', 'product_id' => '300', 'variants' => $variants, 'sku_owners' => [],
            'detail' => ['id' => '300', 'skus' => $skus],
        ]);
        $readback = $this->mock(StockHubTiktokVariantGateway::class);
        $readback->shouldReceive('targetShop')->andReturn('33');
        $readback->shouldReceive('assertTargetShop')->with('33');
        if (in_array($scenario, ['generic_tiktok', 'top_level_success_tiktok', 'generated_payload'], true)) {
            $readback->shouldReceive('target')->never();
            return ['id' => '300', 'skus' => $skus];
        }
        if ($scenario === 'equivalent_units') {
            $reformatted = $skus[1];
            $reformatted['sku_weight'] = ['value' => '500', 'unit' => 'GRAM'];
            $reformatted['sku_dimensions'] = ['length' => '2', 'width' => '1', 'height' => '1', 'unit' => 'INCH'];
            $readback->shouldReceive('target')->with('300', true, '33')->once()->andReturn(['id' => '300', 'skus' => [$reformatted]]);
            return ['id' => '300', 'skus' => $skus];
        }
        $first = $readback->shouldReceive('target')->with('300', true, '33')->once()->ordered();
        if ($scenario === 'package_drift') {
            $changed = $skus[1];
            $changed['sku_weight']['value'] = '0.8';
            $first->andReturn(['id' => '300', 'skus' => [$changed]]);
        } else {
            $first->andThrow(new \DomainException('Produk TikTok memiliki perubahan tertunda atau belum aktif. Selesaikan pemeriksaan di Seller Center.'));
        }
        $readback->shouldReceive('target')->with('300', true, '33')->once()->ordered()->andReturn(['id' => '300', 'skus' => [$skus[1]]]);
        return ['id' => '300', 'skus' => $skus];
    }
}
