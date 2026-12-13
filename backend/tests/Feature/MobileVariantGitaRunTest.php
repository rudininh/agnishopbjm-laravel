<?php

namespace Tests\Feature;

use App\Services\MobileVariantRunService;
use App\Services\MarketplaceStockMirrorTransport;
use Illuminate\Http\Client\Request;
use App\Services\MobileVariantImages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use App\Services\MobileVariantShopeeGateway;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MobileVariantGitaRunTest extends TestCase
{
    public static function malformedReadbacks(): array
    {
        return [
            'product identity' => [null, ['item_list' => [['item_id' => 999, 'item_name' => 'Catalog', 'item_sku' => '']]]],
            'product identity with absent name and SKU' => [null, ['item_list' => [['item_id' => 999]]]],
            'item row type' => [null, ['item_list' => [false]]],
            'item list type' => [null, ['item_list' => 'invalid']],
            'null SKU with absent item ID' => [null, ['item_list' => [['item_sku' => null]]]],
            'model list type with absent tiers' => [['model' => 'invalid']],
            'null standard tier list with absent models' => [['standardise_tier_variation' => null]],
            'malformed legacy row with incomplete standard tiers' => [[
                'standardise_tier_variation' => [['variation_name' => 'Color']], 'tier_variation' => [false],
            ]],
            'blank tier label with absent options' => [['tier_variation' => [['name' => '  ']], 'model' => []]],
            'option row after incomplete tier' => [['tier_variation' => [[], ['name' => 'Color', 'option_list' => [false]]]]],
            'option label type after absent option label' => [['tier_variation' => [['name' => 'Color', 'option_list' => [[], ['option' => 4]]]]]],
            'model row type' => [['tier_variation' => [['name' => 'Size', 'option_list' => []]], 'model' => [false]]],
            'invalid model ID after incomplete model' => [['model' => [[], ['model_id' => 0]]]],
            'invalid model index with absent SKU' => [['model' => [['tier_index' => [-1]]]]],
            'invalid model index in incomplete tier' => [['tier_variation' => [['option_list' => []]], 'model' => [['tier_index' => [1]]]]],
            'model list type' => [['tier_variation' => [], 'model' => 'invalid']],
            'blank tier label' => [['tier_variation' => [['name' => '  ', 'option_list' => []]], 'model' => []]],
            'blank option label' => [['tier_variation' => [['name' => 'Color', 'option_list' => [['option' => '  ']]]], 'model' => []]],
        ];
    }

    #[DataProvider('malformedReadbacks')]
    public function test_incomplete_full_reads_retry_until_a_definitive_contract_failure(?array $malformed, ?array $baseResponse = null): void
    {
        [$runner, $id] = $this->fullReadRun();
        [$agni, $gita] = MobileVariantRunService::ACCOUNT_KEYS;
        $base = ['item_id' => 400, 'item_name' => 'Catalog', 'item_sku' => '', 'has_model' => true];
        $payloads = [[], ['item_list' => [['item_id' => 400]]], ['item_list' => [$base]],
            ['tier_variation' => []], ['item_list' => [$base]], ['tier_variation' => [['option_list' => []]], 'model' => []],
            ['item_list' => [$base]], ['tier_variation' => [['name' => 'Color', 'option_list' => [[]]]], 'model' => []]];
        $payloads[] = $baseResponse ?? ['item_list' => [$base]];
        if ($malformed !== null) {
            $payloads[] = $malformed;
        }
        $paths = [];
        Http::fake(['https://gita.invalid/*' => function (Request $request) use (&$payloads, &$paths) {
            $this->assertSame('GET', $request->method());
            $paths[] = basename(parse_url($request->url(), PHP_URL_PATH));
            return Http::response(['error' => '', 'response' => array_shift($payloads)]);
        }]);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame('gita_mutating', $runner->step($id)['phase']);
            $this->assertDatabaseCount('marketplace_listings', 0);
        }
        $result = $runner->step($id);
        $this->assertSame('tiktok_preparing', $result['phase']);
        $this->assertSame($malformed === null ? 9 : 10, count($paths));
        $this->assertSame([], $payloads);
        $this->assertSame('blocked', $result['accounts'][$gita]['status']);
        $this->assertSame('verified', $result['accounts'][$agni]['status']);
        $this->assertDatabaseCount('marketplace_listings', 0);
    }

    public function test_missing_legacy_tiers_with_empty_standard_tiers_retries_with_get_only(): void
    {
        [$runner, $id] = $this->fullReadRun();
        $base = ['item_id' => 400, 'item_name' => 'Catalog', 'item_sku' => '', 'has_model' => true];
        $models = [['model_id' => 402, 'model_sku' => 'NEW', 'tier_index' => [0]]];
        Http::fakeSequence('https://gita.invalid/*')
            ->push(['error' => '', 'response' => ['item_list' => [$base]]])
            ->push(['error' => '', 'response' => ['standardise_tier_variation' => [], 'model' => $models]])
            ->push(['error' => '', 'response' => ['item_list' => [$base]]])
            ->push(['error' => '', 'response' => ['tier_variation' => [], 'model' => $models]]);

        $waiting = $runner->step($id);
        $this->assertSame('gita_mutating', $waiting['phase']);
        $this->assertSame('submitted_unverified', $waiting['status']);
        $this->assertSame('submitted_unverified', $waiting['accounts'][MobileVariantRunService::ACCOUNT_KEYS[1]]['status'] ?? null);
        $result = $runner->step($id);
        $this->assertSame('tiktok_preparing', $result['phase']);
        [$agni, $gita] = MobileVariantRunService::ACCOUNT_KEYS;
        $this->assertSame('verified', $result['accounts'][$agni]['status']);
        $this->assertSame('blocked', $result['accounts'][$gita]['status']);
        $this->assertSame(['GET get_item_base_info', 'GET get_model_list', 'GET get_item_base_info', 'GET get_model_list'],
            Http::recorded()->map(fn ($pair) => $pair[0]->method().' '.basename(parse_url($pair[0]->url(), PHP_URL_PATH)))->all());
        $this->assertDatabaseCount('marketplace_listings', 0);
    }

    public function test_short_catalog_during_final_gita_readback_keeps_guard_and_retries_with_get_only(): void
    {
        [$runner, $id] = $this->fullReadRun(['source_product_id' => '100', 'source_shop_id' => '11', 'price' => 50,
            'stock' => 4, 'image_id' => null, 'image_tier' => null, 'metadata' => [],
            'variation_values' => [['name' => 'Color', 'value' => 'Blue']]]);
        [$agni, $gita] = MobileVariantRunService::ACCOUNT_KEYS;
        Schema::create('stock_master', function (Blueprint $table) {
            $table->id();
            $table->integer('stock_qty');
        });
        $stock = DB::table('stock_master')->insertGetId(['stock_qty' => 4]);
        DB::table('mobile_variant_runs')->where('id', $id)->update(['stock_master_id' => $stock]);
        DB::table('marketplace_listings')->insert(['stock_master_id' => $stock, 'account_key' => $gita,
            'remote_product_id' => '400', 'remote_variant_id' => '402', 'seller_sku' => 'OLD', 'channel' => 'shopee',
            'remote_identity_hash' => hash('sha256', '["shopee","400","402"]'), 'is_active' => DB::raw('TRUE')]);
        $short = true;
        Http::fake(function (Request $request) use (&$short) {
            $this->assertSame('GET', $request->method());
            $target = $request['shop_id'] === '12';
            $kind = basename(parse_url($request->url(), PHP_URL_PATH));
            return Http::response(['error' => '', 'response' => match ($kind) {
                'get_item_base_info' => ['item_list' => [['item_id' => $target ? 400 : 100, 'item_name' => 'Catalog',
                    'item_sku' => 'PARENT', 'has_model' => $target]]],
                'get_model_list' => ['tier_variation' => [['name' => 'Color', 'option_list' => [['option' => 'Blue']]]],
                    'model' => [['model_id' => 402, 'tier_index' => [0], 'model_sku' => 'NEW',
                        'price_info' => [['original_price' => 50]], 'stock_info_v2' => ['seller_stock' => [['stock' => 4]]]]]],
                'get_item_list' => $request['item_status'] === 'NORMAL'
                    ? ['total_count' => 1, 'item' => $short ? [] : [['item_id' => 400]], 'has_next_page' => false]
                    : ['total_count' => 0, 'has_next_page' => false],
            }]);
        });

        $waiting = $runner->step($id);
        $this->assertSame('gita_mutating', $waiting['phase']);
        $this->assertSame('submitted_unverified', $waiting['accounts'][$gita]['status']);
        $this->assertDatabaseHas('mobile_variant_guards', ['run_id' => $id]);
        $this->assertDatabaseHas('marketplace_listings', ['account_key' => $gita, 'seller_sku' => 'OLD']);
        $short = false;
        $result = $runner->step($id);
        $this->assertSame('tiktok_preparing', $result['phase']);
        $this->assertSame('verified', $result['accounts'][$agni]['status']);
        $this->assertSame('verified', $result['accounts'][$gita]['status']);
        $this->assertDatabaseHas('marketplace_listings', ['account_key' => $gita, 'seller_sku' => 'NEW']);
    }

    private function fullReadRun(array $planFields = []): array
    {
        $this->artisan('migrate')->assertExitCode(0);
        Http::preventStrayRequests();
        $runner = app(MobileVariantRunService::class);
        $draft = ['request_key' => (string) Str::uuid(), 'operation' => 'add', 'source_product_id' => '100',
            'seller_sku' => 'NEW', 'prices' => ['agni' => 50], 'initial_stock' => 4,
            'variation_values' => [['name' => 'Color', 'value' => 'Blue']]];
        $id = $runner->start($draft)['run_id'];
        [$agni, $gita] = MobileVariantRunService::ACCOUNT_KEYS;
        $plan = $planFields + ['account_key' => $gita, 'shop_id' => '12', 'variant_id' => '402', 'product_id' => '400', 'seller_sku' => 'NEW'];
        $state = ['plan' => ['accounts' => [$agni => ['status' => 'verified'], $gita => ['action' => 'edit']]],
            'gita_plan' => $plan, 'gita_kinds' => [], 'gita_cursor' => 0,
            'gita_fingerprint' => hash('sha256', json_encode($plan))];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'gita_mutating', 'state' => json_encode($state)]);
        $transport = $this->getMockBuilder(MarketplaceStockMirrorTransport::class)
            ->disableOriginalConstructor()->onlyMethods(['context'])->getMock();
        $transport->method('context')->willReturnCallback(fn ($account) => ['shop_id' => $account === $gita ? '12' : '11', 'token' => 'fake', 'config' => [
            'host' => 'https://gita.invalid', 'partner_key' => 'fake', 'partner_id' => 1,
        ]]);
        $this->app->instance(MarketplaceStockMirrorTransport::class, $transport);

        return [$runner, $id];
    }

    public static function cases(): array
    {
        return [['skip'], ['blocked'], ['add'], ['edit'], ['upload_timeout'], ['upload_interrupted'], ['upload_token']];
    }

    public static function reassignments(): array
    {
        return [['shopee-agnishopbjm'], ['shopee-gitacollectionbjm']];
    }

    #[DataProvider('reassignments')]
    public function test_dispatch_checks_current_source_and_target_owners(string $moved): void
    {
        Http::preventStrayRequests();
        $this->artisan('migrate')->assertExitCode(0);
        [$agni, $gita] = MobileVariantRunService::ACCOUNT_KEYS;
        $runner = app(MobileVariantRunService::class);
        $draft = ['request_key' => (string) Str::uuid(), 'operation' => 'edit', 'source_product_id' => '100',
            'source_variant_id' => '202', 'seller_sku' => 'NEW', 'prices' => ['agni' => 50],
            'variation_values' => [['name' => 'Color', 'value' => 'Blue']]];
        $id = $runner->start($draft)['run_id'];
        $pin = ['shop_id' => '11', 'product_id' => '100', 'variant_id' => '202'];
        $source = $pin + ['status' => 'verified'];
        $target = ['shop_id' => '12', 'product_id' => '400', 'variant_id' => '402', 'action' => 'edit'];
        foreach ([$agni => $source, $gita => $target] as $key => $row) {
            DB::table('marketplace_listings')->insert(['account_key' => $key, 'stock_master_id' => 1,
                'channel' => 'shopee', 'remote_product_id' => $row['product_id'], 'remote_variant_id' => $row['variant_id'],
                'remote_identity_hash' => hash('sha256', $key), 'seller_sku' => 'NEW', 'is_active' => true]);
        }
        $plan = $target + ['mutations' => ['update_price' => []], 'stock' => 4];
        $state = ['input' => $draft, 'source_pin' => $pin, 'source_fingerprint' => hash('sha256', json_encode($pin)),
            'plan' => ['source' => $source, 'accounts' => [$agni => $source, $gita => $target]],
            'gita_plan' => $plan, 'gita_fingerprint' => hash('sha256', json_encode($plan)), 'gita_kinds' => ['update_price'], 'gita_cursor' => 0];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'gita_mutating',
            'status' => 'running', 'stock_master_id' => 1, 'state' => json_encode($state)]);
        DB::table('marketplace_listings')->where('account_key', $moved)->update(['stock_master_id' => 2]);
        $gateway = $this->mock(MobileVariantShopeeGateway::class);
        Http::fake(['fake.invalid/*' => Http::response()]);
        $gateway->shouldReceive('prepareSubmission')->andReturn(fn () => Http::post('https://fake.invalid/update_price'));
        $gateway->shouldReceive('verifyMutation')->andReturn(['verified' => true]);
        $result = $runner->step($id);
        Http::assertNothingSent();
        $this->assertSame('tiktok_preparing', $result['phase']);
        $this->assertSame('blocked', $result['accounts'][$gita]['status']);
        $this->assertSame('verified', $result['accounts'][$agni]['status']);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    #[DataProvider('cases')]
    public function test_continues_from_verified_agni(string $action): void
    {
        Http::preventStrayRequests();
        $this->artisan('migrate')->assertExitCode(0);
        Schema::create('stock_master', function (Blueprint $table) {
            $table->id();
            $table->integer('stock_qty');
        });
        $stock = DB::table('stock_master')->insertGetId(['stock_qty' => 7]);
        [$agni, $gita] = MobileVariantRunService::ACCOUNT_KEYS;
        $variant = $action === 'edit' ? '402' : null;
        $imageCase = in_array($action, ['upload_timeout', 'upload_interrupted', 'upload_token'], true);
        $product = $action === 'skip' ? null : '400';
        $values = [['name' => 'Color', 'value' => 'Blue']];
        $draft = ['request_key' => (string) Str::uuid(), 'operation' => 'edit', 'source_product_id' => '100',
            'source_variant_id' => '202', 'seller_sku' => 'NEW', 'prices' => ['agni' => 50, 'gita' => 80],
            'variation_values' => $values];
        $runner = app(MobileVariantRunService::class);
        if ($action === 'add' || $imageCase) {
            Storage::fake('local');
            $image = UploadedFile::fake()->image('gita.png', 300, 300);
            $bytes = file_get_contents($image->getRealPath());
            $draft['images']['gita'] = app(MobileVariantImages::class)->store($image, $draft['request_key'])['asset_id'];
        }
        $id = $runner->start($draft)['run_id'];
        $source = ['account_key' => $agni, 'shop_id' => '11', 'product_id' => '100', 'variant_id' => '202',
            'action' => 'edit', 'status' => 'verified', 'seller_sku' => 'NEW'];
        $target = ['account_key' => $gita, 'shop_id' => '12', 'product_id' => $product, 'variant_id' => $variant,
            'action' => ($action === 'blocked' || $imageCase) ? 'add' : $action, 'reason' => null];
        $pin = array_diff_key($source, ['status' => null, 'seller_sku' => null]) + ['variant' => ['seller_sku' => 'OLD']];
        foreach ([$source, ...($variant ? [$target] : [])] as $row) {
            DB::table('marketplace_listings')->insert(['account_key' => $row['account_key'], 'stock_master_id' => $stock,
                'channel' => 'shopee', 'remote_product_id' => $row['product_id'], 'remote_variant_id' => $row['variant_id'],
                'remote_identity_hash' => hash('sha256', $row['account_key']), 'seller_sku' => 'NEW', 'is_active' => true]);
        }
        $state = ['input' => $draft, 'source_pin' => $pin, 'source_fingerprint' => hash('sha256', json_encode($pin)),
            'plan' => ['source' => $source, 'source_variant' => $pin['variant'], 'accounts' => [$agni => $source, $gita => $target]]];
        if ($action === 'upload_interrupted') {
            $state['gita_image_attempted_at'] = now()->toISOString();
        }
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'gita_preparing', 'stock_master_id' => $stock,
            'state' => json_encode($state)]);
        $gateway = $this->createMock(MobileVariantShopeeGateway::class);
        $this->app->instance(MobileVariantShopeeGateway::class, $gateway);
        $gateway->method('snapshot')->willReturn(['shop_id' => '12', 'product_id' => $action === 'blocked' ? '401' : $product,
            'sku_owners' => [], 'variants' => $variant ? [['id' => $variant, 'seller_sku' => 'OLD', 'variation_values' => $values]] : []]);
        if ($action === 'upload_token') {
            $gateway->expects($this->once())->method('prepareUpload')->willThrowException(new \App\Services\MarketplaceTokenExpired());
        } elseif ($imageCase) {
            $gateway->expects($action === 'upload_timeout' ? $this->once() : $this->never())->method('prepareUpload')
                ->willReturn(fn () => throw new \Illuminate\Http\Client\ConnectionException('Timed out'));
        }
        if (in_array($action, ['edit', 'add'], true)) {
            if ($action === 'add') {
                $gateway->expects($this->once())->method('prepareUpload')
                    ->with($gita, ['bytes' => $bytes, 'shop_id' => '12'])->willReturn(fn () => 'gita-image');
            }
            $kind = $variant ? 'update_price' : 'add_model';
            $gateway->expects($this->once())->method('prepare')->willReturnCallback(function ($account, $draft, $identity) use ($gita, $kind, $action) {
                $this->assertSame($gita, $account);
                $this->assertSame(7, $draft['stock']);
                $this->assertSame(80, $draft['prices']['gita']);
                $this->assertSame($action === 'add' ? 'gita-image' : null, $draft['image_id']);
                unset($identity['action']);
                return $identity + ['stock' => 7, 'seller_sku' => 'NEW', 'mutations' => [$kind => []]];
            });
            $gateway->expects($this->once())->method('prepareSubmission')->willReturn(fn () => ['accepted' => true]);
            $gateway->method('verifyMutation')->willReturnOnConsecutiveCalls(['verified' => false],
                ['verified' => true, 'variant_id' => '402']);
            $gateway->expects($this->exactly(2))->method('verify')->willReturnOnConsecutiveCalls(['verified' => false], ['verified' => true, 'variant_id' => '402',
                'product_id' => '400', 'seller_sku' => 'NEW']);
        }
        $sawUnknown = false;
        for ($i = 0; $i < 8; $i++) {
            $result = $runner->step($id);
            if (($result['accounts'][$gita]['status'] ?? null) === 'submitted_unverified') {
                $sawUnknown = true;
            }
            if ($action === 'add' && $result['phase'] !== 'tiktok_preparing') {
                $this->assertDatabaseMissing('marketplace_listings', ['account_key' => $gita]);
            }
            if ($result['phase'] === 'tiktok_preparing') {
                break;
            }
        }
        $this->assertSame('tiktok_preparing', $result['phase']);
        $this->assertSame(match ($action) {'skip' => 'skipped', 'blocked', 'upload_token' => 'blocked', 'upload_timeout', 'upload_interrupted' => 'submitted_unverified', default => 'verified'}, $result['accounts'][$gita]['status']);
        $this->assertSame(isset($kind) || ($imageCase && $action !== 'upload_token'), $sawUnknown);
        if ($imageCase) {
            $this->assertSame($result, $runner->show($id));
        }
        $this->assertSame($source, $result['accounts'][$agni]);
        $imageAttempt = match ($action) {
            'add' => 'verified', 'upload_timeout' => 'submitted_unverified', default => null,
        };
        if ($imageAttempt !== null) {
            $this->assertDatabaseHas('mobile_variant_attempts', ['run_id' => $id, 'account_key' => $gita,
                'mutation_kind' => 'upload_image', 'sequence' => 1, 'outcome' => $imageAttempt]);
        }
        $this->assertDatabaseCount('mobile_variant_attempts', (int) isset($kind) + (int) isset($imageAttempt));
        $this->assertDatabaseCount('marketplace_listings', isset($kind) ? 2 : 1);
    }
}
