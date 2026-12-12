<?php

namespace Tests\Feature;

use App\Services\MarketplaceStockMirrorTransport;
use App\Services\MobileVariantImages;
use App\Services\MobileVariantRunService;
use App\Services\MobileVariantTiktokGateway;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MobileVariantAgniPlanTest extends TestCase
{
    private const AGNI = 'shopee-agnishopbjm';

    private string $existingSku = 'OLD';

    private string $existingOption = 'Red';

    private ?int $driftAtModelRead = null;

    private int $modelReads = 0;

    private ?string $uploadPreflightFailure = null;

    private ?string $attemptDuringPost = null;

    private bool $loseUploadLease = false;

    private bool $readUnavailable = false;

    private bool $twoTiers = false;
    private bool $existingColorHasImage = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate')->assertExitCode(0);
        Http::preventStrayRequests();
        Storage::fake('local');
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

        $this->mock(MobileVariantTiktokGateway::class)->shouldReceive('snapshot')
            ->andThrow(new \DomainException('Unavailable'));
        $transport = $this->getMockBuilder(MarketplaceStockMirrorTransport::class)
            ->disableOriginalConstructor()->onlyMethods(['context'])->getMock();
        $transport->method('context')->willReturnCallback(function (string $account) {
            if ($this->uploadPreflightFailure === 'token') {
                throw new \App\Services\MarketplaceTokenExpired();
            }
            return [
                'shop_id' => $account === self::AGNI && $this->uploadPreflightFailure !== 'shop' ? '11' : '22',
                'token' => 'fake-token',
                'config' => ['host' => 'https://'.$account.'.invalid', 'partner_key' => 'fake-key', 'partner_id' => 1],
            ];
        });
        $this->app->instance(MarketplaceStockMirrorTransport::class, $transport);
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($this->readUnavailable && $request->method() === 'GET') {
                throw new \Illuminate\Http\Client\ConnectionException('Synthetic read timeout');
            }
            if ($request->method() === 'POST') {
                $this->assertSame('https://'.self::AGNI.'.invalid', substr($request->url(), 0, strpos($request->url(), $path)));
                $this->assertSame('/api/v2/media_space/upload_image', $path);
                $this->attemptDuringPost = DB::table('mobile_variant_attempts')->where([
                    'account_key' => self::AGNI, 'mutation_kind' => 'upload_image', 'sequence' => 1,
                ])->value('outcome');
                $this->assertSame(0, DB::transactionLevel());
                if ($this->loseUploadLease) {
                    DB::table('sync_runtime_statuses')->where('runtime_key', 'stb_sync_worker')
                        ->update(['marketplace_operation' => null, 'marketplace_operation_token' => null,
                            'marketplace_operation_locked_until_at' => null]);
                }
            }

            if (basename($path) === 'get_model_list' && ++$this->modelReads === $this->driftAtModelRead) {
                $this->existingSku = 'DRIFTED-DURING-PREPARE';
            }

            return Http::response(['error' => '', 'response' => match (basename($path)) {
                'get_item_list' => ['total_count' => 0, 'has_next_page' => false],
                'get_item_base_info' => ['item_list' => [[
                    'item_id' => 100, 'item_name' => 'Catalog', 'item_sku' => '', 'has_model' => true,
                ]]],
                'get_model_list' => [
                    'tier_variation' => [
                        ['name' => 'Color', 'option_list' => [['option' => $this->existingOption]
                            + ($this->existingColorHasImage ? ['image' => ['image_id' => 'red-image']] : [])]],
                        ...($this->twoTiers ? [['name' => 'Size', 'option_list' => [['option' => 'S']]]] : []),
                    ],
                    'model' => [[
                        'model_id' => 101, 'tier_index' => $this->twoTiers ? [0, 0] : [0], 'model_sku' => $this->existingSku,
                        'price_info' => [['original_price' => 50000]],
                        'stock_info_v2' => ['seller_stock' => [['stock' => 5]]],
                    ]],
                ],
                'upload_image' => ['image_info' => ['image_id' => 'agni-image-123']],
            }]);
        });
    }

    public function test_add_uploads_staged_agni_image_then_freezes_ordered_tier_and_add_model(): void
    {
        $requestKey = (string) Str::uuid();
        $asset = app(MobileVariantImages::class)->store(
            UploadedFile::fake()->image('variant.png', 300, 300), $requestKey,
        );
        $bytes = Storage::disk('local')->get('mobile-variant-assets/'.$asset['asset_id']);
        $service = app(MobileVariantRunService::class);
        $id = $this->recordStock(['request_key' => $requestKey, 'images' => ['agni' => $asset['asset_id']]]);

        $this->assertSame('agni_planning', $service->step($id)['phase']);
        $this->assertSame('agni-image-123', $this->state($id)['agni_image_id']);
        $this->assertArrayNotHasKey('agni_plan', $this->state($id));
        $this->assertSame('agni_mutating', $service->step($id)['phase']);

        $state = $this->state($id);
        $this->assertSame(['update_tier_variation', 'add_model'], $state['agni_kinds']);
        $this->assertSame(0, $state['agni_cursor']);
        $this->assertSame('agni-image-123', $state['agni_plan']['image_id']);
        $this->assertSame(['option' => 'Blue', 'image' => ['image_id' => 'agni-image-123']],
            data_get($state, 'agni_plan.mutations.update_tier_variation.tier_variation.0.option_list.1'));
        $this->assertSame([
            'tier_index' => [1], 'model_sku' => 'NEW', 'original_price' => 70000, 'seller_stock' => [['stock' => 4]],
        ], data_get($state, 'agni_plan.mutations.add_model.model_list.0'));
        $this->assertSame(hash('sha256', json_encode($state['agni_plan'], JSON_THROW_ON_ERROR)), $state['agni_fingerprint']);

        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
        Http::assertSent(fn (Request $request) => $request->hasFile('image', $bytes, 'variant.png'));
        $this->assertSame('attempted', $this->attemptDuringPost);
        $this->assertDatabaseHas('mobile_variant_attempts', [
            'run_id' => $id, 'account_key' => self::AGNI, 'mutation_kind' => 'upload_image', 'outcome' => 'verified',
        ]);
    }

    public function test_staged_photo_on_all_photo_product_passes_pre_stock_check_then_uploads(): void
    {
        $this->existingColorHasImage = true;
        $requestKey = (string) Str::uuid();
        $asset = app(MobileVariantImages::class)->store(
            UploadedFile::fake()->image('pelangi.png', 300, 300), $requestKey,
        );
        $id = $this->recordStock(['request_key' => $requestKey, 'images' => ['agni' => $asset['asset_id']]]);
        $service = app(MobileVariantRunService::class);
        $this->assertSame('agni_planning', $service->step($id)['phase']);
        $this->assertSame('agni_mutating', $service->step($id)['phase']);
        $this->assertSame('agni-image-123', $this->state($id)['agni_plan']['image_id']);
    }

    public function test_expired_agni_token_during_planning_explains_why_continue_did_not_advance(): void
    {
        $requestKey = (string) Str::uuid();
        $asset = app(MobileVariantImages::class)->store(
            UploadedFile::fake()->image('variant.png', 300, 300), $requestKey,
        );
        $service = app(MobileVariantRunService::class);
        $id = $this->recordStock(['request_key' => $requestKey, 'images' => ['agni' => $asset['asset_id']]]);
        $this->assertSame('agni_planning', $service->step($id)['phase']);

        $this->uploadPreflightFailure = 'token';
        $waiting = $service->step($id);
        $this->assertSame('agni_planning', $waiting['phase']);
        $this->assertSame('running', $waiting['status']);
        $this->assertStringContainsString('Token Shopee Agni kedaluwarsa', $waiting['step_notice'] ?? '');
        $this->assertArrayNotHasKey('step_notice', $service->show($id));
        $this->assertDatabaseCount('stock_adjustments', 1);
        $this->assertDatabaseCount('mobile_variant_attempts', 1);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    public static function openingBalances(): array
    {
        return [[0], [7]];
    }

    #[DataProvider('openingBalances')]
    public function test_incomplete_add_options_are_correctable_before_opening_stock_or_upload(int $quantity): void
    {
        $this->twoTiers = true;
        $key = (string) Str::uuid();
        $asset = app(MobileVariantImages::class)->store(UploadedFile::fake()->image('variant.png', 300, 300), $key);
        $service = app(MobileVariantRunService::class);
        $color = ['name' => 'Color', 'value' => 'Blue'];
        $id = $service->start(['request_key' => $key, 'operation' => 'add', 'source_product_id' => '100',
            'seller_sku' => 'NEW', 'variation_values' => [$color], 'prices' => ['agni' => 24], 'initial_stock' => $quantity,
            'images' => ['agni' => $asset['asset_id']]])['run_id'];
        $service->step($id);
        $blocked = $service->step($id);
        $this->assertDatabaseCount('stock_master', 0);
        $this->assertDatabaseCount('stock_adjustments', 0);
        $this->assertNoWritesOrPlanAttempts();
        $this->assertSame('blocked', $blocked['phase']);
        $this->assertSame(['variation_values'], $blocked['required_fields']);
        $service->correct($id, ['variation_values' => [$color, ['name' => 'Size', 'value' => 'S']]]);
        $service->step($id);
        $this->assertSame('agni_submitting', $service->step($id)['phase']);
        $this->assertDatabaseHas('stock_master', ['internal_sku' => 'NEW', 'stock_qty' => $quantity]);
        $this->assertDatabaseCount('stock_adjustments', $quantity > 0 ? 1 : 0);
        $this->assertNoWritesOrPlanAttempts();
    }

    public static function uploadPreflightFailures(): array
    {
        return [['shop'], ['token'], ['bytes']];
    }

    #[DataProvider('uploadPreflightFailures')]
    public function test_upload_preflight_failure_keeps_zero_post_proof(string $failure): void
    {
        $key = (string) Str::uuid();
        $asset = app(MobileVariantImages::class)->store(UploadedFile::fake()->image('variant.png', 300, 300), $key);
        $id = $this->recordStock(['request_key' => $key, 'images' => ['agni' => $asset['asset_id']]]);
        if ($failure === 'bytes') {
            Storage::disk('local')->put('mobile-variant-assets/'.$asset['asset_id'], 'damaged');
        }
        $this->uploadPreflightFailure = $failure;
        $runner = app(MobileVariantRunService::class);
        $status = $runner->step($id);
        $this->assertArrayNotHasKey('agni_image_attempted_at', $this->state($id));
        $this->assertNoWritesOrPlanAttempts();
        if ($failure === 'token') {
            $this->assertSame('agni_submitting', $status['phase']);
            $this->uploadPreflightFailure = null;
            $this->assertSame('agni_planning', $runner->step($id)['phase']);
            $this->assertDatabaseCount('stock_adjustments', 1);
        } elseif ($failure === 'bytes') {
            $this->assertSame(['images.agni'], $status['required_fields']);
        } else {
            $this->assertSame('blocked', $status['status']);
        }
    }

    public function test_edit_uses_current_recorded_balance_and_separate_pinned_model_mutations(): void
    {
        $service = app(MobileVariantRunService::class);
        $id = $this->recordEdit();
        $this->assertSame('agni_mutating', $service->step($id)['phase']);
        $state = $this->state($id);
        $this->assertSame(['update_model', 'update_price', 'update_stock'], $state['agni_kinds']);
        $this->assertSame('101', $state['agni_plan']['variant_id']);
        $this->assertSame([['model_id' => 101, 'model_sku' => 'NEW']],
            data_get($state, 'agni_plan.mutations.update_model.model'));
        $this->assertSame([['model_id' => 101, 'original_price' => 70000]],
            data_get($state, 'agni_plan.mutations.update_price.price_list'));
        $this->assertSame([['model_id' => 101, 'seller_stock' => [['stock' => 8]]]],
            data_get($state, 'agni_plan.mutations.update_stock.stock_list'));
        $this->assertNoWritesOrPlanAttempts();
    }

    public static function driftCases(): array
    {
        return [['sku'], ['option'], ['stock']];
    }

    #[DataProvider('driftCases')]
    public function test_pin_or_balance_drift_blocks_before_freezing(string $drift): void
    {
        $service = app(MobileVariantRunService::class);
        $id = $this->recordEdit();
        match ($drift) {
            'sku' => $this->existingSku = 'DRIFTED',
            'option' => $this->existingOption = 'Green',
            'stock' => DB::table('stock_master')->update(['stock_qty' => 9]),
        };
        $this->assertSame('blocked', $service->step($id)['phase']);
        $this->assertArrayNotHasKey('agni_plan', $this->state($id));
        $this->assertNoWritesOrPlanAttempts();
    }

    public function test_unavailable_staged_image_blocks_with_correction_reason(): void
    {
        $requestKey = (string) Str::uuid();
        $asset = app(MobileVariantImages::class)->store(
            UploadedFile::fake()->image('variant.png', 300, 300), $requestKey,
        );
        $id = $this->recordStock(['request_key' => $requestKey, 'images' => ['agni' => $asset['asset_id']]]);
        Storage::disk('local')->delete('mobile-variant-assets/'.$asset['asset_id']);

        $result = app(MobileVariantRunService::class)->step($id);
        $this->assertSame('blocked', $result['phase']);
        $this->assertStringContainsString('gambar', strtolower($result['message']));
        $this->assertArrayNotHasKey('agni_plan', $this->state($id));
        $this->assertNoWritesOrPlanAttempts();
    }

    public function test_opening_stock_remains_resumable_after_no_image_planning_timeout(): void
    {
        $id = $this->recordStock();
        $service = app(MobileVariantRunService::class);
        $this->readUnavailable = true;
        $waiting = $service->step($id);
        $this->assertSame('agni_submitting', $waiting['phase']);
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $id]);
        $this->readUnavailable = false;
        $ready = $service->step($id);
        $this->assertSame($waiting['stock_master_id'], $ready['stock_master_id']);
        $this->assertSame('agni_mutating', $ready['phase']);
        $this->assertDatabaseCount('stock_adjustments', 1);
        $this->assertNoWritesOrPlanAttempts();
    }

    public function test_source_pin_is_rechecked_on_the_payload_building_read(): void
    {
        $id = $this->recordEdit();
        $this->driftAtModelRead = $this->modelReads + 2;

        $this->assertSame('blocked', app(MobileVariantRunService::class)->step($id)['phase']);
        $this->assertSame($this->driftAtModelRead, $this->modelReads);
        $this->assertArrayNotHasKey('agni_plan', $this->state($id));
        $this->assertNoWritesOrPlanAttempts();
    }

    public function test_expired_image_cannot_authorize_an_upload_even_when_recovery_can_read_it(): void
    {
        $requestKey = (string) Str::uuid();
        $images = app(MobileVariantImages::class);
        $asset = $images->store(UploadedFile::fake()->image('variant.png', 300, 300), $requestKey);
        $id = $this->recordStock(['request_key' => $requestKey, 'images' => ['agni' => $asset['asset_id']]]);
        $this->travel(25)->hours();

        $this->assertNotSame('', $images->read($asset['asset_id'], $requestKey));
        $run = app(MobileVariantRunService::class)->step($id);
        $this->assertSame('blocked', $run['phase']);
        $this->assertStringContainsString('gambar', $run['message']);
        $this->assertDatabaseHas('stock_master', ['id' => $run['stock_master_id'], 'stock_qty' => 4]);
        $this->assertDatabaseHas('stock_adjustments', ['stock_master_id' => $run['stock_master_id'], 'delta' => 4]);
        $this->assertNoWritesOrPlanAttempts();
    }

    public function test_accepted_upload_with_lost_lease_is_not_replayed_after_reload(): void
    {
        $requestKey = (string) Str::uuid();
        $asset = app(MobileVariantImages::class)->store(
            UploadedFile::fake()->image('variant.png', 300, 300), $requestKey,
        );
        $id = $this->recordStock(['request_key' => $requestKey, 'images' => ['agni' => $asset['asset_id']]]);
        $this->loseUploadLease = true;
        try {
            app(MobileVariantRunService::class)->step($id);
            $this->fail('Expected lease renewal to fail after the upload.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('kedaluwarsa', $exception->getMessage());
        }
        $this->loseUploadLease = false;

        $service = app(MobileVariantRunService::class);
        $this->assertArrayNotHasKey('agni_image_id', $this->state($id));
        $run = $service->step($id);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
        $this->assertSame('blocked', $run['phase']);
        $this->assertStringContainsString('status unggahan', $run['message']);
        $this->assertSame($run, $service->show($id));
        $this->assertSame($run, $service->step($id));
        $this->assertArrayNotHasKey('agni_plan', $this->state($id));
        $this->assertDatabaseHas('mobile_variant_attempts', [
            'run_id' => $id, 'account_key' => self::AGNI, 'mutation_kind' => 'upload_image', 'outcome' => 'submitted_unverified',
        ]);
    }

    private function recordEdit(): string
    {
        $stock = DB::table('stock_master')->insertGetId(['internal_sku' => 'OLD', 'stock_qty' => 8]);
        DB::table('marketplace_listings')->insert([
            'stock_master_id' => $stock, 'account_key' => self::AGNI, 'channel' => 'shopee',
            'remote_product_id' => '100', 'remote_variant_id' => '101',
            'remote_identity_hash' => hash('sha256', 'existing-model'), 'is_active' => true,
        ]);

        return $this->recordStock([
            'operation' => 'edit', 'source_variant_id' => '101',
            'variation_values' => [['name' => 'Color', 'value' => 'Red']],
        ]);
    }

    private function recordStock(array $input = []): string
    {
        $draft = $input + [
            'request_key' => (string) Str::uuid(), 'operation' => 'add', 'source_product_id' => '100',
            'seller_sku' => 'NEW', 'variation_values' => [['name' => 'Color', 'value' => 'Blue']],
            'prices' => ['agni' => 70000],
        ];
        if ($draft['operation'] === 'add') {
            $draft['initial_stock'] = 4;
        }
        $service = app(MobileVariantRunService::class);
        $id = $service->start($draft)['run_id'];
        $this->assertSame('stock_recording', $service->step($id)['phase']);
        $this->assertSame('agni_submitting', $service->step($id)['phase']);

        return $id;
    }

    private function state(string $id): array
    {
        return json_decode(DB::table('mobile_variant_runs')->where('id', $id)->value('state'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertNoWritesOrPlanAttempts(): void
    {
        $this->assertCount(0, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }
}
