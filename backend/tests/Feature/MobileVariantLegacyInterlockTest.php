<?php

namespace Tests\Feature;

use App\Services\MobileVariantRunService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MobileVariantLegacyInterlockTest extends TestCase
{
    use RefreshDatabase;

    private function mobileRun(string $product = '10'): string
    {
        return app(MobileVariantRunService::class)->start([
            'request_key' => (string) Str::uuid(), 'source_product_id' => $product, 'operation' => 'add',
            'variation_values' => [['name' => 'Color', 'value' => 'Blue']], 'seller_sku' => 'BLUE',
            'prices' => ['agni' => 1000], 'initial_stock' => 0,
        ])['run_id'];
    }

    public static function tiktokRoutes(): array
    {
        return [['tiktok-variants'], ['tiktok-variant-repairs']];
    }

    #[DataProvider('tiktokRoutes')]
    public function test_mobile_guard_refuses_legacy_tiktok_start_with_padded_source(string $route): void
    {
        Http::fake();
        $this->mobileRun();
        $base = '/api/stock-hub/'.$route;
        $this->postJson($base.'/runs', ['request_key' => (string) Str::uuid(), 'source_product_id' => '00010'])
            ->assertConflict()->assertJsonPath('message', 'Proses varian mobile masih aktif. Periksa status proses varian.');
        $this->getJson($base.'/source/10')->assertOk()->assertJsonPath('data', null);
        Http::assertNothingSent();
    }

    public static function shopeeProducts(): array
    {
        return [['11', '00010'], ['22', '210']];
    }

    #[DataProvider('shopeeProducts')]
    public function test_mobile_cannot_reserve_the_same_product_during_a_legacy_shopee_request(string $shop, string $item): void
    {
        $this->configureShopee();
        foreach (['shopee-agnishopbjm' => '10', 'shopee-gitacollectionbjm' => '210'] as $account => $product) {
            DB::table('marketplace_listings')->insert(['account_key' => $account, 'remote_product_id' => $product,
                'channel' => 'shopee', 'stock_master_id' => 1, 'remote_identity_hash' => hash('sha256', $product)]);
        }
        $admission = null;
        $guardDuringPost = null;
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$admission, &$guardDuringPost) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/get_model_list')) {
                // A large batch of sequential image transfers can take longer than the catalog lease.
                $this->travel(16)->minutes();
                $this->mobileRun('99');
                try {
                    $this->mobileRun('00010');
                    $admission = 200;
                } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $conflict) {
                    $admission = $conflict->getStatusCode();
                }
                return Http::response(['response' => ['tier_variation' => [['name' => 'Color', 'option_list' => [['option' => 'Red']]]],
                    'model' => [['model_id' => 101, 'tier_index' => [0]]]]]);
            }
            $this->assertSame('POST', $request->method());
            $this->assertStringContainsString('/update_model', $request->url());
            $guardDuringPost = DB::table('mobile_variant_guards')->where('source_product_id', '10')->value('run_id');
            return Http::response(['error' => 'test.rejected', 'message' => 'Fake marketplace rejection']);
        });
        $this->postJson('/api/shopee/add-variant', ['item_id' => $item, 'shop_id' => $shop, 'access_token' => 'fixture',
            'dry_run' => false, 'variants' => [['variant_name' => 'Red', 'seller_sku' => 'RED', 'price' => 1000]]])
            ->assertUnprocessable()->assertJsonPath('message', 'Fake marketplace rejection');
        $this->assertNull($guardDuringPost, 'The legacy write overlapped an active mobile reservation.');
        $this->assertSame(409, $admission);
        $this->assertNotEmpty($this->mobileRun());
    }

    #[DataProvider('shopeeProducts')]
    public function test_mobile_guard_blocks_legacy_shopee_writes_and_permits_preview_and_release(string $shop, string $item): void
    {
        $this->configureShopee();
        $id = $this->mobileRun();
        $state = json_decode(DB::table('mobile_variant_runs')->where('id', $id)->value('state'), true);
        $state['plan']['accounts']['shopee-gitacollectionbjm'] = ['product_id' => '210', 'shop_id' => '22'];
        DB::table('mobile_variant_runs')->where('id', $id)->update([
            'state' => json_encode($state), 'status' => 'submitted_unverified', 'phase' => 'awaiting_reconciliation',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            '*/get_model_list*' => Http::response(['response' => [
                'tier_variation' => [['name' => 'Color', 'option_list' => [['option' => 'Red']]]],
                'model' => [['model_id' => 101, 'tier_index' => [0]]],
            ]]),
            '*/update_model*' => Http::response(['error' => 'test.rejected', 'message' => 'Fake marketplace rejection']),
        ]);
        $url = '/api/shopee/add-variant';
        $data = ['item_id' => $item, 'shop_id' => $shop, 'access_token' => 'fixture',
            'variants' => [['variant_name' => 'Red', 'seller_sku' => 'RED', 'price' => 1000]]];
        $this->postJson($url, $data + ['dry_run' => false])->assertConflict();
        Http::assertNothingSent();
        $this->postJson($url, $data + ['dry_run' => true])->assertOk()->assertJsonPath('plan.dry_run', true);
        Http::assertSentCount(1);
        $this->postJson($url, array_replace($data, ['shop_id' => '33', 'dry_run' => false]))
            ->assertUnprocessable()->assertJsonPath('message', 'Fake marketplace rejection');
        if ($shop === '22') {
            foreach (['shopee-agnishopbjm' => '10', 'shopee-gitacollectionbjm' => '210'] as $account => $product) {
                DB::table('marketplace_listings')->insert(['account_key' => $account, 'remote_product_id' => $product,
                    'channel' => 'shopee', 'stock_master_id' => 1, 'remote_identity_hash' => hash('sha256', $product)]);
            }
            $this->postJson($url, array_replace($data, ['shop_id' => '11', 'dry_run' => false]))
                ->assertUnprocessable()->assertJsonPath('message', 'Fake marketplace rejection');
            unset($state['plan']);
            DB::table('mobile_variant_runs')->where('id', $id)->update(['state' => json_encode($state)]);
            $this->postJson($url, $data + ['dry_run' => false])->assertConflict();
        }
        DB::table('mobile_variant_guards')->where('source_product_id', '10')->update(['run_id' => null]);
        $this->postJson($url, $data + ['dry_run' => false])->assertUnprocessable()->assertJsonPath('message', 'Fake marketplace rejection');
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/update_model'));
    }

    public function test_unmapped_gita_parent_cannot_be_pinned_during_legacy_write(): void
    {
        $this->configureShopee();
        config(['marketplace_accounts.accounts.shopee-gitacollectionbjm.use_primary_app' => true,
            'marketplace_accounts.accounts.shopee-gitacollectionbjm.enabled' => true]);
        DB::table('shopee_tokens')->update(['access_token' => 'fixture-mobile', 'expire_at' => now()->addDay()]);
        Schema::create('stock_master', function (Blueprint $table) {
            $table->id();
            $table->string('internal_sku');
            $table->string('shopee_seller_sku')->nullable();
        });
        $id = $this->mobileRun();
        $runner = app(MobileVariantRunService::class);
        $legacy = ['item_id' => '210', 'shop_id' => '22', 'access_token' => 'fixture-legacy', 'dry_run' => false,
            'variants' => [['variant_name' => 'Red', 'seller_sku' => 'RED', 'price' => 1000]]];
        $legacyPosts = 0;
        $phaseDuringPost = null;
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($runner, $id, &$legacyPosts, &$phaseDuringPost) {
            $path = basename(parse_url($request->url(), PHP_URL_PATH));
            if ($path === 'update_model') {
                $legacyPosts++;
                $phaseDuringPost = $runner->show($id)['phase'];
                return Http::response(['error' => 'test.rejected', 'message' => 'Fake marketplace rejection']);
            }
            $this->assertSame('GET', $request->method());
            if ($path === 'get_model_list' && $request['access_token'] === 'fixture-legacy') {
                $this->travel(16)->minutes();
                try {
                    $runner->step($id);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $conflict) {
                    $this->assertSame(409, $conflict->getStatusCode());
                }
            }
            $item = $request['shop_id'] === '22' ? 210 : 10;
            return Http::response(['error' => '', 'response' => match ($path) {
                'get_item_base_info' => ['item_list' => [['item_id' => $item, 'item_name' => 'Product',
                    'has_model' => true, 'item_sku' => 'SHARED-PARENT']]],
                'get_item_list' => ['total_count' => $request['item_status'] === 'NORMAL' ? 1 : 0, 'has_next_page' => false,
                    'item' => $request['item_status'] === 'NORMAL' ? [['item_id' => $item]] : []],
                'get_model_list' => ['tier_variation' => [['name' => 'Color', 'option_list' => [['option' => 'Red']]]],
                    'model' => [['model_id' => $item + 1, 'model_sku' => 'RED', 'tier_index' => [0]]]],
            }]);
        });
        $url = '/api/shopee/add-variant';
        $this->postJson($url, $legacy)->assertUnprocessable()->assertJsonPath('message', 'Fake marketplace rejection');
        $this->assertSame(1, $legacyPosts);
        $this->assertSame('prepare', $phaseDuringPost, 'The mobile run pinned the Gita target while the legacy write held it.');
        $this->assertSame('stock_recording', $runner->step($id)['phase']);
        $this->assertDatabaseCount('marketplace_listings', 0);
        $this->postJson($url, $legacy)->assertConflict();
        $this->assertSame(1, $legacyPosts);
    }

    private function configureShopee(): void
    {
        config(['marketplace_accounts.accounts.shopee-agnishopbjm.credentials' => [
            'host' => 'https://shopee.invalid', 'partner_id' => 1, 'partner_key' => 'fake', 'redirect_url' => 'https://local.invalid',
        ]]);
        DB::table('shopee_tokens')->insert([
            ['account_key' => 'shopee-agnishopbjm', 'shop_id' => 11, 'is_active' => true],
            ['account_key' => 'shopee-gitacollectionbjm', 'shop_id' => 22, 'is_active' => true],
        ]);
    }
}
