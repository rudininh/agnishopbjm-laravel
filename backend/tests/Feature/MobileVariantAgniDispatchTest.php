<?php

namespace Tests\Feature;

use App\Services\MarketplaceStockMirrorTransport;
use App\Services\MobileVariantRunService;
use App\Services\MobileVariantShopeeGateway;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileVariantAgniDispatchTest extends TestCase
{
    private const AGNI = 'shopee-agnishopbjm';

    private string $databaseFile;

    private string $runId;

    private string $shop = '11';

    private array $posts = [];

    private bool $readUnavailable = false;

    private bool $tokenExpired = false;

    private ?string $readFailure = null;

    private array $options = [['option' => 'Red']];

    private array $models = [[
        'model_id' => 101, 'tier_index' => [0], 'model_sku' => 'OLD',
        'price_info' => [['original_price' => 50000]],
        'stock_info_v2' => ['seller_stock' => [['stock' => 5]]],
    ]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->databaseFile = tempnam(sys_get_temp_dir(), 'agni-dispatch-');
        foreach (['dispatcher', 'observer'] as $connection) {
            config(["database.connections.$connection" => [
                'driver' => 'sqlite', 'database' => $this->databaseFile, 'foreign_key_constraints' => true,
            ]]);
        }
        config(['shopee_mass_upload.stb_control_url' => '']);
        DB::setDefaultConnection('dispatcher');
        $this->artisan('migrate')->assertExitCode(0);
        Schema::create('stock_master', function (Blueprint $table) {
            $table->id();
            $table->string('internal_sku');
            $table->integer('stock_qty');
        });

        $transport = $this->getMockBuilder(MarketplaceStockMirrorTransport::class)
            ->disableOriginalConstructor()->onlyMethods(['context'])->getMock();
        $transport->method('context')->willReturnCallback(function (string $account): array {
            $this->assertSame(self::AGNI, $account);
            if ($this->tokenExpired) throw new \App\Services\MarketplaceTokenExpired();

            return ['shop_id' => $this->shop, 'token' => 'fake-token', 'config' => [
                'host' => 'https://agni.invalid', 'partner_key' => 'fake-key', 'partner_id' => 1,
            ]];
        });
        $this->app->instance(MarketplaceStockMirrorTransport::class, $transport);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        DB::purge('dispatcher');
        DB::purge('observer');
        parent::tearDown();
        unlink($this->databaseFile);
    }

    public function test_stale_tier_readback_stays_at_same_kind_until_get_proves_it(): void
    {
        $this->fakeShopee(fn () => Http::response(['error' => '', 'response' => []]));
        $this->startPlannedRun();
        $this->step();
        $this->assertSame(0, $this->state()['agni_cursor']);
        $this->assertDatabaseHas('mobile_variant_attempts', ['mutation_kind' => 'update_tier_variation', 'outcome' => 'submitted_unverified']);

        $this->options[] = ['option' => 'Blue'];
        $this->step();
        $this->assertSame(1, $this->state()['agni_cursor']);
        $this->assertSame(['update_tier_variation'], $this->posts);
    }

    public function test_add_model_uses_verified_remote_id_and_keeps_opening_stock_unlinked(): void
    {
        $this->options[] = ['option' => 'Blue'];
        $this->fakeShopee(function (): mixed {
            $this->showNewModel();

            return Http::response(['error' => '', 'response' => ['model_id' => 999]]);
        });
        $this->startPlannedRun();
        $this->step();

        $state = $this->state();
        $this->assertSame(1, $state['agni_cursor']);
        $this->assertSame('202', $state['agni_verified_variant_id']);
        $this->assertNull($state['agni_plan']['variant_id']);
        $this->assertSame(['add_model'], $this->posts);
        $this->step();
        $this->assertSame(['add_model'], $this->posts);
        $this->assertDatabaseCount('marketplace_listings', 0);
    }

    public function test_edit_verifies_each_kind_independently(): void
    {
        $this->fakeShopee(function (string $kind): mixed {
            match ($kind) {
                'update_model' => $this->models[0]['model_sku'] = 'NEW',
                'update_price' => $this->models[0]['price_info'][0]['original_price'] = 70000,
                'update_stock' => $this->models[0]['stock_info_v2']['seller_stock'][0]['stock'] = 4,
            };

            return Http::response(['error' => '', 'response' => []]);
        });
        $this->startPlannedRun('edit');
        $kinds = ['update_model', 'update_price', 'update_stock'];
        foreach ($kinds as $cursor => $kind) {
            $this->step();
            $this->assertSame($cursor + 1, $this->state()['agni_cursor']);
            $this->assertSame(array_slice($kinds, 0, $cursor + 1), $this->posts);
            $this->assertDatabaseHas('mobile_variant_attempts', [
                'run_id' => $this->runId, 'account_key' => self::AGNI, 'mutation_kind' => $kind,
                'outcome' => 'verified',
            ]);
        }
        $this->assertSame('101', $this->state()['agni_verified_variant_id']);
        $this->assertDatabaseCount('mobile_variant_attempts', 3);
    }

    public function test_explicit_rejection_blocks_the_source_without_linking_stock(): void
    {
        $this->fakeShopee(fn () => Http::response(['error' => 'product.error', 'message' => 'Rejected']));
        $this->startPlannedRun();
        $this->assertSame('blocked', $this->step()['phase']);
        $this->assertSame('blocked', $this->step()['status']);
        $this->assertSame('marketplace_rejected', $this->step()['accounts'][self::AGNI]['reason_code'] ?? null);
        $this->assertSame(0, $this->state()['agni_cursor']);
        $this->assertSame(['update_tier_variation'], $this->posts);
        $this->assertDatabaseHas('mobile_variant_attempts', ['outcome' => 'rejected']);
        $this->assertDatabaseHas('stock_master', ['id' => 1, 'stock_qty' => 4]);
        $this->assertDatabaseCount('marketplace_listings', 0);
    }

    public function test_busy_tier_retry_uses_a_new_attempt_after_fresh_catalog_read(): void
    {
        $this->options[] = ['option' => 'Green'];
        $this->models[] = [
            'model_id' => 102, 'tier_index' => [1], 'model_sku' => 'OLD2',
            'price_info' => [['original_price' => 50000]],
            'stock_info_v2' => ['seller_stock' => [['stock' => 5]]],
        ];
        $tierPosts = 0;
        $this->fakeShopee(function (string $kind) use (&$tierPosts): mixed {
            if ($kind === 'add_model') return Http::response(['error' => 'product.invalid']);
            $this->assertSame('update_tier_variation', $kind);
            if (++$tierPosts === 1) {
                return Http::response(['error' => 'product.error_busi']);
            }
            $this->options[] = ['option' => 'Blue'];
            return Http::response(['error' => '', 'response' => []]);
        });
        $this->startPlannedRun();
        $run = DB::table('mobile_variant_runs')->where('id', $this->runId)->first();
        $state = json_decode($run->state, true);
        $pin = ['account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100',
            'variant_id' => null, 'action' => 'add', 'reason' => null, 'variant' => null];
        $state['plan']['source'] = $pin;
        $state['source_pin'] = $pin;
        $state['source_fingerprint'] = hash('sha256', json_encode($pin));
        $state['input'] = ['request_key' => $run->request_key, 'operation' => 'add',
            'source_product_id' => '100', 'seller_sku' => 'NEW', 'initial_stock' => 4,
            'prices' => ['agni' => 70000, 'gita' => 70000, 'tiktok' => 70000],
            'variation_values' => [['name' => 'Color', 'value' => 'Blue']]];
        DB::table('mobile_variant_runs')->where('id', $this->runId)->update(['state' => json_encode($state)]);

        $this->assertSame('blocked', $this->step()['phase']);
        $this->assertSame(['update_tier_variation'], $this->posts);
        $this->models = array_reverse($this->models);
        $this->postJson('/api/mobile/variant-runs/'.$this->runId.'/retry-agni')->assertOk()
            ->assertJsonPath('data.phase', 'agni_planning');
        $this->assertSame(['update_tier_variation'], $this->posts);
        $planned = $this->step();
        $this->assertSame('agni_mutating', $planned['phase'], json_encode($planned));
        $retried = $this->step();
        $this->assertSame('agni_mutating', $retried['phase']);
        $this->assertSame(1, $this->state()['agni_cursor']);
        $this->assertSame(['update_tier_variation', 'update_tier_variation'], $this->posts);
        $this->assertDatabaseHas('mobile_variant_attempts', ['run_id' => $this->runId,
            'mutation_kind' => 'update_tier_variation', 'sequence' => 1, 'outcome' => 'rejected']);
        $this->assertDatabaseHas('mobile_variant_attempts', ['run_id' => $this->runId,
            'mutation_kind' => 'update_tier_variation', 'sequence' => 2, 'outcome' => 'verified']);
        $this->assertDatabaseCount('marketplace_listings', 0);
        $rejectedModel = $this->step();
        $this->assertSame('blocked', $rejectedModel['phase']);
        $this->assertTrue($rejectedModel['can_repair_agni']);
        $response = $this->postJson('/api/mobile/variant-runs/'.$this->runId.'/repair-agni', [
            'price' => 60000, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM'],
        ]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $response->assertJsonPath('data.phase', 'agni_planning');
        $this->assertSame(['update_tier_variation', 'update_tier_variation', 'add_model'], $this->posts);
    }

    public function test_agni_planning_requests_color_photo_before_tier_post_when_existing_colors_have_photos(): void
    {
        $this->fakeShopee(fn () => Http::response(['error' => 'product.error_busi']));
        $this->startPlannedRun();
        $run = DB::table('mobile_variant_runs')->where('id', $this->runId)->first();
        $state = json_decode($run->state, true);
        $pin = ['account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100',
            'variant_id' => null, 'action' => 'add', 'reason' => null, 'variant' => null];
        $state['plan']['source'] = $pin;
        $state['source_pin'] = $pin;
        $state['source_fingerprint'] = hash('sha256', json_encode($pin, JSON_THROW_ON_ERROR));
        $state['input'] = ['request_key' => $run->request_key, 'operation' => 'add',
            'source_product_id' => '100', 'seller_sku' => 'NEW', 'initial_stock' => 4,
            'prices' => ['agni' => 70000, 'gita' => 70000, 'tiktok' => 70000],
            'variation_values' => [['name' => 'Color', 'value' => 'Blue']]];
        $state['agni_tier_retry_sequence'] = 5;
        DB::table('mobile_variant_runs')->where('id', $this->runId)->update(['phase' => 'agni_planning',
            'state' => json_encode($state, JSON_THROW_ON_ERROR)]);
        for ($sequence = 1; $sequence <= 4; $sequence++) {
            DB::table('mobile_variant_attempts')->insert(['id' => Str::uuid(), 'run_id' => $this->runId,
                'account_key' => self::AGNI, 'mutation_kind' => 'update_tier_variation', 'sequence' => $sequence,
                'attempted_at' => now(), 'outcome' => 'rejected',
                'result' => json_encode(['reason' => 'Shopee menolak update_tier_variation (kode product.error_busi, HTTP 200).'])]);
        }
        $this->options[0]['image'] = ['image_id' => 'red-image'];
        $result = $this->step();
        $this->assertSame('blocked', $result['phase']);
        $this->assertSame(['images.agni'], $result['required_fields'], json_encode($result));
        $this->assertStringContainsString('Unggah foto', $result['message']);
        $this->assertSame([], $this->posts);
        $this->assertDatabaseCount('mobile_variant_attempts', 4);
        Storage::fake('local');
        $asset = $this->post('/api/mobile/variant-runs/'.$this->runId.'/assets', [
            'image' => UploadedFile::fake()->image('pelangi.png', 300, 300),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.asset_id');
        $this->postJson('/api/mobile/variant-runs/'.$this->runId.'/correct', ['images' => ['agni' => $asset]])
            ->assertOk()->assertJsonPath('data.phase', 'agni_submitting');
        $this->assertTrue($this->state()['agni_tier_image_correction']);
    }

    public function test_rejected_tier_can_replan_with_only_the_newly_corrected_photo(): void
    {
        $this->fakeShopee(fn () => Http::response(['error' => 'product.error_busi']));
        $this->startPlannedRun();
        $run = DB::table('mobile_variant_runs')->where('id', $this->runId)->first();
        $state = json_decode($run->state, true);
        $pin = ['account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100',
            'variant_id' => null, 'action' => 'add', 'reason' => null, 'variant' => null];
        $state['plan']['source'] = $state['source_pin'] = $pin;
        $state['source_fingerprint'] = hash('sha256', json_encode($pin, JSON_THROW_ON_ERROR));
        $state['input'] = ['request_key' => $run->request_key, 'operation' => 'add',
            'source_product_id' => '100', 'seller_sku' => 'NEW', 'initial_stock' => 4,
            'prices' => ['agni' => 70000, 'gita' => 70000, 'tiktok' => 70000],
            'variation_values' => [['name' => 'Color', 'value' => 'Blue']]];
        $this->options[0]['image'] = ['image_id' => 'red-image'];
        $state['agni_plan']['tier_before']['tiers'][0]['option_list'][0]['image'] = ['image_id' => 'red-image'];
        $state['agni_plan']['mutations']['update_tier_variation']['tier_variation'][0]['option_list'][0]['image'] = ['image_id' => 'red-image'];
        $state['agni_fingerprint'] = hash('sha256', json_encode($state['agni_plan'], JSON_THROW_ON_ERROR));
        $state['agni_tier_retry_sequence'] = 2;
        $state['agni_tier_image_correction'] = true;
        $state['agni_image_id'] = 'blue-image';
        DB::table('mobile_variant_runs')->where('id', $this->runId)->update(['phase' => 'agni_planning',
            'state' => json_encode($state, JSON_THROW_ON_ERROR)]);
        $planned = $this->step();
        $this->assertSame('agni_mutating', $planned['phase'], json_encode($planned));
        $this->assertSame('blue-image', $this->state()['agni_plan']['mutations']['update_tier_variation']['tier_variation'][0]['option_list'][1]['image']['image_id']);
        $this->assertSame([], $this->posts);
    }

    public function test_busy_tier_retry_skips_tier_post_when_fresh_read_proves_the_option_is_already_present(): void
    {
        $this->fakeShopee(fn (string $kind) => Http::response([
            'error' => $kind === 'update_tier_variation' ? 'product.error_busi' : 'product.invalid']));
        $this->startPlannedRun();
        $run = DB::table('mobile_variant_runs')->where('id', $this->runId)->first();
        $state = json_decode($run->state, true);
        $pin = ['account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100',
            'variant_id' => null, 'action' => 'add', 'reason' => null, 'variant' => null];
        $state['plan']['source'] = $pin;
        $state['source_pin'] = $pin;
        $state['source_fingerprint'] = hash('sha256', json_encode($pin));
        $state['input'] = ['request_key' => $run->request_key, 'operation' => 'add',
            'source_product_id' => '100', 'seller_sku' => 'NEW', 'initial_stock' => 4,
            'prices' => ['agni' => 70000, 'gita' => 70000, 'tiktok' => 70000],
            'variation_values' => [['name' => 'Color', 'value' => 'Blue']]];
        DB::table('mobile_variant_runs')->where('id', $this->runId)->update(['state' => json_encode($state)]);

        $this->assertSame('blocked', $this->step()['phase']);
        $this->options[] = ['option' => 'Blue'];
        $this->postJson('/api/mobile/variant-runs/'.$this->runId.'/retry-agni')->assertOk();
        $planned = $this->step();
        $this->assertSame('agni_mutating', $planned['phase'], json_encode($planned));
        $this->assertSame(['add_model'], $this->state()['agni_kinds']);
        $this->assertSame(['update_tier_variation'], $this->posts);
        $this->assertDatabaseCount('mobile_variant_attempts', 1);
        $rejectedModel = $this->step();
        $this->assertSame('blocked', $rejectedModel['phase']);
        $this->assertTrue($rejectedModel['can_repair_agni']);
        $response = $this->postJson('/api/mobile/variant-runs/'.$this->runId.'/repair-agni', [
            'price' => 60000, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM'],
        ]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $response->assertJsonPath('data.phase', 'agni_planning');
        $this->assertSame(['update_tier_variation', 'add_model'], $this->posts);
    }

    public function test_repaired_model_uses_new_attempt_after_fresh_get_without_reposting_tier_or_stock(): void
    {
        $modelPosts = 0;
        $this->fakeShopee(function (string $kind) use (&$modelPosts): mixed {
            $this->assertSame('add_model', $kind);
            if (++$modelPosts === 1) return Http::response(['error' => 'product.invalid', 'response' => []], 400);
            $this->showNewModel(60000, 0.08);
            return Http::response(['error' => '', 'response' => []]);
        });
        $this->startRejectedModelScenario();
        $this->assertSame('blocked', $this->step()['phase']);
        $this->assertSame(['add_model'], $this->posts);

        $this->postJson('/api/mobile/variant-runs/'.$this->runId.'/repair-agni',
            ['price' => 60000, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM']])
            ->assertOk()->assertJsonPath('data.phase', 'agni_planning');
        $this->assertSame('agni_mutating', $this->step()['phase']);
        $this->assertSame(['add_model'], $this->state()['agni_kinds']);
        $this->assertSame(60000, $this->state()['agni_plan']['mutations']['add_model']['model_list'][0]['original_price']);
        $this->assertSame(0.08, $this->state()['agni_plan']['mutations']['add_model']['model_list'][0]['weight']);
        $this->assertSame(1, $this->step()['phase'] === 'agni_mutating' ? $this->state()['agni_cursor'] : -1);
        $this->assertSame(['add_model', 'add_model'], $this->posts);
        $this->assertDatabaseHas('mobile_variant_attempts', ['run_id' => $this->runId,
            'mutation_kind' => 'add_model', 'sequence' => 1, 'outcome' => 'rejected']);
        $this->assertDatabaseHas('mobile_variant_attempts', ['run_id' => $this->runId,
            'mutation_kind' => 'add_model', 'sequence' => 2, 'outcome' => 'verified']);
        $this->assertDatabaseHas('stock_master', ['id' => 1, 'stock_qty' => 4]);
        $this->assertDatabaseCount('stock_master', 1);
    }

    public function test_amending_unsent_second_model_replans_only_the_model_with_new_price_and_weight(): void
    {
        $this->fakeShopee(fn (string $kind) => Http::response(['error' => 'product.invalid', 'response' => []], 400));
        $this->startRejectedModelScenario();
        $this->assertSame('blocked', $this->step()['phase']);
        $this->postJson('/api/mobile/variant-runs/'.$this->runId.'/repair-agni',
            ['price' => 60000, 'sku_weight' => ['value' => '100', 'unit' => 'GRAM']])
            ->assertOk()->assertJsonPath('data.phase', 'agni_planning');
        $this->assertSame('agni_mutating', $this->step()['phase']);
        $this->assertSame(['add_model'], $this->state()['agni_kinds']);
        $this->assertSame(['add_model'], $this->posts);

        $this->postJson('/api/mobile/variant-runs/'.$this->runId.'/repair-agni',
            ['price' => 9999, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM']])
            ->assertOk()->assertJsonPath('data.phase', 'agni_planning');
        $this->assertSame(['add_model'], $this->posts);
        $this->assertDatabaseCount('stock_master', 1);
        $this->assertDatabaseHas('stock_master', ['id' => 1, 'stock_qty' => 4]);
        $this->assertDatabaseMissing('mobile_variant_attempts', [
            'run_id' => $this->runId, 'mutation_kind' => 'add_model', 'sequence' => 2,
        ]);
        $this->assertSame('agni_mutating', $this->step()['phase']);
        $plan = $this->state()['agni_plan'];
        $this->assertSame(['add_model'], array_keys($plan['mutations']));
        $this->assertSame(9999, $plan['mutations']['add_model']['model_list'][0]['original_price']);
        $this->assertSame(0.08, $plan['mutations']['add_model']['model_list'][0]['weight']);
        $this->assertSame(['add_model'], $this->posts);
    }

    public function test_repair_refuses_to_post_if_selected_tier_disappears_before_replanning(): void
    {
        $this->fakeShopee(fn (string $kind) => Http::response(['error' => 'product.invalid', 'response' => []], 400));
        $this->startRejectedModelScenario();
        $this->step();
        $this->postJson('/api/mobile/variant-runs/'.$this->runId.'/repair-agni',
            ['price' => 60000, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM']])->assertOk();
        $this->options = [['option' => 'Red']];
        $blocked = $this->step();
        $this->assertSame('blocked', $blocked['phase']);
        $this->assertSame('blocked', $blocked['accounts'][self::AGNI]['status']);
        $this->assertTrue($blocked['can_repair_agni']);
        $this->assertStringContainsString('Opsi varian Agni berubah', end($blocked['progress'])['message']);
        $this->assertSame(['add_model'], $this->posts);
        $this->assertDatabaseCount('mobile_variant_attempts', 3);
    }

    public function test_timeout_recovers_by_get_and_overlap_sees_committed_attempt_without_posting(): void
    {
        $transactionLevel = null;
        $visibleOutcome = null;
        $overlap = null;
        $this->options[] = ['option' => 'Blue'];
        $this->fakeShopee(function () use (&$transactionLevel, &$visibleOutcome, &$overlap): never {
            $transactionLevel = DB::transactionLevel();
            $visibleOutcome = DB::connection('observer')->table('mobile_variant_attempts')->value('outcome');
            DB::setDefaultConnection('observer');
            try {
                $overlap = $this->step();
            } finally {
                DB::setDefaultConnection('dispatcher');
            }

            throw new ConnectionException('Timeout');
        });
        $this->startPlannedRun();
        $this->step();
        $this->assertSame(0, $transactionLevel);
        $this->assertSame('attempted', $visibleOutcome);
        $this->assertSame('agni_mutating', $overlap['phase']);
        $this->assertSame(0, $this->state()['agni_cursor']);

        $this->showNewModel();
        $this->step();
        $this->assertSame(1, $this->state()['agni_cursor']);
        $this->assertSame('202', $this->state()['agni_verified_variant_id']);
        $this->assertSame(['add_model'], $this->posts);
    }

    public function test_expired_attempt_marker_recovers_after_crash_without_posting(): void
    {
        $this->options[] = ['option' => 'Blue'];
        $this->fakeShopee(fn () => Http::response(['error' => 'unexpected_post']));
        $this->startPlannedRun();
        DB::table('mobile_variant_attempts')->insert([
            'id' => Str::uuid(), 'run_id' => $this->runId, 'account_key' => self::AGNI,
            'mutation_kind' => 'add_model', 'sequence' => 1, 'attempted_at' => now()->subMinutes(3),
            'outcome' => 'attempted', 'owner_token' => Str::uuid(), 'lease_until' => now()->subMinute(),
        ]);
        $this->showNewModel();
        DB::table('stock_master')->where('id', 1)->update(['stock_qty' => 8]);
        $this->step();
        $this->assertSame(1, $this->state()['agni_cursor']);
        $this->assertSame('202', $this->state()['agni_verified_variant_id']);
        $this->assertSame([], $this->posts);
    }

    public function test_changed_shop_blocks_preflight_without_an_attempt(): void
    {
        $this->fakeShopee(fn () => Http::response(['error' => 'unexpected_post']));
        $this->startPlannedRun();
        $this->shop = '22';

        $this->assertSame('blocked', $this->step()['phase']);
        $this->assertSame('preflight_blocked', $this->step()['accounts'][self::AGNI]['reason_code'] ?? null);
        $this->assertSame(0, $this->state()['agni_cursor']);
        $this->assertSame([], $this->posts);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    public function test_opening_stock_drift_blocks_a_new_add_model_attempt(): void
    {
        $this->options[] = ['option' => 'Blue'];
        $this->fakeShopee(function (): mixed {
            $this->showNewModel();

            return Http::response(['error' => '', 'response' => []]);
        });
        $this->startPlannedRun();
        $frozen = $this->state()['agni_plan'];
        DB::table('stock_master')->where('id', 1)->update(['stock_qty' => 8]);

        $this->assertSame('blocked', $this->step()['phase']);
        $this->assertSame(0, $this->state()['agni_cursor']);
        $this->assertSame($frozen, $this->state()['agni_plan']);
        $this->assertSame([], $this->posts);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    public function test_edit_stock_drift_blocks_update_stock_after_other_kinds_verify(): void
    {
        $this->fakeShopee(function (string $kind): mixed {
            match ($kind) {
                'update_model' => $this->models[0]['model_sku'] = 'NEW',
                'update_price' => $this->models[0]['price_info'][0]['original_price'] = 70000,
                'update_stock' => $this->models[0]['stock_info_v2']['seller_stock'][0]['stock'] = 4,
            };

            return Http::response(['error' => '', 'response' => []]);
        });
        $this->startPlannedRun('edit');
        $this->step();
        $this->step();
        DB::table('stock_master')->where('id', 1)->update(['stock_qty' => 8]);

        $this->assertSame('blocked', $this->step()['phase']);
        $this->assertSame(2, $this->state()['agni_cursor']);
        $this->assertSame(['update_model', 'update_price'], $this->posts);
        $this->assertDatabaseCount('mobile_variant_attempts', 2);
    }

    public function test_transient_coordination_renewal_failure_keeps_the_run_resumable(): void
    {
        config(['shopee_mass_upload.stb_control_url' => 'https://stb.invalid',
            'shopee_mass_upload.stb_control_token' => 'fake-stb-control']);
        $renewals = 0;
        $this->options[] = ['option' => 'Blue'];
        $this->fakeShopee(function (): mixed {
            $this->showNewModel();

            return Http::response(['error' => '', 'response' => []]);
        }, function (string $action) use (&$renewals): mixed {
            return match ($action) {
                'acquire' => Http::response(['data' => ['acquired' => true, 'token' => 'fake-stb-lease']]),
                'renew' => Http::response(['data' => ['renewed' => ++$renewals > 1]]),
                'release' => Http::response(['data' => ['released' => true]]),
            };
        });
        $this->startPlannedRun();

        $this->assertSame('agni_mutating', $this->step()['phase']);
        $this->assertSame(0, $this->state()['agni_cursor']);
        $this->assertSame([], $this->posts);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        $this->assertDatabaseHas('mobile_variant_guards', ['source_product_id' => '100', 'run_id' => $this->runId]);

        $this->step();
        $this->assertSame(1, $this->state()['agni_cursor']);
        $this->assertSame(['add_model'], $this->posts);
    }

    public static function transientReads(): array
    {
        return [['connection'], ['catalog_deadline'], ['short_catalog']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transientReads')]
    public function test_transient_preflight_reuses_opening_stock_and_guard(string $failure): void
    {
        $this->options[] = ['option' => 'Blue'];
        $this->fakeShopee(function () {
            $this->showNewModel();
            return Http::response(['error' => '', 'response' => []]);
        });
        $this->startPlannedRun();
        $this->readFailure = $failure;
        $this->readUnavailable = true;
        $waiting = $this->step();
        $this->travelBack();
        $this->assertSame('agni_mutating', $waiting['phase']);
        $this->assertSame(1, $waiting['stock_master_id']);
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $this->runId]);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        $this->assertSame([], $this->posts);
        $this->readUnavailable = false;
        $this->step();
        $this->assertSame(1, $this->state()['agni_cursor']);
        $this->assertSame(['add_model'], $this->posts);
        $this->assertDatabaseCount('stock_master', 1);
    }

    public function test_expired_agni_token_before_model_post_explains_the_pause_without_attempting_a_post(): void
    {
        $this->fakeShopee(fn () => Http::response(['error' => 'unexpected_post']));
        $this->startPlannedRun();
        $this->tokenExpired = true;

        $waiting = $this->step();
        $this->assertSame('agni_mutating', $waiting['phase']);
        $this->assertStringContainsString('Token Shopee Agni kedaluwarsa', $waiting['step_notice'] ?? '');
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        $this->assertSame([], $this->posts);
        $this->assertDatabaseHas('mobile_variant_guards', ['source_product_id' => '100', 'run_id' => $this->runId]);
    }

    private function fakeShopee(callable $post, ?callable $coordinate = null): void
    {
        Http::fake(function (Request $request) use ($post, $coordinate) {
            $kind = basename(parse_url($request->url(), PHP_URL_PATH));
            if (parse_url($request->url(), PHP_URL_HOST) === 'stb.invalid') {
                return $coordinate($kind);
            }
            if ($request->method() === 'POST') {
                $this->posts[] = $kind;
                return $post($kind);
            }
            if ($this->readUnavailable) {
                if ($this->readFailure === 'catalog_deadline' && $kind === 'get_item_list') {
                    $this->travel(4)->minutes();
                    return Http::response(['error' => '', 'response' => ['total_count' => 0, 'has_next_page' => false]]);
                }
                if ($this->readFailure === 'short_catalog' && $kind === 'get_item_list') {
                    return Http::response(['error' => '', 'response' => ['total_count' => 1, 'item' => [], 'has_next_page' => false]]);
                }
                if ($this->readFailure === 'connection') {
                    throw new ConnectionException('Synthetic read timeout');
                }
            }

            return Http::response(['error' => '', 'response' => match ($kind) {
                'get_item_base_info' => ['item_list' => [[
                    'item_id' => 100, 'item_name' => 'Catalog', 'item_sku' => '', 'has_model' => true,
                ]]],
                'get_model_list' => [
                    'tier_variation' => [['name' => 'Color', 'option_list' => $this->options]],
                    'model' => $this->models,
                ],
                'get_item_list' => ['total_count' => 0, 'has_next_page' => false],
            }]);
        });
    }

    private function showNewModel(int $price = 70000, ?float $weight = null): void
    {
        $this->models[] = [
            'model_id' => 202, 'tier_index' => [1], 'model_sku' => 'NEW',
            'price_info' => [['original_price' => $price]],
            'stock_info_v2' => ['seller_stock' => [['stock' => 4]]],
        ] + ($weight === null ? [] : ['weight' => $weight]);
    }

    private function startRejectedModelScenario(): void
    {
        $this->startPlannedRun();
        $this->options[] = ['option' => 'Blue', 'image' => ['image_id' => 'uploaded']];
        $run = DB::table('mobile_variant_runs')->where('id', $this->runId)->first();
        $state = json_decode($run->state, true, flags: JSON_THROW_ON_ERROR);
        $pin = ['account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100',
            'variant_id' => null, 'action' => 'add', 'reason' => null, 'variant' => null];
        $state['input'] = [
            'request_key' => $run->request_key, 'operation' => 'add', 'source_product_id' => '100',
            'seller_sku' => 'NEW', 'initial_stock' => 4,
            'prices' => ['agni' => 70000, 'gita' => 70000, 'tiktok' => 70000],
            'variation_values' => [['name' => 'Color', 'value' => 'Blue']],
        ];
        $state['plan']['source'] = $pin;
        $state['source_pin'] = $pin;
        $state['source_fingerprint'] = hash('sha256', json_encode($pin, JSON_THROW_ON_ERROR));
        $state['agni_cursor'] = 1;
        $state['agni_image_id'] = 'uploaded';
        DB::table('mobile_variant_runs')->where('id', $this->runId)->update(['state' => json_encode($state, JSON_THROW_ON_ERROR)]);
        foreach (['upload_image', 'update_tier_variation'] as $kind) {
            DB::table('mobile_variant_attempts')->insert(['id' => Str::uuid(), 'run_id' => $this->runId,
                'account_key' => self::AGNI, 'mutation_kind' => $kind, 'sequence' => 1,
                'attempted_at' => now(), 'outcome' => 'verified']);
        }
    }

    private function startPlannedRun(string $operation = 'add'): void
    {
        $this->runId = (string) Str::uuid();
        $variantId = $operation === 'edit' ? '101' : null;
        $identity = ['account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100',
            'variant_id' => $variantId, 'action' => $operation, 'status' => 'ready'];
        $draft = [
            'operation' => $operation, 'source_product_id' => '100', 'source_variant_id' => $variantId,
            'seller_sku' => 'NEW', 'stock' => 4, 'prices' => ['agni' => 70000],
            'variation_values' => [['name' => 'Color', 'value' => $operation === 'edit' ? 'Red' : 'Blue']],
        ];
        $plan = app(MobileVariantShopeeGateway::class)->prepare(self::AGNI, $draft, $identity);
        DB::table('stock_master')->insert(['id' => 1, 'internal_sku' => 'NEW', 'stock_qty' => 4]);
        DB::table('mobile_variant_runs')->insert([
            'id' => $this->runId, 'request_key' => Str::uuid(), 'request_hash' => 'hash',
            'source_product_id' => '100', 'source_variant_id' => $variantId, 'stock_master_id' => 1,
            'operation' => $operation, 'status' => 'running', 'phase' => 'agni_mutating',
            'state' => json_encode([
                'input' => $draft, 'plan' => ['accounts' => [self::AGNI => $identity]],
                'agni_plan' => $plan, 'agni_kinds' => array_keys($plan['mutations']), 'agni_cursor' => 0,
                'agni_stock_qty' => 4,
                'agni_fingerprint' => hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)),
            ], JSON_THROW_ON_ERROR),
        ]);
        DB::table('mobile_variant_guards')->insert(['source_product_id' => '100', 'run_id' => $this->runId]);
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
