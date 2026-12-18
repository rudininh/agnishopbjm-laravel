<?php

namespace Tests\Feature;

use App\Services\MobileVariantImages;
use App\Services\MobileVariantAttemptService;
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

class MobileVariantTiktokRunTest extends TestCase
{
    private const AGNI = 'shopee-agnishopbjm';
    private const GITA = 'shopee-gitacollectionbjm';
    private const TIKTOK = 'tiktok-agnishopbjm';

    private string $id;
    private int $stock;
    private array $sent = [];
    private array $live;
    private array $review;
    private array $requests = [];
    private bool $absent = false;
    private bool $timeout = false;
    private bool $uploadTimeout = false;
    private ?array $uploadError = null;
    private string $sourceSku = 'BLUE';
    private string $imageBytes = '';
    private int $uploads = 0;
    private bool $failCatalogRead = false;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->artisan('migrate')->assertExitCode(0);
        Schema::create('stock_master', function (Blueprint $t) {
            $t->id();
            $t->integer('stock_qty');
        });
        $this->stock = DB::table('stock_master')->insertGetId(['stock_qty' => 7]);
        config(['marketplace_accounts.accounts.'.self::AGNI => ['enabled' => true, 'channel' => 'shopee',
            'credentials' => ['partner_id' => 123, 'partner_key' => 'test', 'host' => 'https://shop.test', 'redirect_url' => 'https://local.test']],
            'marketplace_accounts.accounts.'.self::TIKTOK => ['enabled' => true, 'channel' => 'tiktok',
            'credentials' => ['app_key' => 'app', 'app_secret' => 'test', 'api_host' => 'https://tt.test', 'auth_host' => 'https://tt.test', 'redirect_url' => 'https://local.test']]]);
        DB::table('shopee_tokens')->insert(['account_key' => self::AGNI, 'shop_id' => 11, 'access_token' => 'fake',
            'is_active' => true, 'access_token_expire_at' => now()->addHour()]);
        Schema::create('tiktok_tokens', function (Blueprint $t) {
            $t->id();
            foreach (['account_key', 'shop_id', 'access_token'] as $column) {
                $t->string($column);
            }
            $t->boolean('is_active');
            $t->timestamp('access_token_expire_at');
        });
        DB::table('tiktok_tokens')->insert(['account_key' => self::TIKTOK, 'shop_id' => '33', 'access_token' => 'fake',
            'is_active' => true, 'access_token_expire_at' => now()->addHour()]);
        Schema::create('tiktok_shops', function (Blueprint $t) {
            $t->string('shop_id');
            $t->string('cipher');
        });
        DB::table('tiktok_shops')->insert(['shop_id' => '33', 'cipher' => 'sample']);
        $this->live = ['id' => '90', 'shop_id' => '33', 'title' => 'Colors', 'status' => 'ACTIVATE',
            'audit' => ['status' => 'APPROVED'], 'package_weight' => ['value' => '10', 'unit' => 'GRAM'],
            'package_dimensions' => ['length' => '2', 'width' => '3', 'height' => '4', 'unit' => 'CENTIMETER'],
            'skus' => [$this->sku('901', 'INT-10-RED', 'Red')]];
        Http::fake(fn (Request $request) => $this->marketplace($request));
    }

    private function sku(string $id, string $sku, string $value): array
    {
        return ['id' => $id, 'seller_sku' => $sku, 'price' => ['currency' => 'IDR', 'sale_price' => '12345'],
            'inventory' => [['warehouse_id' => 'wh', 'quantity' => 23]],
            'sales_attributes' => [['id' => '100', 'name' => 'Color', 'value_name' => $value]]];
    }

    private function marketplace(Request $r)
    {
        $path = parse_url($r->url(), PHP_URL_PATH);
        $this->requests[] = [$r->method(), $path];
        if (str_ends_with($path, 'get_item_base_info')) {
            return Http::response(['error' => '', 'response' => ['item_list' => [['item_id' => 10, 'shop_id' => 11,
                'item_status' => 'NORMAL', 'item_name' => 'Colors', 'description' => 'Original', 'image' => ['image_url_list' => ['https://img.test/main.jpg']]]]]]);
        }
        if (str_ends_with($path, 'get_model_list')) {
            return Http::response(['error' => '', 'response' => ['model' => [['model_id' => 102, 'model_sku' => $this->sourceSku,
                'model_name' => 'Blue', 'tier_index' => [0], 'price_info' => [['currency' => 'IDR', 'current_price' => 123]],
                'normal_stock' => 9]], 'tier_variation' => [['name' => 'Color', 'option_list' => [['option' => 'Blue']]]]]]);
        }
        if (str_ends_with($path, '/search')) {
            return Http::response(['code' => 0, 'data' => ['products' => $this->absent ? [] : [['id' => '90']], 'next_page_token' => '']]);
        }
        if ($path === '/product/202309/products/90') {
            if ($this->failCatalogRead) {
                $this->failCatalogRead = false;
                return Http::response([], 503);
            }
            return Http::response(['code' => 0, 'data' => str_contains($r->url(), 'return_under_review_version') ? $this->review : $this->live]);
        }
        if (str_ends_with($path, '/images/upload')) {
            $this->uploads++;
            $this->assertSame(0, DB::transactionLevel());
            $this->assertStringContainsString($this->imageBytes, $r->body());
            $this->assertArrayHasKey('tiktok_image_attempted_at', $this->state());
            $this->assertDatabaseHas('mobile_variant_attempts', ['run_id' => $this->id, 'account_key' => self::TIKTOK,
                'mutation_kind' => 'upload_image', 'sequence' => 1, 'outcome' => 'attempted']);
            if ($this->uploadError !== null) {
                return Http::response($this->uploadError, 400);
            }
            return $this->uploadTimeout ? Http::failedConnection() : Http::response(['code' => 0, 'data' => ['uri' => 'blue-image']]);
        }
        if (str_ends_with($path, '/partial_edit')) {
            $this->sent[] = $r->data();
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseHas('mobile_variant_attempts', ['run_id' => $this->id, 'mutation_kind' => 'partial_edit', 'outcome' => 'attempted']);
            return $this->timeout ? Http::failedConnection() : Http::response(['code' => 0, 'data' => []]);
        }
        throw new \LogicException('Unexpected fake request '.$path);
    }

    private function state(): array
    {
        return json_decode(DB::table('mobile_variant_runs')->where('id', $this->id)->value('state'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function handoff(string $action = 'add', string $gita = 'verified', bool $image = false, bool $enqueue = false): void
    {
        $this->absent = $action === 'skip';
        $editing = $action === 'edit';
        if ($editing) {
            $this->live['skus'][] = $this->sku('902', 'OLD', 'Old');
        }
        $this->review = $this->live;
        $draft = ['request_key' => (string) Str::uuid(), 'operation' => 'edit', 'source_product_id' => '10',
            'source_variant_id' => '102', 'seller_sku' => 'BLUE', 'prices' => ['agni' => 123, 'tiktok' => 456],
            'variation_values' => [['name' => 'Color', 'value' => 'Blue']]];
        if ($image) {
            Storage::fake('local');
            $file = UploadedFile::fake()->image('blue.png', 300, 300);
            $this->imageBytes = file_get_contents($file->getRealPath());
            $draft['images']['tiktok'] = app(MobileVariantImages::class)->store($file, $draft['request_key'])['asset_id'];
        }
        $this->id = app(MobileVariantRunService::class)->start($draft, $enqueue)['run_id'];
        $source = ['account_key' => self::AGNI, 'product_id' => '10', 'variant_id' => '102', 'shop_id' => '11',
            'action' => 'edit', 'status' => 'verified', 'seller_sku' => 'BLUE'];
        $target = ['account_key' => self::TIKTOK, 'shop_id' => '33', 'product_id' => $this->absent ? null : '90',
            'variant_id' => $editing ? '902' : null, 'action' => $action];
        foreach ([$source, ...($editing ? [$target] : [])] as $row) {
            $agni = $row['account_key'] === self::AGNI;
            DB::table('marketplace_listings')->insert(['stock_master_id' => $this->stock, 'account_key' => $row['account_key'],
                'channel' => $agni ? 'shopee' : 'tiktok', 'remote_product_id' => $row['product_id'], 'remote_variant_id' => $row['variant_id'],
                'seller_sku' => $agni ? 'BLUE' : 'OLD', 'remote_identity_hash' => hash('sha256', $row['account_key']), 'is_active' => true]);
        }
        $pin = array_diff_key($source, ['status' => null, 'seller_sku' => null]) + ['variant' => ['seller_sku' => 'OLD']];
        $state = $this->state() + ['source_pin' => $pin, 'source_fingerprint' => hash('sha256', json_encode($pin)),
            'plan' => ['source' => $source, 'accounts' => [self::AGNI => $source, self::GITA => ['status' => $gita], self::TIKTOK => $target]]];
        DB::table('mobile_variant_runs')->where('id', $this->id)->update(['stock_master_id' => $this->stock, 'phase' => 'tiktok_preparing',
            'status' => 'running', 'state' => json_encode($state)]);
    }

    public function test_recover_only_unsent_destination_catalogs_without_repeating_agni(): void
    {
        $this->handoff(enqueue: true);
        $state = $this->state();
        $state['agni_stock_qty'] = 7;
        foreach ([self::GITA, self::TIKTOK] as $account) {
            $state['plan']['accounts'][$account] = ['action' => 'blocked', 'status' => 'blocked',
                'reason' => 'Snapshot akun tidak lengkap.'];
        }
        DB::table('mobile_variant_guards')->where('run_id', $this->id)->update(['run_id' => null]);
        $query = DB::table('mobile_variant_runs')->where('id', $this->id);
        $query->update(['status' => 'partial', 'phase' => 'completed',
            'state' => json_encode($state + ['tiktok_image_attempted_at' => 'attempted'])]);
        $service = app(MobileVariantRunService::class);
        $this->assertFalse($service->resumeUnsentTargets($this->id));
        $query->update(['state' => json_encode($state)]);
        $this->assertTrue($service->resumeUnsentTargets($this->id));
        $this->assertFalse($service->resumeUnsentTargets($this->id));
        $this->assertSame('gita_preparing', $service->show($this->id)['phase']);
        $this->assertSame('verified', $this->state()['plan']['accounts'][self::AGNI]['status']);
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $this->id]);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    public function test_transient_catalog_get_does_not_abort_variant_or_repeat_write(): void
    {
        $this->handoff(enqueue: true);
        $this->failCatalogRead = true;
        $this->assertSame('tiktok_mutating', $this->step()['phase']);
        $this->assertSame([], $this->sent);
    }

    public function test_queue_rechecks_interrupted_catalog_before_any_upload_with_bounded_attempts(): void
    {
        $this->handoff(enqueue: true);
        $this->mock(MobileVariantTiktokGateway::class)->shouldReceive('snapshot')->times(3)
            ->andThrow(new \RuntimeException('interrupted catalog'));
        for ($i = 0; $i < 2; $i++) {
            $result = $this->step();
            $this->assertSame('tiktok_preparing', $result['phase']);
            $this->assertStringContainsString('katalog', $result['step_notice']);
        }
        $this->assertSame('partial', $this->step()['status']);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    private function step(): array
    {
        return app(MobileVariantRunService::class)->step($this->id);
    }

    public static function mutations(): array
    {
        return [['add', 'blocked', true], ['edit', 'verified', false]];
    }

    #[DataProvider('mutations')]
    public function test_submission_and_get_only_recovery_through_review_and_live(string $action, string $gita, bool $image): void
    {
        $this->handoff($action, $gita, $image);
        $this->timeout = true;
        if ($image) {
            $this->step();
            $this->assertSame(1, $this->uploads);
            $this->assertSame([], $this->sent);
        }
        $this->step();
        $result = $this->step();
        $this->assertCount(1, $this->sent);
        $this->assertSame('submitted_unverified', $result['accounts'][self::TIKTOK]['status']);
        $this->assertSame($gita, $result['accounts'][self::GITA]['status']);
        $this->assertSame('verified', $result['accounts'][self::AGNI]['status']);
        $body = $this->sent[0];
        $this->assertSame(['save_mode', 'category_version', 'skus'], array_keys($body));
        $this->assertCount(2, $body['skus']);
        [$sibling, $blue] = $body['skus'];
        $this->assertSame('901', $sibling['id']);
        $this->assertSame('12345', $sibling['price']['sale_price']);
        $this->assertSame(23, $sibling['inventory'][0]['quantity']);
        $this->assertSame('BLUE', $blue['seller_sku']);
        $this->assertSame($action === 'edit' ? '902' : null, $blue['id'] ?? null);
        $this->assertSame(['amount' => '456', 'currency' => 'IDR'], $blue['price']);
        $this->assertSame(7, $blue['inventory'][0]['quantity']);
        if ($image) {
            $this->assertSame('blue-image', $blue['sales_attributes'][0]['sku_img']['uri']);
        }
        $this->review['skus'] = [$sibling, ['id' => '902'] + $blue];
        $this->review['audit']['status'] = 'AUDITING';
        $this->requests = [];
        $this->assertSame('under_review', $this->step()['accounts'][self::TIKTOK]['status']);
        $this->assertDatabaseMissing('marketplace_listings', ['account_key' => self::TIKTOK, 'seller_sku' => 'BLUE', 'is_active' => true]);
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $this->id]);
        $this->review['audit']['status'] = 'APPROVED';
        $this->live = $this->review;
        $result = $this->step();
        $this->assertSame('verified', $result['accounts'][self::TIKTOK]['status']);
        $this->assertSame('902', $result['accounts'][self::TIKTOK]['variant_id']);
        $this->assertDatabaseHas('marketplace_listings', ['stock_master_id' => $this->stock, 'account_key' => self::TIKTOK,
            'remote_product_id' => '90', 'remote_variant_id' => '902', 'seller_sku' => 'BLUE', 'is_active' => true]);
        $this->assertDatabaseCount('marketplace_listings', 2);
        $this->assertDatabaseMissing('mobile_variant_guards', ['run_id' => $this->id]);
        $this->assertSame($result, $this->step());
        $this->assertSame(['GET'], array_values(array_unique(array_column($this->requests, 0))));
    }

    public function test_queue_worker_verifies_after_timeout_and_review_with_no_duplicate_write(): void
    {
        $this->handoff('edit', enqueue: true);
        $this->mock(\App\Services\MarketplaceTokenRefreshService::class)
            ->shouldReceive('refreshDueTokens')->andReturn(['items' => array_map(
                fn ($key) => ['account_key' => $key, 'status' => 'ok'], MobileVariantRunService::ACCOUNT_KEYS)]);
        $worker = app(\App\Services\MobileVariantAutoAdvanceService::class);
        $this->timeout = true;
        $worker->processQueue();
        $this->assertCount(1, $this->sent);
        $this->assertDatabaseHas('mobile_variant_runs', ['id' => $this->id, 'status' => 'submitted_unverified']);
        $this->review['skus'] = $this->sent[0]['skus'];
        $this->review['audit']['status'] = 'AUDITING';
        $this->requests = [];
        $worker->processQueue();
        $this->assertDatabaseHas('mobile_variant_runs', ['id' => $this->id, 'status' => 'under_review']);
        $this->review['audit']['status'] = 'APPROVED';
        $this->live = $this->review;
        $worker->processQueue();
        $this->assertDatabaseHas('mobile_variant_runs', ['id' => $this->id, 'status' => 'completed']);
        $this->assertSame(0, $worker->processQueue()['checked']);
        $this->assertSame(['GET'], array_values(array_unique(array_column($this->requests, 0))));
        $this->assertCount(1, $this->sent);
    }

    public function test_queue_does_not_report_all_done_when_a_marketplace_was_skipped(): void
    {
        $this->handoff('skip', enqueue: true);
        $this->assertSame('partial', $this->step()['status']);
    }

    public function test_missing_parent_skips_and_releases_guard(): void
    {
        $this->handoff('skip');
        $result = $this->step();
        $this->assertSame('skipped', $result['accounts'][self::TIKTOK]['status'] ?? null);
        $this->assertDatabaseMissing('mobile_variant_guards', ['run_id' => $this->id]);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    public static function ambiguousPackages(): array
    {
        return [['sku_weight'], ['sku_dimensions'], ['both']];
    }

    public function test_zero_tiktok_package_prompts_for_actual_size_before_upload(): void
    {
        $zero = ['length' => '0', 'width' => '0', 'height' => '0', 'unit' => 'CENTIMETER'];
        $this->live['package_dimensions'] = $zero;
        $this->live['skus'][0]['sku_dimensions'] = $zero;
        $this->handoff(image: true);
        $blocked = $this->step();
        $this->assertSame(['sku_dimensions'], $blocked['required_fields']);
        $this->assertSame(0, $this->uploads);
        $this->assertSame([], $this->sent);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        $size = ['length' => '18', 'width' => '14', 'height' => '4', 'unit' => 'CENTIMETER'];
        $this->assertSame('tiktok_preparing', app(MobileVariantRunService::class)
            ->correct($this->id, ['sku_dimensions' => $size])['phase']);
        $this->assertSame('tiktok_planning', $this->step()['phase']);
        $this->assertSame('tiktok_mutating', $this->step()['phase']);
        $this->step();
        $this->assertEquals($size, $this->sent[0]['package_dimensions']);
        $this->assertEquals($size, $this->sent[0]['skus'][0]['sku_dimensions']);
        $this->assertEquals($size, $this->sent[0]['skus'][1]['sku_dimensions']);
    }

    public function test_edit_with_zero_tiktok_package_blocks_before_upload(): void
    {
        $this->live['package_dimensions'] = ['length' => '0', 'width' => '0', 'height' => '0', 'unit' => 'CENTIMETER'];
        $this->handoff('edit', image: true);
        $result = $this->step();
        $this->assertSame('blocked', $result['accounts'][self::TIKTOK]['status']);
        $this->assertSame(0, $this->uploads);
        $this->assertSame([], $this->sent);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    #[DataProvider('ambiguousPackages')]
    public function test_new_sku_requires_only_ambiguous_package_fields_before_upload(string $different): void
    {
        $this->live['skus'][] = $this->sku('906', 'GREEN', 'Green');
        $weight = ['value' => '1000', 'unit' => 'GRAM'];
        $dimensions = ['length' => '10', 'width' => '12', 'height' => '5', 'unit' => 'CENTIMETER'];
        $explicit = [];
        if ($different !== 'sku_dimensions') {
            $this->live['skus'][1]['sku_weight'] = $weight;
            $explicit['sku_weight'] = ['value' => '125', 'unit' => 'GRAM'];
        }
        if ($different !== 'sku_weight') {
            $this->live['skus'][1]['sku_dimensions'] = $dimensions;
            $explicit['sku_dimensions'] = ['length' => '20', 'width' => '7', 'height' => '5', 'unit' => 'CENTIMETER'];
        }
        $this->handoff(image: true);
        $blocked = $this->step();
        $this->assertSame(array_keys($explicit), $blocked['required_fields']);
        $this->assertSame('blocked', $blocked['phase']);
        $this->assertSame(0, $this->uploads);
        $this->assertSame([], $this->sent);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        $service = app(MobileVariantRunService::class);
        $this->requests = [];
        $this->assertSame($blocked, $service->source('10'));
        $this->assertSame([], $this->requests);
        $invalid = $explicit;
        $invalid[array_key_first($explicit)]['unit'] = 'unknown';
        try {
            $service->correct($this->id, $invalid);
            $this->fail('Accepted an invalid measurement unit');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame($blocked, $service->show($this->id));
        }
        $this->assertSame('tiktok_preparing', $service->correct($this->id, $explicit)['phase']);
        $this->assertSame('tiktok_planning', $this->step()['phase']);
        $this->assertSame('tiktok_mutating', $this->step()['phase']);
        $result = $this->step();
        $this->assertSame('verified', $result['accounts'][self::AGNI]['status']);
        $this->assertSame('verified', $result['accounts'][self::GITA]['status']);
        $this->assertSame(1, $this->uploads);
        $this->assertCount(1, $this->sent);
        [$red, $green, $blue] = $this->sent[0]['skus'];
        $this->assertEquals($this->live['package_weight'], $red['sku_weight']);
        $this->assertEquals($this->live['skus'][1]['sku_weight'] ?? $red['sku_weight'], $green['sku_weight']);
        $this->assertEquals($explicit['sku_weight'] ?? $red['sku_weight'], $blue['sku_weight']);
        $this->assertEquals($explicit['sku_dimensions'] ?? $red['sku_dimensions'], $blue['sku_dimensions']);
        $this->assertSame('BLUE', $blue['seller_sku']);
    }

    public function test_add_blocks_unproven_presale_before_media_or_sku_write(): void
    {
        $this->live['skus'][0]['pre_sale'] = ['type' => 'PRE_ORDER', 'handling_duration' => 9];
        $this->live['skus'][] = $this->sku('906', 'GREEN', 'Green');
        $this->handoff(image: true);
        $result = $this->step();
        $this->assertSame('blocked', $result['accounts'][self::TIKTOK]['status'] ?? null);
        $this->assertStringContainsString('prapesan', $result['accounts'][self::TIKTOK]['reason']);
        $this->assertSame('verified', $result['accounts'][self::GITA]['status']);
        $this->assertSame([], $result['required_fields']);
        $this->assertSame(0, $this->uploads);
        $this->assertSame([], $this->sent);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    public function test_unsent_older_plan_rechecks_ambiguous_measurements_before_partial_edit(): void
    {
        $this->live['skus'][] = $this->sku('906', 'GREEN', 'Green') + ['sku_weight' => ['value' => '1000', 'unit' => 'GRAM']];
        $this->handoff();
        $state = $this->state();
        $identity = $state['plan']['accounts'][self::TIKTOK];
        // An older worker copied its first sibling's weight without an explicit operator measurement.
        $plan = app(MobileVariantTiktokGateway::class)->prepare(
            $state['input'] + ['stock' => 7, 'sku_weight' => $this->live['package_weight']], $identity);
        unset($plan['addition_contract']);
        $state['tiktok_plan'] = $plan + ['verified_source' => ['shop_id' => '11', 'variant_id' => '102'],
            'variation_values' => $state['input']['variation_values'], 'stock' => 7];
        $state['tiktok_fingerprint'] = hash('sha256', json_encode($state['tiktok_plan'], JSON_THROW_ON_ERROR));
        DB::table('mobile_variant_runs')->where('id', $this->id)->update(['phase' => 'tiktok_mutating', 'state' => json_encode($state)]);
        $this->step();
        $this->assertSame([], $this->sent);
        $this->assertSame(['sku_weight'], $this->step()['required_fields']);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    public function test_unresolved_gita_upload_retains_guard_after_tiktok_skips(): void
    {
        $this->handoff('skip', 'submitted_unverified');
        $result = $this->step();
        $this->assertSame('skipped', $result['accounts'][self::TIKTOK]['status'] ?? null);
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $this->id]);
    }

    public function test_image_timeout_is_never_replayed(): void
    {
        $this->handoff(image: true);
        $this->uploadTimeout = true;
        $this->step();
        $result = $this->step();
        $this->assertSame(1, $this->uploads);
        $this->assertSame('submitted_unverified', $result['accounts'][self::TIKTOK]['status']);
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $this->id]);
        $this->assertDatabaseHas('mobile_variant_attempts', ['run_id' => $this->id,
            'mutation_kind' => 'upload_image', 'outcome' => 'submitted_unverified']);
        $this->assertSame([], $this->sent);
    }

    public function test_upload_shop_changed_after_snapshot_blocks_without_marker(): void
    {
        $this->handoff(image: true);
        DB::table('tiktok_shops')->insert(['shop_id' => '34', 'cipher' => 'other']);
        DB::listen(function ($query) {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'mobile_variant_assets')) {
                DB::table('tiktok_tokens')->update(['shop_id' => '34']);
            }
        });
        $result = $this->step();
        $this->assertSame('blocked', $result['accounts'][self::TIKTOK]['status']);
        $this->assertArrayNotHasKey('tiktok_image_attempted_at', $this->state());
        $this->assertSame(0, $this->uploads);
        $this->assertDatabaseMissing('mobile_variant_guards', ['run_id' => $this->id]);
    }

    public static function uploadErrors(): array
    {
        return [
            'explicit rejection' => [['code' => 12345, 'data' => []], 'blocked'],
            'contradictory acceptance' => [['code' => 12345, 'data' => ['uri' => 'maybe-uploaded']], 'submitted_unverified'],
            'malformed error code' => [['code' => true, 'data' => []], 'submitted_unverified'],
            'noncanonical code' => [['code' => ' +12345', 'data' => []], 'submitted_unverified'],
        ];
    }

    #[DataProvider('uploadErrors')]
    public function test_upload_error_preserves_delivery_evidence(array $error, string $expected): void
    {
        $this->handoff(image: true);
        $this->uploadError = $error;
        $result = $this->step();
        $this->assertSame($expected, $result['accounts'][self::TIKTOK]['status']);
        $this->assertSame($result, $this->step());
        $this->assertSame(1, $this->uploads);
        $this->assertSame($expected === 'submitted_unverified', DB::table('mobile_variant_guards')->where('run_id', $this->id)->exists());
    }

    public function test_unrelated_rejection_after_timeout_requires_get_only_reconciliation(): void
    {
        $this->handoff();
        $this->timeout = true;
        $this->step();
        $this->step();
        $this->assertCount(1, $this->sent);
        $this->requests = [];
        $this->review['audit']['status'] = 'REJECTED';
        $result = $this->step();
        $this->assertSame('submitted_unverified', $result['accounts'][self::TIKTOK]['status']);
        $this->assertDatabaseHas('mobile_variant_attempts', ['run_id' => $this->id, 'outcome' => 'submitted_unverified']);
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $this->id]);
        $this->review['skus'] = $this->sent[0]['skus'];
        $this->review['skus'][1]['id'] = '902';
        $result = $this->step();
        $this->assertSame('blocked', $result['accounts'][self::TIKTOK]['status']);
        $this->assertDatabaseHas('mobile_variant_attempts', ['run_id' => $this->id, 'outcome' => 'rejected']);
        $this->assertDatabaseMissing('mobile_variant_guards', ['run_id' => $this->id]);
        $this->assertSame(['GET'], array_values(array_unique(array_column($this->requests, 0))));
    }

    public function test_definitive_rejection_can_dispatch_a_new_attempt_sequence_after_replanning(): void
    {
        $this->handoff();
        $this->assertSame('tiktok_mutating', $this->step()['phase']);
        DB::table('mobile_variant_attempts')->insert(['id' => (string) Str::uuid(), 'run_id' => $this->id,
            'account_key' => self::TIKTOK, 'mutation_kind' => 'partial_edit', 'sequence' => 1,
            'attempted_at' => now(), 'outcome' => 'rejected', 'result' => json_encode(['reason' => 'definitive rejection'])]);
        $state = $this->state();
        $state['tiktok_edit_sequence'] = 2;
        DB::table('mobile_variant_runs')->where('id', $this->id)->update(['state' => json_encode($state)]);

        $this->step();

        $this->assertCount(1, $this->sent);
        $this->assertDatabaseHas('mobile_variant_attempts', ['run_id' => $this->id,
            'account_key' => self::TIKTOK, 'mutation_kind' => 'partial_edit', 'sequence' => 2]);
    }

    public static function laterAuditRejections(): array
    {
        return [['REJECTED'], ['FAILED']];
    }

    #[DataProvider('laterAuditRejections')]
    public function test_verified_attempt_recovers_a_later_rejection_for_the_same_variant(string $audit): void
    {
        $this->handoff();
        $this->step();
        $this->step();
        $this->assertCount(1, $this->sent);
        $this->review['skus'] = $this->sent[0]['skus'];
        $this->review['skus'][1]['id'] = '902';
        $this->live = $this->review;

        // Persist the first proof at the attempt boundary, before the worker can link the listing.
        $plan = $this->state()['tiktok_plan'];
        $attempt = app(MobileVariantAttemptService::class)->reconcile($this->id, self::TIKTOK, 'partial_edit', 1,
            fn () => app(MobileVariantTiktokGateway::class)->verify($plan));
        $this->assertSame('verified', $attempt['outcome']);
        $this->assertSame('902', $attempt['result']['variant_id']);

        $this->requests = [];
        $this->review['audit']['status'] = $audit;
        $this->review['skus'][1]['id'] = '903';
        $this->assertSame('submitted_unverified', $this->step()['accounts'][self::TIKTOK]['status']);
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $this->id]);

        $this->review['skus'][1]['id'] = '902';
        $settled = $this->step();
        $this->assertSame('partial', $settled['status']);
        $this->assertSame('blocked', $settled['accounts'][self::TIKTOK]['status']);
        $this->assertSame('marketplace_rejected', $settled['accounts'][self::TIKTOK]['reason_code']);
        $this->assertDatabaseHas('mobile_variant_attempts', ['run_id' => $this->id, 'mutation_kind' => 'partial_edit', 'outcome' => 'rejected']);
        $this->assertSame('verified', $settled['accounts'][self::GITA]['status']);
        $this->assertSame('verified', $settled['accounts'][self::AGNI]['status']);
        $this->assertDatabaseMissing('mobile_variant_guards', ['run_id' => $this->id]);
        $this->assertDatabaseMissing('marketplace_listings', ['account_key' => self::TIKTOK]);
        $this->assertSame($settled, $this->step());
        $this->assertCount(1, $this->sent);
        $this->assertSame(['GET'], array_values(array_unique(array_column($this->requests, 0))));
    }

    public static function drifts(): array
    {
        return [['source'], ['target'], ['stock'], ['source_link']];
    }

    #[DataProvider('drifts')]
    public function test_changed_preflight_blocks_before_attempt(string $drift): void
    {
        $this->handoff();
        $this->step();
        match ($drift) {
            'source' => $this->sourceSku = 'REASSIGNED',
            'target' => $this->live['skus'][0]['inventory'][0]['quantity']++,
            'stock' => DB::table('stock_master')->where('id', $this->stock)->update(['stock_qty' => 8]),
            'source_link' => DB::table('marketplace_listings')->where('account_key', self::AGNI)->update(['is_active' => false]),
        };
        $result = $this->step();
        $this->assertSame('blocked', $result['accounts'][self::TIKTOK]['status'] ?? null);
        $this->assertSame('verified', $result['accounts'][self::GITA]['status']);
        $this->assertSame([], $this->sent);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        $this->assertDatabaseMissing('mobile_variant_guards', ['run_id' => $this->id]);
    }
}
