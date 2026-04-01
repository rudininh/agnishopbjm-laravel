<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MobileVariantCatalogProjector;
use App\Services\MobileVariantRunService;
use App\Services\MobileVariantShopeeGateway;
use App\Services\MobileVariantTiktokGateway;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileVariantRunApiTest extends TestCase
{
    private const URL = '/api/mobile/variant-runs';
    private const AGNI = 'shopee-agnishopbjm';
    private const QUEUE = '/api/mobile/variant-queue';

    public function test_cancel_manual_draft_releases_only_its_own_product(): void
    {
        $id = $this->postJson(self::URL, $this->input())->assertJsonPath('data.can_cancel_draft', true)->json('data.run_id');
        $url = self::URL.'/'.$id.'/cancel';
        $confirm = ['confirm_cancel' => true];
        $this->postJson($url)->assertStatus(422);
        $lock = Cache::lock('mobile-variant-step:'.$id, 900);
        $lock->get();
        $this->postJson($url, $confirm)->assertConflict();
        $lock->release();
        DB::table('mobile_variant_runs')->where('id', $id)->update(['status' => 'running']);
        $this->postJson($url, $confirm)->assertOk()->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.can_cancel_draft', false);
        $this->getJson(self::URL.'/source/100')->assertJsonPath('data', null);
        $next = $this->postJson(self::QUEUE, $this->input())->assertStatus(202)->json('data.run_id');
        $this->postJson($url, $confirm)->assertOk();
        $this->postJson(self::URL.'/'.$next.'/cancel', $confirm)->assertConflict();
        $this->getJson(self::URL.'/source/100')->assertJsonPath('data.run_id', $next);
        Http::assertNothingSent();
    }

    public function test_queue_accepts_repeated_product_and_recovers_lost_response_without_marketplace_calls(): void
    {
        $input = $this->input();
        $id = $this->postJson(self::QUEUE, $input)->assertStatus(202)
            ->assertJsonPath('data.status', 'queued')->assertJsonPath('data.queued_by_server', true)->json('data.run_id');
        $this->postJson(self::QUEUE, $input)->assertStatus(202)->assertJsonPath('data.run_id', $id);
        $this->postJson(self::QUEUE, [...$input, 'seller_sku' => 'OTHER'])->assertConflict();
        $edit = [...$this->input(), 'operation' => 'edit', 'source_variant_id' => '900', 'seller_sku' => 'RED'];
        unset($edit['initial_stock']);
        $second = $this->postJson(self::QUEUE, $edit)->assertStatus(202)->json('data.run_id');
        $this->getJson(self::QUEUE.'/request/'.$edit['request_key'])->assertJsonPath('data.run_id', $second);
        $this->getJson(self::QUEUE.'/request/'.Str::uuid())->assertJsonPath('data', null);
        $this->getJson(self::URL.'/source/100')->assertJsonPath('data.run_id', $id);
        $this->getJson(self::QUEUE)->assertJsonCount(2, 'data')->assertJsonPath('data.0.seller_sku', 'RED')
            ->assertJsonPath('data.1.variant_name', 'Blue')->assertDontSee($input['request_key']);
        $this->postJson(self::URL.'/'.$second.'/step')->assertConflict();
        $this->assertDatabaseCount('mobile_variant_runs', 2);
        Http::assertNothingSent();
    }

    public function test_worker_hands_product_to_next_job_in_order_and_manual_worker_ignores_queue(): void
    {
        $this->mock(MobileVariantTiktokGateway::class)->shouldReceive('snapshot')->andReturn([]);
        $this->mock(MobileVariantShopeeGateway::class)->shouldReceive('snapshot')->andReturn([]);
        foreach (['ONE', 'TWO', 'THREE'] as $sku) {
            $ids[] = $this->postJson(self::QUEUE, [...$this->input(), 'seller_sku' => $sku])->assertStatus(202)->json('data.run_id');
        }
        $worker = app(\App\Services\MobileVariantAutoAdvanceService::class);
        $worker->processQueue(maxSteps: 0);
        $this->assertSame(0, $worker->run()['checked']);
        foreach ($ids as $id) {
            $this->getJson(self::URL.'/source/100')->assertJsonPath('data.run_id', $id);
            $this->assertSame(1, $worker->processQueue()['advanced']);
            $this->getJson(self::URL.'/'.$id)->assertJsonPath('data.status', 'blocked');
        }
        $this->getJson(self::URL.'/source/100')->assertJsonPath('data', null);
        Http::assertNothingSent();
    }

    public function test_duplicate_manual_sku_yields_to_queue_and_is_restored_without_submission(): void
    {
        $this->mockCatalog();
        $manual = $this->postJson(self::URL, $this->input())->json('data.run_id');
        $this->postJson(self::URL.'/'.$manual.'/step')->assertJsonPath('data.required_fields', ['seller_sku']);
        $id = $this->postJson(self::QUEUE, [...$this->input(), 'seller_sku' => 'RED',
            'variation_values' => [['name' => 'Color', 'value' => 'Red']]])->assertStatus(202)->json('data.run_id');
        $worker = app(\App\Services\MobileVariantAutoAdvanceService::class);
        $worker->processQueue(maxSteps: 0);
        $this->getJson(self::URL.'/source/100')->assertJsonPath('data.run_id', $id);
        $this->getJson(self::QUEUE)->assertJsonPath('data.0.queue_notice', 'Memeriksa katalog tiga toko. Belum ada perubahan yang dikirim.');
        $this->postJson(self::URL.'/'.$manual.'/correct', ['seller_sku' => 'NEW'])->assertConflict();
        $this->mock(MobileVariantShopeeGateway::class)->shouldReceive('snapshot')->andReturn([]);
        $worker->processQueue();
        $this->getJson(self::QUEUE)->assertJsonPath('data.0.queue_notice', 'Katalog Agni belum terbaca lengkap. Buka detail untuk memeriksa ulang.');
        $this->getJson(self::URL.'/source/100')->assertJsonPath('data.run_id', $manual)
            ->assertJsonPath('data.required_fields', ['seller_sku']);
        $this->postJson(self::URL.'/'.$id.'/retry-agni')->assertOk()->assertJsonPath('data.phase', 'prepare');
        $this->getJson(self::URL.'/source/100')->assertJsonPath('data.run_id', $id);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    public function test_worker_only_handles_queue_head_and_resumes_after_correction(): void
    {
        $this->mockCatalog();
        $legacy = [...$this->input(), 'source_product_id' => '500'];
        $manual = $this->postJson(self::URL, $legacy)->assertOk()->json('data.run_id');
        $this->postJson(self::QUEUE, $legacy)->assertConflict();
        $id = $this->postJson(self::QUEUE, $this->input())->assertStatus(202)->json('data.run_id');
        $second = $this->postJson(self::QUEUE, [...$this->input(), 'seller_sku' => 'GREEN'])->assertStatus(202)->json('data.run_id');
        $this->artisan('mobile-variants:process-queue')->assertSuccessful();
        $this->getJson(self::URL.'/'.$id)->assertJsonPath('data.required_fields', ['seller_sku']);
        $this->getJson(self::URL.'/'.$manual)->assertJsonPath('data.status', 'draft');
        $this->getJson(self::URL.'/'.$second)->assertJsonPath('data.status', 'queued');
        $this->postJson(self::URL.'/'.$id.'/correct', ['seller_sku' => 'RED'])->assertOk()->assertJsonPath('data.queued_by_server', true);
        app(\App\Services\MobileVariantAutoAdvanceService::class)->processQueue(maxSteps: 1);
        $this->getJson(self::URL.'/'.$id)->assertJsonPath('data.phase', 'stock_recording');
        $this->getJson(self::QUEUE)->assertJsonPath('data.1.accounts.'.self::AGNI.'.status', 'running');
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'agni_planning',
            'state' => json_encode($this->state($id) + ['agni_image_id' => 'uploaded'])]);
        $this->getJson(self::QUEUE)->assertJsonPath('data.1.queue_notice', 'Foto Shopee Agni sudah diunggah. Menyiapkan perubahan varian.');
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'shopee_mass_upload.stb_control_url' => '']);
        DB::purge('sqlite');
        $this->artisan('migrate')->assertExitCode(0);
        Schema::create('stock_master', function (Blueprint $table) {
            $table->id();
            $table->string('internal_sku');
            $table->string('shopee_seller_sku')->nullable();
            $table->string('product_name')->nullable();
            $table->string('variant_name')->nullable();
            $table->integer('stock_qty');
            $table->timestamps();
        });
        Http::preventStrayRequests();
        $this->mock(\App\Services\MarketplaceTokenRefreshService::class)
            ->shouldReceive('refreshDueTokens')->zeroOrMoreTimes()->andReturn([
                'status' => 'ok', 'items' => array_map(
                    static fn (string $key): array => ['account_key' => $key, 'status' => 'ok'],
                    ['shopee-agnishopbjm', 'shopee-gitacollectionbjm', 'tiktok-agnishopbjm']
                ),
            ]);
    }

    private function input(): array
    {
        return ['request_key' => (string) Str::uuid(), 'operation' => 'add', 'source_product_id' => '100',
            'variation_values' => [['name' => 'Color', 'value' => 'Blue']], 'seller_sku' => 'BLUE',
            'prices' => ['agni' => 50000], 'initial_stock' => 0];
    }

    private function mockCatalog(?\Closure $onRead = null): void
    {
        $this->mock(MobileVariantTiktokGateway::class)->shouldReceive('snapshot')->andReturn([]);
        $this->mock(MobileVariantShopeeGateway::class)->shouldReceive('snapshot')->andReturnUsing(function ($account) use ($onRead) {
            if ($onRead) {
                $onRead();
            }
            return ['shop_id' => '11', 'product_id' => $account === self::AGNI ? '100' : null,
                'variants' => [], 'sku_owners' => [['product_id' => '200', 'variant_id' => '201', 'seller_sku' => 'BLUE']]];
        });
    }

    private function state(string $id): array
    {
        return json_decode(DB::table('mobile_variant_runs')->where('id', $id)->value('state'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function rejectedAgniModelRun(): array
    {
        $input = $this->input();
        $input['initial_stock'] = 4;
        $id = $this->postJson(self::URL, $input)->assertOk()->json('data.run_id');
        $stock = DB::table('stock_master')->insertGetId(['internal_sku' => 'BLUE', 'stock_qty' => 4]);
        $pin = ['account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100',
            'variant_id' => null, 'action' => 'add', 'variant' => null];
        $plan = ['account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100', 'variant_id' => null,
            'stock' => 4, 'mutations' => ['update_tier_variation' => ['item_id' => 100],
                'add_model' => ['item_id' => 100, 'model_list' => [['original_price' => 50000]]]]];
        $state = $this->state($id) + [
            'plan' => ['source' => $pin, 'accounts' => [self::AGNI => ['action' => 'add', 'status' => 'blocked',
                'reason_code' => 'marketplace_rejected']]],
            'source_pin' => $pin, 'source_fingerprint' => hash('sha256', json_encode($pin)),
            'agni_plan' => $plan, 'agni_fingerprint' => hash('sha256', json_encode($plan)),
            'agni_kinds' => ['update_tier_variation', 'add_model'], 'agni_cursor' => 1,
            'agni_image_id' => 'uploaded', 'agni_stock_qty' => 4,
        ];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'blocked', 'status' => 'blocked',
            'stock_master_id' => $stock, 'state' => json_encode($state)]);
        DB::table('mobile_variant_guards')->where('source_product_id', '100')->update(['run_id' => null]);
        foreach ([['upload_image', 'verified'], ['update_tier_variation', 'verified'], ['add_model', 'rejected']] as [$kind, $outcome]) {
            DB::table('mobile_variant_attempts')->insert(['id' => (string) Str::uuid(), 'run_id' => $id,
                'account_key' => self::AGNI, 'mutation_kind' => $kind, 'sequence' => 1,
                'attempted_at' => now(), 'outcome' => $outcome, 'result' => '{}']);
        }
        return [$id, $stock];
    }

    private function activeUnsentAgniRepairRun(): array
    {
        [$id, $stock] = $this->rejectedAgniModelRun();
        $this->postJson(self::URL.'/'.$id.'/repair-agni', [
            'price' => 100000, 'sku_weight' => ['value' => '100', 'unit' => 'GRAM'],
        ])->assertOk();
        $state = $this->state($id);
        $state['agni_plan']['mutations'] = ['add_model' => ['item_id' => 100,
            'model_list' => [['original_price' => 100000, 'weight' => 0.1]]]];
        $state['agni_kinds'] = ['add_model'];
        $state['agni_cursor'] = 0;
        $state['agni_fingerprint'] = hash('sha256', json_encode($state['agni_plan']));
        DB::table('mobile_variant_runs')->where('id', $id)->update([
            'phase' => 'agni_mutating', 'state' => json_encode($state),
        ]);

        return [$id, $stock];
    }

    public function test_rejected_agni_model_can_be_corrected_without_repeating_stock_image_or_verified_tier(): void
    {
        [$id, $stock] = $this->rejectedAgniModelRun();
        $this->getJson(self::URL.'/'.$id)->assertOk()->assertJsonPath('data.can_repair_agni', true)
            ->assertJsonPath('data.agni_repair.price', 50000);

        $payload = ['price' => 9999, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM']];
        $this->postJson(self::URL.'/'.$id.'/repair-agni', $payload)->assertOk()
            ->assertJsonPath('data.phase', 'agni_planning')->assertJsonPath('data.status', 'running')
            ->assertJsonPath('data.stock_master_id', $stock);
        $state = $this->state($id);
        $this->assertSame(9999, $state['input']['prices']['agni']);
        $this->assertSame(9999, $state['input']['prices']['gita']);
        $this->assertSame(9999, $state['input']['prices']['tiktok']);
        $this->assertSame(['unit' => 'GRAM', 'value' => '80'], $state['input']['sku_weight']);
        $this->assertSame(2, $state['agni_repair_sequence']);
        $this->assertDatabaseHas('stock_master', ['id' => $stock, 'stock_qty' => 4]);
        $this->assertDatabaseCount('mobile_variant_attempts', 3);
        $this->postJson(self::URL.'/'.$id.'/repair-agni', $payload)->assertOk();
        $this->assertDatabaseCount('mobile_variant_attempts', 3);
        Http::assertNothingSent();
    }

    public function test_agni_model_repair_rejects_invalid_input_changed_stock_and_uncertain_attempt(): void
    {
        [$id, $stock] = $this->rejectedAgniModelRun();
        $url = self::URL.'/'.$id.'/repair-agni';
        $this->postJson($url, ['price' => 0, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM']])->assertUnprocessable();
        $this->postJson($url, ['price' => 9999, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM'], 'stock' => 4])
            ->assertUnprocessable();
        DB::table('stock_master')->where('id', $stock)->update(['stock_qty' => 5]);
        $this->getJson(self::URL.'/'.$id)->assertJsonPath('data.can_repair_agni', false);
        $this->postJson($url, ['price' => 9999, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM']])->assertConflict();
        DB::table('stock_master')->where('id', $stock)->update(['stock_qty' => 4]);
        DB::table('mobile_variant_guards')->where('source_product_id', '100')->update(['run_id' => $id]);
        $this->getJson(self::URL.'/'.$id)->assertJsonPath('data.can_repair_agni', false);
        $this->postJson($url, ['price' => 9999, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM']])->assertConflict();
        DB::table('mobile_variant_guards')->where('source_product_id', '100')->update(['run_id' => null]);
        DB::table('mobile_variant_attempts')->where('run_id', $id)->where('mutation_kind', 'add_model')
            ->update(['outcome' => 'submitted_unverified']);
        $this->getJson(self::URL.'/'.$id)->assertJsonPath('data.can_repair_agni', false);
        $this->postJson($url, ['price' => 9999, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM']])->assertConflict();
        $this->assertDatabaseCount('mobile_variant_attempts', 3);
        Http::assertNothingSent();
    }

    public function test_queue_can_repair_rejected_price_while_original_manual_sku_still_waits(): void
    {
        [$id] = $this->rejectedAgniModelRun();
        $this->mockCatalog();
        $manual = $this->postJson(self::URL, $this->input())->json('data.run_id');
        $this->postJson(self::URL.'/'.$manual.'/step')->assertJsonPath('data.required_fields', ['seller_sku']);
        $state = $this->state($id) + ['queued_by_server' => true, 'resume_manual_id' => $manual];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['state' => json_encode($state)]);
        DB::table('mobile_variant_queue')->insert(['run_id' => $id]);
        $this->getJson(self::URL.'/'.$id)->assertJsonPath('data.can_repair_agni', true);
        DB::table('mobile_variant_attempts')->where('run_id', $id)->where('mutation_kind', 'add_model')
            ->update(['result' => json_encode(['reason' => 'Shopee menolak add_model (kode product.error_price_ratio, HTTP 200).'])]);
        $this->getJson(self::QUEUE)->assertJsonPath('data.0.queue_notice', 'Shopee menolak perbandingan harga antarvarian. Buka detail untuk mengoreksi harga.');
        $this->postJson(self::URL.'/'.$id.'/repair-agni', ['price' => 20000,
            'sku_weight' => ['value' => '100', 'unit' => 'GRAM']])->assertOk()->assertJsonPath('data.agni_amendment_submitted', true);
        $this->getJson(self::URL.'/source/100')->assertJsonPath('data.run_id', $id);
        $this->assertDatabaseCount('mobile_variant_attempts', 3);
    }

    public function test_agni_model_repair_keeps_a_distinct_gita_price(): void
    {
        [$id] = $this->rejectedAgniModelRun();
        $state = $this->state($id);
        $state['input']['prices']['gita'] = 65000;
        DB::table('mobile_variant_runs')->where('id', $id)->update(['state' => json_encode($state)]);

        $this->postJson(self::URL.'/'.$id.'/repair-agni',
            ['price' => 9999, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM']])->assertOk();
        $this->assertSame(['agni' => 9999, 'gita' => 65000, 'tiktok' => 9999],
            $this->state($id)['input']['prices']);
        Http::assertNothingSent();
    }

    public function test_agni_model_repair_accepts_json_fields_in_either_order(): void
    {
        [$id] = $this->rejectedAgniModelRun();
        $this->postJson(self::URL.'/'.$id.'/repair-agni', [
            'sku_weight' => ['value' => '80', 'unit' => 'GRAM'], 'price' => 9999,
        ])->assertOk()->assertJsonPath('data.phase', 'agni_planning');
        $this->postJson(self::URL.'/'.$id.'/repair-agni', [
            'price' => 9999, 'sku_weight' => ['unit' => 'GRAM', 'value' => '80'],
        ])->assertOk()->assertJsonPath('data.phase', 'agni_planning');
        $this->assertSame(9999, $this->state($id)['input']['prices']['agni']);
        Http::assertNothingSent();
    }

    public function test_active_unsent_agni_model_can_take_uniform_sibling_values_without_replaying_prior_writes(): void
    {
        [$id, $stock] = $this->activeUnsentAgniRepairRun();
        $url = self::URL.'/'.$id.'/repair-agni';
        $this->getJson(self::URL.'/'.$id)->assertJsonPath('data.can_amend_agni', true)
            ->assertJsonPath('data.agni_amendment_submitted', false)
            ->assertJsonPath('data.agni_repair.price', 100000);

        $payload = ['price' => 9999, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM']];
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.phase', 'agni_planning')
            ->assertJsonPath('data.agni_amendment_submitted', true)
            ->assertJsonPath('data.stock_master_id', $stock);
        $state = $this->state($id);
        $this->assertSame(2, $state['agni_repair_sequence']);
        $this->assertSame(['agni' => 9999, 'gita' => 9999, 'tiktok' => 9999], $state['input']['prices']);
        $this->assertSame(['unit' => 'GRAM', 'value' => '80'], $state['input']['sku_weight']);
        $this->assertDatabaseHas('mobile_variant_guards', ['source_product_id' => '100', 'run_id' => $id]);
        $this->assertDatabaseHas('stock_master', ['id' => $stock, 'stock_qty' => 4]);
        $this->assertDatabaseCount('mobile_variant_attempts', 3);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.phase', 'agni_planning');
        Http::assertNothingSent();
    }

    public function test_active_agni_amendment_refuses_started_attempt_stock_drift_wrong_guard_and_busy_step(): void
    {
        [$id, $stock] = $this->activeUnsentAgniRepairRun();
        $url = self::URL.'/'.$id.'/repair-agni';
        $payload = ['price' => 9999, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM']];
        DB::table('mobile_variant_attempts')->insert(['id' => (string) Str::uuid(), 'run_id' => $id,
            'account_key' => self::AGNI, 'mutation_kind' => 'add_model', 'sequence' => 2,
            'attempted_at' => now(), 'outcome' => 'attempted', 'result' => '{}']);
        $this->getJson(self::URL.'/'.$id)->assertJsonPath('data.can_amend_agni', false);
        $this->postJson($url, $payload)->assertConflict();
        DB::table('mobile_variant_attempts')->where('run_id', $id)->where('sequence', 2)->delete();
        DB::table('stock_master')->where('id', $stock)->update(['stock_qty' => 5]);
        $this->postJson($url, $payload)->assertConflict();
        DB::table('stock_master')->where('id', $stock)->update(['stock_qty' => 4]);
        DB::table('mobile_variant_guards')->where('source_product_id', '100')->update(['run_id' => null]);
        $this->postJson($url, $payload)->assertConflict();
        DB::table('mobile_variant_guards')->where('source_product_id', '100')->update(['run_id' => $id]);
        $lock = Cache::lock('mobile-variant-step:'.$id, 30);
        $this->assertTrue($lock->get());
        try { $this->postJson($url, $payload)->assertConflict(); }
        finally { $lock->release(); }
        Http::assertNothingSent();
    }

    public function test_repeating_identical_amendment_after_second_model_attempt_is_a_conflict(): void
    {
        [$id] = $this->activeUnsentAgniRepairRun();
        $url = self::URL.'/'.$id.'/repair-agni';
        $payload = ['price' => 9999, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM']];
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.phase', 'agni_planning');
        DB::table('mobile_variant_attempts')->insert(['id' => (string) Str::uuid(), 'run_id' => $id,
            'account_key' => self::AGNI, 'mutation_kind' => 'add_model', 'sequence' => 2,
            'attempted_at' => now(), 'outcome' => 'submitted_unverified', 'result' => '{}']);

        $this->postJson($url, $payload)->assertConflict();
        Http::assertNothingSent();
    }

    public function test_status_explains_verified_tier_rejected_model_and_unreached_targets_without_raw_receipt(): void
    {
        $id = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        $state = $this->state($id);
        $state['plan']['accounts'] = [
            self::AGNI => ['action' => 'add', 'status' => 'blocked', 'reason_code' => 'marketplace_rejected'],
            MobileVariantRunService::ACCOUNT_KEYS[1] => ['action' => 'blocked', 'reason' => 'Snapshot akun tidak lengkap.'],
            MobileVariantRunService::ACCOUNT_KEYS[2] => ['action' => 'blocked', 'reason' => 'Snapshot akun tidak lengkap.'],
        ];
        $state['agni_kinds'] = ['update_tier_variation', 'add_model'];
        $state['agni_cursor'] = 1;
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'blocked', 'status' => 'blocked',
            'stock_master_id' => 7, 'state' => json_encode($state)]);
        foreach ([['update_tier_variation', 'verified', []],
            ['add_model', 'rejected', ['reason' => 'private signed URL https://invalid.test/?token=secret']]] as $index => [$kind, $outcome, $result]) {
            DB::table('mobile_variant_attempts')->insert(['id' => (string) Str::uuid(), 'run_id' => $id,
                'account_key' => self::AGNI, 'mutation_kind' => $kind, 'sequence' => 1,
                'attempted_at' => now()->addSeconds($index), 'outcome' => $outcome, 'result' => json_encode($result)]);
        }

        $response = $this->getJson(self::URL.'/'.$id)->assertOk();
        $entries = $response->json('data.progress');
        $this->assertSame(['draft', 'account_snapshot', 'account_snapshot', 'stock_recording', 'update_tier_variation', 'add_model'],
            array_column($entries, 'step'));
        $this->assertSame(['verified', 'blocked', 'blocked', 'verified', 'verified', 'rejected'],
            array_column($entries, 'status'));
        $this->assertStringContainsString('Tambah model', $entries[5]['message']);
        $this->assertStringNotContainsString('secret', $response->getContent());
        DB::table('mobile_variant_attempts')->where('run_id', $id)->where('mutation_kind', 'add_model')
            ->update(['result' => json_encode(['reason' => 'Shopee menolak add_model (kode product.invalid, HTTP 400).'])]);
        $safe = $this->getJson(self::URL.'/'.$id)->assertOk()->json('data.progress');
        $this->assertStringContainsString('product.invalid', $safe[5]['message']);
        Http::assertNothingSent();
    }

    public function test_status_exposes_account_block_after_verified_upload_and_preflight_block_before_first_mutation(): void
    {
        $id = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        $state = $this->state($id);
        $state['plan']['accounts'] = [
            self::AGNI => ['action' => 'add', 'status' => 'blocked', 'reason_code' => 'preflight_blocked',
                'reason' => 'Perubahan varian Agni tidak dapat dikirim.'],
            MobileVariantRunService::ACCOUNT_KEYS[1] => ['action' => 'add', 'status' => 'blocked',
                'reason' => 'Snapshot akun tidak lengkap.'],
            MobileVariantRunService::ACCOUNT_KEYS[2] => ['action' => 'edit', 'status' => 'verified'],
        ];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'blocked', 'status' => 'blocked',
            'stock_master_id' => 7, 'state' => json_encode($state)]);
        DB::table('mobile_variant_attempts')->insert(['id' => (string) Str::uuid(), 'run_id' => $id,
            'account_key' => self::AGNI, 'mutation_kind' => 'upload_image', 'sequence' => 1,
            'attempted_at' => now(), 'outcome' => 'verified', 'result' => '{}']);

        $entries = $this->getJson(self::URL.'/'.$id)->assertOk()->json('data.progress');
        $this->assertSame(['draft', 'stock_recording', 'upload_image', 'account_result', 'account_result', 'account_result'],
            array_column($entries, 'step'));
        $this->assertSame(['verified', 'verified', 'verified', 'blocked', 'blocked', 'verified'],
            array_column($entries, 'status'));
        $this->assertStringContainsString('Proses varian tertahan:', $entries[3]['message']);
        $this->assertStringContainsString('Snapshot akun tidak lengkap.', $entries[4]['message']);
        Http::assertNothingSent();
    }

    public function test_public_tier_endpoint_returns_current_agni_definitions(): void
    {
        $expected = ['tiers' => [['name' => 'Warna']], 'variants' => []];
        $this->mock(MobileVariantShopeeGateway::class)->shouldReceive('tierDefinitions')
            ->once()->with('100')->andReturn($expected);

        $this->getJson(self::URL.'/source/100/tiers')->assertOk()->assertExactJson(['data' => $expected]);
    }

    public function test_blocked_unsent_agni_run_reopens_without_repeating_initial_stock_or_upload(): void
    {
        $id = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        $stock = DB::table('stock_master')->insertGetId(['internal_sku' => 'BLUE', 'stock_qty' => 4]);
        $pin = ['account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100',
            'variant_id' => null, 'action' => 'add', 'variant' => null];
        $plan = ['account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100', 'variant_id' => null,
            'stock' => 4, 'mutations' => ['update_tier_variation' => ['item_id' => 100], 'add_model' => ['item_id' => 100]]];
        $state = $this->state($id) + [
            'plan' => ['source' => $pin, 'accounts' => [self::AGNI => ['action' => 'add', 'status' => 'blocked',
                'reason_code' => 'preflight_blocked', 'reason' => 'Perubahan varian Agni tidak dapat dikirim.']]],
            'source_pin' => $pin, 'source_fingerprint' => hash('sha256', json_encode($pin)),
            'agni_plan' => $plan, 'agni_fingerprint' => hash('sha256', json_encode($plan)),
            'agni_kinds' => ['update_tier_variation', 'add_model'], 'agni_cursor' => 0,
            'agni_image_id' => 'uploaded', 'agni_stock_qty' => 4,
            'message' => 'Perubahan varian Agni tidak dapat dikirim.',
        ];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'blocked', 'status' => 'blocked',
            'stock_master_id' => $stock, 'state' => json_encode($state)]);
        DB::table('mobile_variant_guards')->where('source_product_id', '100')->update(['run_id' => null]);
        DB::table('mobile_variant_attempts')->insert(['id' => (string) Str::uuid(), 'run_id' => $id,
            'account_key' => self::AGNI, 'mutation_kind' => 'upload_image', 'sequence' => 1,
            'attempted_at' => now(), 'outcome' => 'verified']);

        DB::table('mobile_variant_attempts')->where('run_id', $id)->update(['outcome' => 'submitted_unverified']);
        $this->getJson(self::URL.'/'.$id)->assertJsonPath('data.can_retry_agni', false);
        DB::table('mobile_variant_attempts')->where('run_id', $id)->update(['outcome' => 'verified']);
        $this->getJson(self::URL.'/'.$id)->assertJsonPath('data.can_retry_agni', true);
        $this->postJson(self::URL.'/'.$id.'/retry-agni')->assertOk()
            ->assertJsonPath('data.phase', 'agni_mutating')->assertJsonPath('data.status', 'running');
        $this->assertSame($id, DB::table('mobile_variant_guards')->where('source_product_id', '100')->value('run_id'));
        $this->assertDatabaseCount('stock_adjustments', 0);
        $this->assertDatabaseCount('mobile_variant_attempts', 1);
        $this->postJson(self::URL.'/'.$id.'/retry-agni')->assertConflict();
        Http::assertNothingSent();
    }

    public function test_old_incomplete_tiktok_snapshot_is_refreshed_after_agni_links(): void
    {
        $id = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        [$agni, $gita, $tiktok] = MobileVariantRunService::ACCOUNT_KEYS;
        $stock = DB::table('stock_master')->insertGetId(['internal_sku' => 'BLUE', 'stock_qty' => 4]);
        DB::table('marketplace_listings')->insert(['stock_master_id' => $stock, 'account_key' => $agni,
            'channel' => 'shopee', 'remote_product_id' => '100', 'remote_variant_id' => '101',
            'remote_identity_hash' => hash('sha256', 'tiktok-refresh'), 'seller_sku' => 'BLUE', 'is_active' => true]);
        $pin = ['account_key' => $agni, 'shop_id' => '11', 'product_id' => '100', 'variant_id' => null,
            'action' => 'add', 'variant' => null];
        $source = ['account_key' => $agni, 'shop_id' => '11', 'product_id' => '100', 'variant_id' => '101',
            'action' => 'add', 'status' => 'verified'];
        $state = $this->state($id) + ['source_pin' => $pin, 'source_fingerprint' => hash('sha256', json_encode($pin)),
            'plan' => ['source' => $source, 'accounts' => [$agni => $source,
                $gita => ['action' => 'skip', 'status' => 'skipped'],
                $tiktok => ['account_key' => $tiktok, 'shop_id' => null, 'product_id' => null,
                    'variant_id' => null, 'action' => 'blocked', 'reason' => 'Snapshot akun tidak lengkap.']]]];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'tiktok_preparing',
            'status' => 'running', 'stock_master_id' => $stock, 'state' => json_encode($state)]);
        $gateway = $this->mock(MobileVariantTiktokGateway::class);
        $gateway->shouldReceive('snapshot')->once()->andReturn(['shop_id' => '22', 'product_id' => '200',
            'variants' => [], 'sku_owners' => [], 'addition_contract' => [
                'ambiguous_fields' => [], 'reason' => null, 'pre_sale' => null]]);
        $gateway->shouldReceive('assertAdditionContract')->once();
        $gateway->shouldReceive('prepare')->once()->andReturn(['account_key' => $tiktok,
            'product_id' => '200', 'variant_id' => null]);

        $this->postJson(self::URL.'/'.$id.'/step')->assertOk()->assertJsonPath('data.phase', 'tiktok_mutating');
        $this->assertSame('add', $this->state($id)['plan']['accounts'][$tiktok]['action']);
        Http::assertNothingSent();
    }

    public function test_blocked_tiktok_measurement_run_can_reopen_unsent_gita_snapshot(): void
    {
        $id = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        [$agni, $gita, $tiktok] = MobileVariantRunService::ACCOUNT_KEYS;
        $stock = DB::table('stock_master')->insertGetId(['internal_sku' => 'BLUE', 'stock_qty' => 4]);
        DB::table('marketplace_listings')->insert(['stock_master_id' => $stock, 'account_key' => $agni,
            'channel' => 'shopee', 'remote_product_id' => '100', 'remote_variant_id' => '101',
            'remote_identity_hash' => hash('sha256', 'gita-retry'), 'seller_sku' => 'BLUE', 'is_active' => true]);
        $pin = ['product_id' => '100', 'variant_id' => null, 'shop_id' => '11'];
        $source = array_replace($pin, ['status' => 'verified', 'variant_id' => '101']);
        $state = $this->state($id) + ['source_pin' => $pin, 'source_fingerprint' => hash('sha256', json_encode($pin)),
            'agni_stock_qty' => 4,
            'plan' => ['source' => $source, 'accounts' => [$agni => $source,
                $gita => ['action' => 'blocked', 'status' => 'blocked', 'reason' => 'Produk Gita yang terkait telah dihapus.'],
                $tiktok => ['action' => 'add', 'status' => 'blocked']]],
            'correction' => ['field' => 'sku_measurements', 'fields' => ['sku_dimensions'], 'resume' => 'tiktok_preparing']];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'blocked', 'status' => 'blocked',
            'stock_master_id' => $stock, 'state' => json_encode($state)]);

        $this->postJson(self::URL.'/'.$id.'/retry-gita')->assertOk()
            ->assertJsonPath('data.phase', 'gita_preparing')->assertJsonPath('data.status', 'running');
        $this->assertSame(null, $this->state($id)['correction'] ?? null);
        $this->postJson(self::URL.'/'.$id.'/retry-gita')->assertConflict();
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_partial_run_reopens_tiktok_only_when_edit_was_never_attempted(): void
    {
        $id = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        [$agni, $gita, $tiktok] = MobileVariantRunService::ACCOUNT_KEYS;
        $stock = DB::table('stock_master')->insertGetId(['internal_sku' => 'BLUE', 'stock_qty' => 4]);
        DB::table('marketplace_listings')->insert(['stock_master_id' => $stock, 'account_key' => $agni,
            'channel' => 'shopee', 'remote_product_id' => '100', 'remote_variant_id' => '101',
            'remote_identity_hash' => hash('sha256', 'tiktok-retry'), 'seller_sku' => 'BLUE', 'is_active' => true]);
        DB::table('marketplace_listings')->insert(['stock_master_id' => $stock, 'account_key' => $gita,
            'channel' => 'shopee', 'remote_product_id' => '200', 'remote_variant_id' => '201',
            'remote_identity_hash' => hash('sha256', 'gita-verified'), 'seller_sku' => 'BLUE', 'is_active' => true]);
        $pin = ['product_id' => '100', 'variant_id' => null, 'shop_id' => '11'];
        $source = array_replace($pin, ['status' => 'verified', 'variant_id' => '101']);
        $state = $this->state($id) + ['source_pin' => $pin, 'source_fingerprint' => hash('sha256', json_encode($pin)),
            'agni_stock_qty' => 4, 'tiktok_image_id' => 'uploaded-uri',
            'plan' => ['source' => $source, 'accounts' => [$agni => $source,
                $gita => ['action' => 'add', 'status' => 'verified', 'product_id' => '200', 'variant_id' => '201'],
                $tiktok => ['action' => 'add', 'status' => 'blocked', 'reason' => 'Snapshot akun tidak lengkap.']]]];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'completed', 'status' => 'partial',
            'stock_master_id' => $stock, 'state' => json_encode($state)]);
        DB::table('mobile_variant_guards')->where('source_product_id', '100')->update(['run_id' => null]);
        DB::table('mobile_variant_attempts')->insert(['id' => (string) Str::uuid(), 'run_id' => $id,
            'account_key' => $tiktok, 'mutation_kind' => 'upload_image', 'sequence' => 1,
            'attempted_at' => now(), 'outcome' => 'verified']);

        $this->postJson(self::URL.'/'.$id.'/retry-tiktok')->assertOk()
            ->assertJsonPath('data.phase', 'tiktok_preparing')->assertJsonPath('data.status', 'running');
        $this->assertSame($id, DB::table('mobile_variant_guards')->where('source_product_id', '100')->value('run_id'));
        $this->postJson(self::URL.'/'.$id.'/retry-tiktok')->assertConflict();
        $this->assertDatabaseCount('mobile_variant_attempts', 1);
        Http::assertNothingSent();
    }

    public function test_definitively_rejected_tiktok_payload_reopens_with_a_new_attempt_number(): void
    {
        $id = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        [$agni, $gita, $tiktok] = MobileVariantRunService::ACCOUNT_KEYS;
        $stock = DB::table('stock_master')->insertGetId(['internal_sku' => 'BLUE', 'stock_qty' => 4]);
        foreach ([[$agni, '100', '101'], [$gita, '200', '201']] as [$account, $product, $variant]) {
            DB::table('marketplace_listings')->insert(['stock_master_id' => $stock, 'account_key' => $account,
                'channel' => 'shopee', 'remote_product_id' => $product, 'remote_variant_id' => $variant,
                'remote_identity_hash' => hash('sha256', $account), 'seller_sku' => 'BLUE', 'is_active' => true]);
        }
        $pin = ['product_id' => '100', 'variant_id' => null, 'shop_id' => '11'];
        $source = array_replace($pin, ['status' => 'verified', 'variant_id' => '101']);
        $oldPlan = ['product_id' => '300', 'body' => ['save_mode' => 'LISTING',
            'skus' => [['seller_sku' => 'BLUE', 'sku_dimensions' => ['length' => 1, 'width' => 1, 'height' => 1,
                'unit' => 'CENTIMETER']]]]];
        $state = $this->state($id) + ['source_pin' => $pin, 'source_fingerprint' => hash('sha256', json_encode($pin)),
            'agni_stock_qty' => 4, 'tiktok_image_id' => 'uploaded-uri', 'tiktok_plan' => $oldPlan,
            'tiktok_fingerprint' => hash('sha256', json_encode($oldPlan)),
            'plan' => ['source' => $source, 'accounts' => [$agni => $source,
                $gita => ['action' => 'add', 'status' => 'verified', 'product_id' => '200', 'variant_id' => '201'],
                $tiktok => ['action' => 'add', 'status' => 'blocked', 'reason_code' => 'marketplace_rejected',
                    'product_id' => '300']]]];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'completed', 'status' => 'partial',
            'stock_master_id' => $stock, 'state' => json_encode($state)]);
        DB::table('mobile_variant_guards')->where('source_product_id', '100')->update(['run_id' => null]);
        DB::table('mobile_variant_attempts')->insert([
            ['id' => (string) Str::uuid(), 'run_id' => $id, 'account_key' => $tiktok,
                'mutation_kind' => 'upload_image', 'sequence' => 1, 'attempted_at' => now(), 'outcome' => 'verified',
                'result' => null],
            ['id' => (string) Str::uuid(), 'run_id' => $id, 'account_key' => $tiktok,
                'mutation_kind' => 'partial_edit', 'sequence' => 1, 'attempted_at' => now(), 'outcome' => 'rejected',
                'result' => json_encode(['reason' => 'TikTok menolak produk (kode 36009004). Periksa kategori, atribut, dan data produk.'])],
        ]);

        $this->postJson(self::URL.'/'.$id.'/retry-tiktok')->assertOk()
            ->assertJsonPath('data.phase', 'tiktok_preparing')->assertJsonPath('data.status', 'running');
        $this->assertSame(2, $this->state($id)['tiktok_edit_sequence']);
        $this->assertDatabaseCount('mobile_variant_attempts', 2);
        Http::assertNothingSent();
    }

    public function test_pre_stock_incomplete_agni_snapshot_can_reopen_same_run_without_any_marketplace_attempt(): void
    {
        $id = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        $state = $this->state($id);
        $state['plan'] = ['source' => ['account_key' => self::AGNI, 'action' => 'blocked',
            'reason' => 'Snapshot akun tidak lengkap.'], 'accounts' => [
                self::AGNI => ['account_key' => self::AGNI, 'action' => 'blocked',
                    'reason' => 'Snapshot akun tidak lengkap.']]];
        $state['message'] = 'Identitas sumber belum pasti.';
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'blocked',
            'status' => 'blocked', 'state' => json_encode($state)]);
        DB::table('mobile_variant_guards')->where('source_product_id', '100')->update(['run_id' => null]);

        $url = self::URL.'/'.$id;
        $this->getJson($url)->assertJsonPath('data.can_retry_agni', true)
            ->assertJsonPath('data.message', 'Pemeriksaan katalog Agni belum lengkap. Periksa ulang katalog Agni.');
        $this->postJson($url.'/retry-agni')->assertOk()
            ->assertJsonPath('data.phase', 'prepare')->assertJsonPath('data.status', 'running');
        $this->assertSame($id, DB::table('mobile_variant_guards')->where('source_product_id', '100')->value('run_id'));
        $this->assertDatabaseCount('stock_master', 0);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        $this->postJson($url.'/retry-agni')->assertConflict();
        Http::assertNothingSent();
    }

    public function test_busy_agni_tier_rejection_can_reopen_same_stock_without_replaying_the_attempt(): void
    {
        $id = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        $stock = DB::table('stock_master')->insertGetId(['internal_sku' => 'BLUE', 'stock_qty' => 4]);
        $pin = ['account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100',
            'variant_id' => null, 'action' => 'add', 'variant' => null];
        $plan = ['account_key' => self::AGNI, 'shop_id' => '11', 'product_id' => '100',
            'variant_id' => null, 'stock' => 4, 'mutations' => [
                'update_tier_variation' => ['item_id' => 100], 'add_model' => ['item_id' => 100]]];
        $state = $this->state($id);
        $state['plan'] = ['source' => $pin, 'source_variant' => null, 'accounts' => [self::AGNI => [
            'action' => 'add', 'status' => 'blocked', 'reason_code' => 'marketplace_rejected']]];
        $state['source_pin'] = $pin;
        $state['source_fingerprint'] = hash('sha256', json_encode($pin));
        $state['agni_plan'] = $plan;
        $state['agni_fingerprint'] = hash('sha256', json_encode($plan));
        $state['agni_kinds'] = ['update_tier_variation', 'add_model'];
        $state['agni_cursor'] = 0;
        $state['agni_stock_qty'] = 4;
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'blocked',
            'status' => 'blocked', 'stock_master_id' => $stock, 'state' => json_encode($state)]);
        DB::table('mobile_variant_guards')->where('source_product_id', '100')->update(['run_id' => null]);
        DB::table('mobile_variant_attempts')->insert(['id' => (string) Str::uuid(), 'run_id' => $id,
            'account_key' => self::AGNI, 'mutation_kind' => 'update_tier_variation', 'sequence' => 1,
            'attempted_at' => now(), 'outcome' => 'rejected', 'result' => json_encode([
                'reason' => 'Shopee menolak update_tier_variation (kode product.error_busi, HTTP 200).'])]);

        $url = self::URL.'/'.$id;
        DB::table('mobile_variant_attempts')->where('run_id', $id)->update(['result' => json_encode([
            'reason' => 'Shopee menolak update_tier_variation (kode product.invalid, HTTP 200).'])]);
        $this->getJson($url)->assertJsonPath('data.can_retry_agni', false);
        $this->postJson($url.'/retry-agni')->assertConflict();
        DB::table('mobile_variant_attempts')->where('run_id', $id)->update(['result' => json_encode([
            'reason' => 'Shopee menolak update_tier_variation (kode product.error_busi, HTTP 200).']),
            'outcome' => 'submitted_unverified']);
        $this->getJson($url)->assertJsonPath('data.can_retry_agni', false);
        $this->postJson($url.'/retry-agni')->assertConflict();
        DB::table('mobile_variant_attempts')->where('run_id', $id)->update(['outcome' => 'rejected']);
        DB::table('stock_master')->where('id', $stock)->update(['stock_qty' => 5]);
        $this->getJson($url)->assertJsonPath('data.can_retry_agni', false);
        $this->postJson($url.'/retry-agni')->assertConflict();
        DB::table('stock_master')->where('id', $stock)->update(['stock_qty' => 4]);
        $this->getJson($url)->assertJsonPath('data.can_retry_agni', true);
        DB::table('mobile_variant_attempts')->insert(['id' => (string) Str::uuid(), 'run_id' => $id,
            'account_key' => self::AGNI, 'mutation_kind' => 'update_tier_variation', 'sequence' => 2,
            'attempted_at' => now(), 'outcome' => 'rejected', 'result' => json_encode([
                'reason' => 'Shopee menolak update_tier_variation (kode product.error_busi, HTTP 200).'])]);
        $this->getJson($url)->assertJsonPath('data.message',
            'Shopee masih menolak setelah dua percobaan. Periksa produk di Seller Centre, lalu coba lagi saat siap.');
        DB::table('mobile_variant_attempts')->where('run_id', $id)->where('sequence', 2)->delete();
        $this->postJson($url.'/retry-agni')->assertOk()->assertJsonPath('data.phase', 'agni_planning')
            ->assertJsonPath('data.stock_master_id', $stock)
            ->assertJsonPath('data.message', 'Katalog Agni akan diperiksa ulang sebelum mencoba pilihan variasi.');
        $this->assertSame(2, $this->state($id)['agni_tier_retry_sequence']);
        $this->assertDatabaseCount('mobile_variant_attempts', 1);
        $this->assertDatabaseHas('stock_master', ['id' => $stock, 'stock_qty' => 4]);
        $this->postJson($url.'/retry-agni')->assertConflict();
        Http::assertNothingSent();
    }

    public function test_pre_stock_source_retry_is_hidden_if_a_marketplace_attempt_exists(): void
    {
        $id = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        $state = $this->state($id);
        $state['plan'] = ['source' => ['account_key' => self::AGNI, 'action' => 'blocked',
            'reason' => 'Snapshot akun tidak lengkap.'], 'accounts' => [
                self::AGNI => ['account_key' => self::AGNI, 'action' => 'blocked',
                    'reason' => 'Snapshot akun tidak lengkap.']]];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'blocked',
            'status' => 'blocked', 'state' => json_encode($state)]);
        DB::table('mobile_variant_guards')->where('source_product_id', '100')->update(['run_id' => null]);
        DB::table('mobile_variant_attempts')->insert(['id' => (string) Str::uuid(), 'run_id' => $id,
            'account_key' => self::AGNI, 'mutation_kind' => 'add_model', 'sequence' => 1,
            'attempted_at' => now(), 'outcome' => 'submitted_unverified']);

        $url = self::URL.'/'.$id;
        $this->getJson($url)->assertJsonPath('data.can_retry_agni', false);
        $this->postJson($url.'/retry-agni')->assertConflict();
        DB::table('mobile_variant_attempts')->where('run_id', $id)->delete();
        $state['source_pin'] = ['product_id' => '100'];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['state' => json_encode($state)]);
        $this->getJson($url)->assertJsonPath('data.can_retry_agni', false);
        $this->postJson($url.'/retry-agni')->assertConflict();
        Http::assertNothingSent();
    }

    public function test_tiktok_package_failure_after_agni_link_keeps_its_specific_safe_reason(): void
    {
        $id = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        [$agni, $gita, $tiktok] = MobileVariantRunService::ACCOUNT_KEYS;
        $stock = DB::table('stock_master')->insertGetId(['internal_sku' => 'BLUE', 'stock_qty' => 4]);
        DB::table('marketplace_listings')->insert(['stock_master_id' => $stock, 'account_key' => $agni,
            'channel' => 'shopee', 'remote_product_id' => '100', 'remote_variant_id' => '101',
            'remote_identity_hash' => hash('sha256', 'tiktok-package-failure'), 'seller_sku' => 'BLUE', 'is_active' => true]);
        $pin = ['account_key' => $agni, 'shop_id' => '11', 'product_id' => '100', 'variant_id' => null,
            'action' => 'add', 'variant' => null];
        $source = ['account_key' => $agni, 'shop_id' => '11', 'product_id' => '100', 'variant_id' => '101',
            'action' => 'add', 'status' => 'verified'];
        $state = $this->state($id) + ['source_pin' => $pin, 'source_fingerprint' => hash('sha256', json_encode($pin)),
            'plan' => ['source' => $source, 'accounts' => [$agni => $source,
                $gita => ['action' => 'skip', 'status' => 'skipped'],
                $tiktok => ['account_key' => $tiktok, 'action' => 'blocked', 'reason' => 'Snapshot akun tidak lengkap.']]]];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'tiktok_preparing',
            'status' => 'running', 'stock_master_id' => $stock, 'state' => json_encode($state)]);
        $this->mock(MobileVariantTiktokGateway::class)->shouldReceive('snapshot')->once()
            ->andThrow(new \DomainException('Kontrak paket SKU TikTok tidak valid.'));

        $result = $this->postJson(self::URL.'/'.$id.'/step')->assertOk()->json('data');
        $this->assertSame('completed', $result['phase']);
        $this->assertSame('Kontrak paket SKU TikTok tidak valid.', $result['accounts'][$tiktok]['reason']);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_mutation_routes_are_public_and_reject_identity_parameters(): void
    {
        $url = self::URL.'/'.Str::uuid();
        $this->postJson($url.'/step')->assertNotFound();
        $this->postJson($url.'/correct')->assertNotFound();
        $this->postJson($url.'/assets')->assertUnprocessable();
        $url = self::URL.'/'.$this->postJson(self::URL, $this->input())->json('data.run_id');
        $this->postJson($url.'/step', ['target_product_id' => '123'])->assertUnprocessable();
        $this->postJson($url.'/correct', ['seller_sku' => 'RED'])->assertConflict();
        Http::assertNothingSent();
    }

    public function test_correcting_declared_source_conflict_rechecks_catalog_and_preserves_request_replay(): void
    {
        $this->actingAs(User::factory()->create());
        $this->mockCatalog();
        $draft = $this->input();
        $id = $this->postJson(self::URL, $draft)->assertOk()->json('data.run_id');
        $url = self::URL.'/'.$id;
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('data.required_fields', ['seller_sku']);
        $this->getJson(self::URL.'/source/100')->assertJsonPath('data.run_id', $id);
        foreach (['shop_id', 'account_key', 'source_product_id', 'target_product_id', 'prices', 'variation_values'] as $key) {
            $this->postJson($url.'/correct', ['seller_sku' => 'RED', $key => '123'])->assertUnprocessable();
        }
        $this->postJson($url.'/correct', ['seller_sku' => ' '])->assertUnprocessable();
        $this->postJson($url.'/correct', ['seller_sku' => 'RED'])->assertOk()
            ->assertJsonPath('data.phase', 'prepare')->assertJsonPath('data.required_fields', []);
        $this->assertSame(1, $this->state($id)['correction_revision']);
        $this->postJson(self::URL, $draft)->assertOk()->assertJsonPath('data.run_id', $id);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('data.phase', 'stock_recording');
        $this->assertSame('RED', $this->state($id)['plan']['seller_sku']);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    public function test_status_projects_only_safe_fields_from_saved_runs(): void
    {
        $this->actingAs(User::factory()->create());
        $id = $this->postJson(self::URL, $this->input())->json('data.run_id');
        $unsafe = 'raw marketplace failure https://invalid.test/photo?signature=private';
        $state = $this->state($id);
        $state['message'] = $unsafe;
        $state['plan']['accounts'] = [self::AGNI => ['account_key' => self::AGNI, 'status' => 'blocked',
            'action' => 'blocked', 'reason' => $unsafe, 'message' => $unsafe, 'shop_id' => $unsafe,
            'token' => 'private', 'signed_url' => $unsafe], 'private' => ['reason' => $unsafe]];
        DB::table('mobile_variant_runs')->where('id', $id)->update([
            'state' => json_encode($state), 'status' => 'private-status', 'phase' => 'private-phase',
        ]);
        foreach ([self::URL.'/'.$id, self::URL.'/source/100'] as $url) {
            $response = $this->getJson($url)->assertOk()->assertJsonPath('data.accounts.'.self::AGNI.'.status', 'blocked');
            $this->assertStringNotContainsString('private', $response->getContent());
            $this->assertStringNotContainsString('raw marketplace', $response->getContent());
        }
        Http::assertNothingSent();
    }

    public function test_uncertain_attempt_cannot_be_corrected_and_only_explicit_step_checks_readback(): void
    {
        $this->actingAs(User::factory()->create());
        $id = $this->postJson(self::URL, $this->input())->json('data.run_id');
        $url = self::URL.'/'.$id;
        $plan = ['mutations' => ['update_price' => []]];
        $state = $this->state($id) + ['agni_plan' => $plan, 'agni_fingerprint' => hash('sha256', json_encode($plan)),
            'agni_cursor' => 0, 'agni_kinds' => ['update_price'], 'plan' => ['accounts' => [self::AGNI => ['action' => 'edit']]]];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'agni_mutating', 'status' => 'running', 'state' => json_encode($state)]);
        $gateway = $this->mock(MobileVariantShopeeGateway::class);
        Http::fake(['test.invalid/*' => Http::response()]);
        $gateway->shouldReceive('prepareSubmission')->once()->andReturn(function () {
            Http::post('https://test.invalid/update');
            throw new \RuntimeException('lost response');
        });
        $gateway->shouldReceive('verifyMutation')->twice()->andReturnUsing(function () {
            Http::get('https://test.invalid/read');
            return ['verified' => false];
        });
        $saved = $this->postJson($url.'/step')->assertOk()->assertJsonPath('data.status', 'submitted_unverified')
            ->assertJsonPath('data.accounts.'.self::AGNI.'.status', 'submitted_unverified')->json();
        $this->getJson($url)->assertExactJson($saved);
        $this->getJson(self::URL.'/source/100')->assertExactJson($saved);
        $this->postJson($url.'/correct', ['seller_sku' => 'RED'])->assertConflict();
        $this->postJson($url.'/step')->assertOk()->assertExactJson($saved);
        $this->assertSame(['POST', 'GET', 'GET'], Http::recorded()->map(fn ($pair) => $pair[0]->method())->all());
        $this->assertDatabaseCount('mobile_variant_attempts', 1);
    }

    public function test_missing_pre_upload_asset_can_be_replaced_for_its_own_channel(): void
    {
        $this->actingAs(User::factory()->create());
        Storage::fake('local');
        $corrected = false;
        $this->mockCatalog(function () use (&$corrected) {
            if ($corrected) {
                Http::get('https://test.invalid/source');
            }
        });
        $draft = $this->input();
        $draft['seller_sku'] = 'RED';
        $draft['initial_stock'] = 4;
        $stage = fn () => $this->post('/api/mobile/variant-assets', ['request_key' => $draft['request_key'],
            'image' => UploadedFile::fake()->image('red.png', 300, 300)], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.asset_id');
        $asset = $stage();
        $draft['images'] = ['agni' => $asset, 'gita' => null, 'tiktok' => null];
        $id = $this->postJson(self::URL, $draft)->assertOk()->json('data.run_id');
        $url = self::URL.'/'.$id;
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('data.phase', 'stock_recording');
        app(MobileVariantShopeeGateway::class)->shouldReceive('prepare')->once()->andReturn([]);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('data.phase', 'agni_submitting');
        $this->travel(25)->hours();
        Storage::disk('local')->assertExists('mobile-variant-assets/'.$asset);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('data.required_fields', ['images.agni']);
        $reload = $this->getJson($url)->assertOk()->json('data');
        $this->assertArrayNotHasKey('request_key', $reload);
        $new = $this->post(self::URL.'/'.$reload['run_id'].'/assets', [
            'image' => UploadedFile::fake()->image('replacement.png', 300, 300),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.asset_id');
        $this->postJson($url.'/correct', ['images' => ['gita' => $new]])->assertUnprocessable();
        $this->postJson($url.'/correct', ['images' => ['agni' => $asset]])->assertUnprocessable();
        $this->postJson($url.'/correct', ['images' => ['agni' => $new]])->assertOk()->assertJsonPath('data.phase', 'agni_submitting');
        $this->assertSame(['agni' => $new, 'gita' => null, 'tiktok' => null], $this->state($id)['input']['images']);
        $stage();
        Storage::disk('local')->assertMissing('mobile-variant-assets/'.$asset);
        $this->postJson(self::URL, $draft)->assertOk()->assertJsonPath('data.run_id', $id);
        $this->assertDatabaseCount('stock_adjustments', 1);
        Http::assertNothingSent();
        $corrected = true;
        $reads = $uploads = 0;
        Http::fake(function ($request) use (&$reads, &$uploads) {
            if ($request->method() === 'GET') {
                if (++$reads === 1) {
                    throw new \Illuminate\Http\Client\ConnectionException('Synthetic preflight timeout.');
                }
            } else {
                ++$uploads;
            }
            return Http::response();
        });
        app(MobileVariantShopeeGateway::class)->shouldReceive('prepareUpload')->once()->andReturn(function () {
            Http::post('https://test.invalid/image');
            return 'verified-image';
        });
        $retry = $this->postJson($url.'/step')->assertOk()->assertJsonPath('data.status', 'running')
            ->assertJsonPath('data.phase', 'agni_submitting')->json();
        $this->getJson(self::URL.'/source/100')->assertExactJson($retry);
        $this->assertArrayNotHasKey('agni_image_attempted_at', $this->state($id));
        $this->assertSame([1, 0], [$reads, $uploads]);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('data.phase', 'agni_planning');
        $this->assertSame([2, 1], [$reads, $uploads]);
    }

    public function test_uncertain_gita_upload_keeps_reconciliation_status_when_tiktok_image_expires(): void
    {
        $this->actingAs(User::factory()->create());
        Storage::fake('local');
        $draft = $this->input();
        $asset = $this->post('/api/mobile/variant-assets', ['request_key' => $draft['request_key'],
            'image' => UploadedFile::fake()->image('target.png', 300, 300)], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.asset_id');
        $draft['images'] = ['gita' => $asset, 'tiktok' => $asset];
        $id = $this->postJson(self::URL, $draft)->assertOk()->json('data.run_id');
        $url = self::URL.'/'.$id;
        [$agni, $gita, $tiktok] = MobileVariantRunService::ACCOUNT_KEYS;
        $stock = DB::table('stock_master')->insertGetId(['internal_sku' => 'BLUE', 'stock_qty' => 4]);
        DB::table('marketplace_listings')->insert(['stock_master_id' => $stock, 'account_key' => $agni,
            'channel' => 'shopee', 'remote_product_id' => '100', 'remote_variant_id' => '101',
            'remote_identity_hash' => hash('sha256', 'fixture'), 'seller_sku' => 'BLUE', 'is_active' => true]);
        $pin = ['product_id' => '100', 'variant_id' => null, 'shop_id' => '11'];
        $source = array_replace($pin, ['status' => 'verified', 'variant_id' => '101']);
        $target = ['shop_id' => '22', 'product_id' => '200', 'variant_id' => null, 'action' => 'add'];
        $state = $this->state($id) + ['source_pin' => $pin, 'source_fingerprint' => hash('sha256', json_encode($pin)),
            'plan' => ['source' => $source, 'accounts' => [$agni => $source, $gita => $target, $tiktok => $target]]];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'gita_preparing', 'status' => 'running',
            'stock_master_id' => $stock, 'state' => json_encode($state)]);
        Http::fake(['test.invalid/*' => Http::response()]);
        $snapshot = function () use ($target) {
            Http::get('https://test.invalid/read');
            return $target + ['variants' => [], 'sku_owners' => []];
        };
        $shopee = $this->mock(MobileVariantShopeeGateway::class);
        $shopee->shouldReceive('snapshot')->once()->andReturnUsing($snapshot);
        $shopee->shouldReceive('checkGitaSource')->once()->with('22', '11', '100', '101', 'BLUE', $draft['variation_values']);
        $shopee->shouldReceive('prepareUpload')->once()->andReturn(function () {
            Http::post('https://test.invalid/upload');
            throw new \Illuminate\Http\Client\ConnectionException('Synthetic upload timeout.');
        });
        $tiktokGateway = $this->mock(MobileVariantTiktokGateway::class);
        $tiktokGateway->shouldReceive('snapshot')->once()->andReturnUsing(function () use ($snapshot) {
            return $snapshot() + ['addition_contract' => ['ambiguous_fields' => [], 'reason' => null, 'pre_sale' => null]];
        });
        $tiktokGateway->shouldReceive('assertAdditionContract')->once();
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('data.phase', 'tiktok_preparing')
            ->assertJsonPath('data.accounts.'.$gita.'.status', 'submitted_unverified');
        $this->travel(25)->hours();
        $saved = $this->postJson($url.'/step')->assertOk()->assertJsonPath('data.required_fields', [])
            ->assertJsonPath('data.phase', 'awaiting_reconciliation')->assertJsonPath('data.status', 'submitted_unverified')
            ->assertJsonPath('data.accounts.'.$tiktok.'.status', 'blocked')->json();
        $this->getJson(self::URL.'/source/100')->assertExactJson($saved);
        $this->postJson($url.'/correct', ['images' => ['tiktok' => $asset]])->assertConflict();
        $this->postJson($url.'/step')->assertExactJson($saved);
        $this->assertSame(['GET', 'POST', 'GET'], Http::recorded()->map(fn ($r) => $r[0]->method())->all());
    }

    public function test_tiktok_pending_review_requires_explicit_readback_to_link_and_release_guard(): void
    {
        $this->actingAs(User::factory()->create());
        $id = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        [$agni, $gita, $tiktok] = MobileVariantRunService::ACCOUNT_KEYS;
        $url = self::URL.'/'.$id;
        $stock = DB::table('stock_master')->insertGetId(['internal_sku' => 'BLUE', 'stock_qty' => 4]);
        DB::table('marketplace_listings')->insert(['stock_master_id' => $stock, 'account_key' => $agni,
            'channel' => 'shopee', 'remote_product_id' => '100', 'remote_variant_id' => '101',
            'remote_identity_hash' => hash('sha256', 'fixture'), 'seller_sku' => 'BLUE', 'is_active' => true]);
        $pin = ['product_id' => '100', 'variant_id' => null, 'shop_id' => '11'];
        $source = array_replace($pin, ['status' => 'verified', 'variant_id' => '101']);
        $plan = ['product_id' => '200', 'variant_id' => null, 'stock' => 4, 'seller_sku' => 'BLUE'];
        $state = $this->state($id) + ['source_pin' => $pin, 'source_fingerprint' => hash('sha256', json_encode($pin)),
            'plan' => ['source' => $source, 'accounts' => [$agni => $source, $gita => ['status' => 'skipped'],
                $tiktok => ['action' => 'add', 'status' => 'under_review']]],
            'tiktok_plan' => $plan, 'tiktok_fingerprint' => hash('sha256', json_encode($plan))];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'tiktok_mutating', 'stock_master_id' => $stock,
            'status' => 'under_review', 'state' => json_encode($state)]);
        DB::table('mobile_variant_attempts')->insert(['id' => (string) Str::uuid(), 'run_id' => $id, 'account_key' => $tiktok,
            'mutation_kind' => 'partial_edit', 'sequence' => 1, 'attempted_at' => now(), 'outcome' => 'verified',
            'result' => json_encode(['status' => 'verified', 'product_id' => '200', 'variant_id' => '201'])]);
        $gateway = $this->mock(MobileVariantTiktokGateway::class);
        $gateway->shouldReceive('verify')->twice()->andReturn(
            ['status' => 'under_review', 'product_id' => '200', 'variant_id' => '201'],
            ['status' => 'verified', 'product_id' => '200', 'variant_id' => '201']);
        $this->mock(MobileVariantCatalogProjector::class)->shouldReceive('project')->once()->with($id);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('data.status', 'under_review');
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'under_review')
            ->assertJsonPath('data.message', 'Perubahan varian sedang ditinjau TikTok.');
        $this->getJson(self::URL.'/source/100')->assertJsonPath('data.run_id', $id);
        $this->postJson($url.'/step')->assertOk()->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.accounts.'.$tiktok.'.status', 'verified');
        $this->getJson(self::URL.'/source/100')->assertExactJson(['data' => null]);
        $this->assertDatabaseHas('marketplace_listings', ['account_key' => $tiktok, 'remote_variant_id' => '201']);
    }

    public function test_interrupted_image_upload_keeps_source_guard_and_never_offers_a_correction(): void
    {
        $this->actingAs(User::factory()->create());
        $id = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        $state = $this->state($id);
        $state['input']['images']['agni'] = (string) Str::uuid();
        $state['agni_image_attempted_at'] = now()->toISOString();
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'agni_submitting', 'status' => 'running',
            'state' => json_encode($state)]);
        $url = self::URL.'/'.$id;
        $saved = $this->postJson($url.'/step')->assertOk()->assertJsonPath('data.status', 'submitted_unverified')
            ->assertJsonPath('data.required_fields', [])->json();
        $this->getJson(self::URL.'/source/100')->assertExactJson($saved);
        $this->postJson($url.'/correct', ['images' => ['agni' => (string) Str::uuid()]])->assertConflict();
        $this->postJson($url.'/step')->assertExactJson($saved);
        $this->postJson(self::URL, $this->input())->assertConflict();
        Http::assertNothingSent();
    }
}
