<?php

namespace Tests\Feature;

use App\Services\MobileVariantDeletionGateway;
use App\Services\MobileVariantTiktokGateway;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MobileVariantTiktokGatewayTest extends TestCase
{
    use RefreshDatabase;

    private bool $foreign = false;
    private bool $emptyCatalog = false;
    private bool $pendingAfterApprovedPair = false;
    private bool $switchShopAfterApprovedReview = false;
    private int $liveReads = 0;
    private int $reviewReads = 0;
    private bool $slowSearch = false;
    private array $live;
    private array $review;
    private array $models;
    private array $tiers;
    private array $editResponse = ['code' => 0, 'data' => []];
    private int $editHttp = 200;
    private bool $connectionFailure = false;
    private int $edits = 0;
    private array $submitted = [];
    private string $sourceStatus='NORMAL';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['marketplace_accounts.accounts.shopee-agnishopbjm' => ['enabled' => true, 'channel' => 'shopee', 'credentials' => ['partner_id' => 123, 'partner_key' => 'test-secret', 'host' => 'https://shop.test', 'redirect_url' => 'https://local.test']], 'marketplace_accounts.accounts.tiktok-agnishopbjm' => ['enabled' => true, 'channel' => 'tiktok', 'credentials' => ['app_key' => 'app', 'app_secret' => 'secret', 'api_host' => 'https://tt.test', 'auth_host' => 'https://tt.test', 'redirect_url' => 'https://local.test', 'warehouse_id' => 'wh']]]);
        DB::table('shopee_tokens')->insert(['account_key' => 'shopee-agnishopbjm', 'shop_id' => 11, 'access_token' => 'source-token', 'is_active' => true, 'access_token_expire_at' => now()->addHour()]);
        Schema::create('tiktok_tokens', function (Blueprint $t) { $t->id(); $t->string('account_key'); $t->string('shop_id'); $t->string('access_token'); $t->boolean('is_active'); $t->timestamp('access_token_expire_at'); });
        DB::table('tiktok_tokens')->insert(['account_key' => 'tiktok-agnishopbjm', 'shop_id' => '33', 'access_token' => 'target-token', 'is_active' => true, 'access_token_expire_at' => now()->addHour()]);
        Schema::create('tiktok_shops', function (Blueprint $t) { $t->id(); $t->string('shop_id'); $t->string('cipher'); });
        DB::table('tiktok_shops')->insert(['shop_id' => '33', 'cipher' => 'target-cipher']);
        $this->live = ['id' => '90', 'shop_id' => '33', 'title' => 'Colors', 'status' => 'ACTIVATE', 'audit' => ['status' => 'APPROVED'], 'package_weight' => ['value' => '100', 'unit' => 'GRAM'], 'package_dimensions' => ['length' => '10', 'width' => '20', 'height' => '3', 'unit' => 'CENTIMETER'], 'skus' => [$this->sku('901', 'RED', 'Red', 7, '25000')]];
        $this->review = $this->live;
        $this->models = [];
        foreach ([['101','RED','Red',6], ['102','BLUE','Blue',0], ['103','GREEN','Green',4]] as $i => [$id,$sku,$name,$stock]) {
            $this->models[] = ['model_id' => $id, 'model_sku' => 'INT-10-'.$sku, 'model_name' => $name, 'tier_index' => [$i], 'price_info' => [['currency' => 'IDR', 'current_price' => 9000]], 'stock_info_v2' => ['summary_info' => ['total_available_stock' => $stock]]];
        }
        $this->tiers = [['name' => 'Color', 'option_list' => [['option' => 'Red'], ['option' => 'Blue', 'image' => ['image_url' => 'https://img.test/blue.jpg']], ['option' => 'Green']]]];
        Http::fake(function ($r) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            if ($this->slowSearch && $path === '/product/202502/products/search') {
                $this->travel(181)->seconds();
            }
            parse_str(parse_url($r->url(), PHP_URL_QUERY) ?? '', $q);
            if ($path === '/product/202502/products/search') { return Http::response(['code' => 0, 'data' => ['products' => $this->emptyCatalog ? [] : ($this->foreign ? [['id'=>'90'],['id'=>'91']] : [['id'=>'90']]), 'next_page_token' => '']]); }
            if ($path === '/api/v2/product/get_item_base_info') { return Http::response(['error' => '', 'response' => ['item_list' => [['item_id' => 10, 'shop_id' => 11, 'item_status' => $this->sourceStatus, 'item_name' => 'Colors', 'description' => 'Original', 'image' => ['image_url_list' => ['https://img.test/main.jpg']]]]]]); }
            if ($path === '/api/v2/product/get_model_list') { return Http::response(['error' => '', 'response' => ['model' => $this->models, 'tier_variation' => $this->tiers]]); }
            if ($path === '/product/202309/products/91') {
                $product = $this->live;
                $product['id'] = '91';
                $product['title'] = 'Another product';
                $product['skus'][0]['seller_sku'] = 'BLUE';
                return Http::response(['code'=>0, 'data'=>$product]);
            }
            if ($path === '/product/202309/products/90') {
                $review = isset($q['return_under_review_version']);
                $product = $review ? $this->review : $this->live;
                if ($review && ++$this->reviewReads === 2 && $this->switchShopAfterApprovedReview) {
                    DB::table('tiktok_tokens')->update(['shop_id' => '44']);
                }
                if (($q['shop_cipher'] ?? '') === 'foreign-cipher') {
                    DB::table('tiktok_tokens')->update(['shop_id' => '33']);
                }
                if (! $review && ++$this->liveReads > 2 && $this->pendingAfterApprovedPair) {
                    $product['audit']['status'] = 'AUDITING';
                    $product['skus'][0]['price']['sale_price'] = '19999';
                }
                return Http::response(['code' => 0, 'data' => $product]);
            }
            if ($path === '/product/202509/products/90/partial_edit') {
                $this->edits++; $this->submitted = $r->data();
                if ($this->connectionFailure) { return Http::failedConnection('private signed URL'); }
                return Http::response(json_encode($this->editResponse, JSON_PRESERVE_ZERO_FRACTION), $this->editHttp);
            }
            if ($path === '/product/202309/images/upload') {
                $this->assertSame('ATTRIBUTE_IMAGE', array_column($r->data(), 'contents', 'name')['use_case']);
                return Http::response(['code' => 0, 'data' => ['uri' => 'uploaded-uri']]);
            }
            if (str_starts_with($r->url(), 'https://img.test/')) { return Http::response('image-bytes', 200, ['Content-Type' => 'image/jpeg']); }
            throw new \RuntimeException('Unexpected fake path '.$path);
        });
    }

    private function sku(string $id, string $code, string $value, int $stock, string $price): array
    {
        return ['id' => $id, 'seller_sku' => 'INT-10-'.$code, 'price' => ['currency' => 'IDR', 'sale_price' => $price], 'inventory' => [['warehouse_id' => 'wh', 'quantity' => $stock]], 'sales_attributes' => [['id' => '100', 'name' => 'Color', 'value_id' => '200'.$id, 'value_name' => $value, 'sku_img' => ['uri' => 'retained-uri']]], 'pre_sale' => ['type' => 'NONE']];
    }

    private function draft(): array
    {
        return ['operation' => 'add', 'source_product_id' => '10', 'seller_sku' => 'BLUE', 'variation_values' => [['name' => 'Color', 'value' => 'Blue']], 'prices' => ['tiktok' => 30000], 'initial_stock' => 0, 'stock' => 0, 'image_id' => 'blue-uri', 'sku_weight' => ['value' => '24', 'unit' => 'GRAM'], 'sku_dimensions' => ['length' => '2', 'width' => '3', 'height' => '4', 'unit' => 'CENTIMETER']];
    }

    private function plan(bool $edit = false): array
    {
        return app(MobileVariantTiktokGateway::class)->prepare($this->draft(), ['account_key' => 'tiktok-agnishopbjm', 'shop_id' => '33', 'product_id' => '90', 'action' => $edit ? 'edit' : 'add', 'variant_id' => $edit ? '901' : null]);
    }

    public function test_expired_search_cannot_prove_a_missing_tiktok_parent(): void
    {
        $this->slowSearch = true;
        $this->expectExceptionMessage(\App\Services\MobileVariantScanBudget::EXHAUSTED);
        try {
            app(MobileVariantTiktokGateway::class)->snapshot($this->draft(), new \App\Services\MobileVariantScanBudget());
        } finally {
            Http::assertNotSent(fn ($r) => str_contains($r->url(), '/product/202309/products/90'));
        }
    }

    public function test_snapshot_proves_owner_and_existing_product(): void
    {
        $snap = app(MobileVariantTiktokGateway::class)->snapshot($this->draft());
        $this->assertSame('90', $snap['product_id']);
        $this->assertSame(['product_id'=>'90','variant_id'=>'901','seller_sku'=>'INT-10-RED'], $snap['sku_owners'][0]);
    }

    public function test_deletion_snapshot_uses_the_approved_pair_for_its_payload(): void
    {
        $this->pendingAfterApprovedPair = true;

        $snapshot = app(MobileVariantDeletionGateway::class)->snapshot('tiktok-agnishopbjm', '10');

        $this->assertSame('25000', $snapshot['detail']['skus'][0]['price']['sale_price']);
        $this->assertSame(2, $this->liveReads);
        $this->assertSame(0, $this->edits);
    }

    public function test_deletion_accepts_equivalent_approved_package_units(): void
    {
        $this->review['package_weight'] = ['value' => '0.1', 'unit' => 'KILOGRAM'];
        $this->live['skus'][0]['sku_dimensions'] = ['length' => '25.4', 'width' => '50.8', 'height' => '2.54', 'unit' => 'CENTIMETER'];
        $this->review['skus'][0]['sku_dimensions'] = ['length' => '10', 'width' => '20', 'height' => '1', 'unit' => 'INCH'];

        $snapshot = app(MobileVariantDeletionGateway::class)->snapshot('tiktok-agnishopbjm', '10');

        $this->assertSame('90', $snapshot['product_id']);
        $this->assertSame('CENTIMETER', $snapshot['detail']['skus'][0]['sku_dimensions']['unit']);
    }

    public function test_deletion_does_not_read_an_approved_version_with_a_different_signing_shop(): void
    {
        $this->switchShopAfterApprovedReview = true;
        unset($this->live['shop_id'], $this->review['shop_id']);
        DB::table('tiktok_shops')->insert(['shop_id' => '44', 'cipher' => 'foreign-cipher']);

        $this->expectExceptionMessage('Akun toko TikTok berubah selama proses.');
        try {
            app(MobileVariantDeletionGateway::class)->snapshot('tiktok-agnishopbjm', '10');
        } finally {
            $this->assertSame(0, $this->edits);
            Http::assertNotSent(fn ($request) => str_contains($request->url(), 'shop_cipher=foreign-cipher'));
        }
    }

    public function test_deletion_readback_does_not_send_a_live_read_to_a_replacement_shop(): void
    {
        $this->reviewReads = 1;
        $this->switchShopAfterApprovedReview = true;
        unset($this->live['shop_id'], $this->review['shop_id']);
        DB::table('tiktok_shops')->insert(['shop_id' => '44', 'cipher' => 'foreign-cipher']);

        $this->expectExceptionMessage('Akun toko TikTok berubah selama proses.');
        try {
            app(MobileVariantDeletionGateway::class)->readback('10', [
                'account_key' => 'tiktok-agnishopbjm', 'product_id' => '90', 'shop_id' => '33',
            ]);
        } finally {
            Http::assertNotSent(fn ($request) => str_contains($request->url(), 'shop_cipher=foreign-cipher'));
        }
    }

    public function test_deletion_cannot_prove_a_historical_link_absent_without_shop_provenance(): void
    {
        $this->emptyCatalog = true;
        DB::table('sku_mappings')->insert(['stock_master_id' => 1, 'shopee_item_id' => '10', 'tiktok_product_id' => '90', 'shopee_model_id' => '101', 'tiktok_sku_id' => '901', 'seller_sku' => 'INT-10-RED']);

        $this->expectExceptionMessage('Relasi produk TikTok tidak pasti.');
        app(MobileVariantDeletionGateway::class)->snapshot('tiktok-agnishopbjm', '10');
    }

    public function test_deletion_does_not_treat_a_stale_link_with_a_related_replacement_as_absent(): void
    {
        DB::table('sku_mappings')->insert(['stock_master_id' => 1, 'shopee_item_id' => '10', 'tiktok_product_id' => '92',
            'shopee_model_id' => '101', 'tiktok_sku_id' => '921', 'seller_sku' => 'INT-10-RED']);

        $this->expectExceptionMessage('Relasi produk TikTok tidak pasti.');
        app(MobileVariantDeletionGateway::class)->snapshot('tiktok-agnishopbjm', '10');
    }

    public function test_prepare_reuses_the_fresh_account_snapshot_for_ownership(): void
    {
        $gateway = app(MobileVariantTiktokGateway::class);
        $draft = $this->draft();
        $snapshot = $gateway->snapshot($draft);
        $plan = $gateway->prepare($draft, ['account_key' => 'tiktok-agnishopbjm', 'shop_id' => '33',
            'product_id' => '90', 'action' => 'add', 'variant_id' => null], $snapshot);

        $this->assertCount(2, $plan['body']['skus']);
        $this->assertCount(1, Http::recorded(fn ($request) => str_contains($request->url(), '/product/202502/products/search')));
        $this->assertSame(0, $this->edits);
    }

    public function test_new_sku_dimensions_use_string_values_required_by_partial_edit(): void
    {
        $draft = $this->draft();
        $draft['sku_dimensions'] = ['length' => 1, 'width' => 1, 'height' => 1, 'unit' => 'CENTIMETER'];
        $snapshot = app(MobileVariantTiktokGateway::class)->snapshot($draft);
        $plan = app(MobileVariantTiktokGateway::class)->prepare($draft, ['account_key' => 'tiktok-agnishopbjm',
            'shop_id' => '33', 'product_id' => '90', 'action' => 'add', 'variant_id' => null], $snapshot);

        $this->assertSame(['length' => '1', 'width' => '1', 'height' => '1', 'unit' => 'CENTIMETER'],
            $plan['body']['skus'][1]['sku_dimensions']);
    }

    public function test_indonesian_partial_edit_declares_category_version_v2(): void
    {
        $this->assertSame('v2', $this->plan()['body']['category_version'] ?? null);
    }

    public function test_zero_existing_dimensions_require_explicit_measurement_and_repair_all_skus(): void
    {
        $zero = ['length' => '0', 'width' => '0', 'height' => '0', 'unit' => 'CENTIMETER'];
        $this->live['package_dimensions'] = $zero;
        $this->live['skus'][0]['sku_dimensions'] = $zero;
        $this->review = $this->live;
        $gateway = app(MobileVariantTiktokGateway::class);
        $snapshot = $gateway->snapshot($this->draft());
        $this->assertSame('90', $snapshot['product_id']);
        $this->assertSame(['sku_dimensions'], $snapshot['addition_contract']['ambiguous_fields']);
        try {
            $gateway->assertAdditionContract(array_diff_key($this->draft(), ['sku_dimensions' => true]), $snapshot['addition_contract']);
            $this->fail('Missing actual package size was accepted');
        } catch (\App\Services\MobileVariantCorrectionRequired $e) {
            $this->assertSame(['sku_dimensions'], $e->fields);
        }
        $plan = $this->plan();
        $this->assertSame($zero, $plan['before'][0]['sku_dimensions']);
        $this->assertSame($this->draft()['sku_dimensions'], $plan['body']['skus'][0]['sku_dimensions']);
        $this->assertSame($this->draft()['sku_dimensions'], $plan['body']['skus'][1]['sku_dimensions']);
        $this->assertSame($this->draft()['sku_dimensions'], $plan['body']['package_dimensions']);
        $gateway->submit($plan);
        $this->assertSame($plan['body'], $this->submitted);
        $this->review['skus'] = [$plan['body']['skus'][0], ['id' => '902'] + $plan['body']['skus'][1]];
        $this->live = $this->review;
        $this->assertSame('unverified', $gateway->verify($plan)['status']);
        $this->review['package_dimensions'] = $this->live['package_dimensions'] = $this->draft()['sku_dimensions'];
        $this->assertSame('verified', $gateway->verify($plan)['status']);
    }

    public function test_review_pending_with_new_package_dimensions_does_not_require_live_dimensions_yet(): void
    {
        $zero = ['length' => '0', 'width' => '0', 'height' => '0', 'unit' => 'CENTIMETER'];
        $this->live['package_dimensions'] = $zero;
        $this->live['skus'][0]['sku_dimensions'] = $zero;
        $this->review = $this->live;
        $gateway = app(MobileVariantTiktokGateway::class);
        $plan = $this->plan();
        $this->review['skus'] = [$plan['body']['skus'][0], ['id' => '902'] + $plan['body']['skus'][1]];
        $this->review['package_dimensions'] = $plan['body']['package_dimensions'];
        $this->review['audit']['status'] = 'AUDITING';

        $this->assertSame('under_review', $gateway->verify($plan)['status']);
    }

    public function test_approved_sku_weight_readback_accepts_equivalent_kilograms(): void
    {
        $gateway = app(MobileVariantTiktokGateway::class);
        $plan = $this->plan();
        $this->review['skus'] = [$plan['body']['skus'][0], ['id' => '902'] + $plan['body']['skus'][1]];
        $this->review['skus'][1]['sku_weight'] = ['value' => '0.024', 'unit' => 'KILOGRAM'];
        $this->live = $this->review;

        $this->assertSame('verified', $gateway->verify($plan)['status']);
    }

    public function test_missing_existing_dimensions_request_correction_without_a_marketplace_write(): void
    {
        unset($this->live['package_dimensions']);
        $this->review = $this->live;
        $snapshot = app(MobileVariantTiktokGateway::class)->snapshot($this->draft());
        $this->assertSame(['sku_dimensions'], $snapshot['addition_contract']['ambiguous_fields']);
        $this->assertSame(0, $this->edits);
    }

    public function test_edit_snapshot_reports_invalid_dimensions_for_preupload_guard(): void
    {
        $this->live['package_dimensions'] = ['length' => '0', 'width' => '0', 'height' => '0', 'unit' => 'CENTIMETER'];
        $this->review = $this->live;
        $draft = $this->draft();
        $draft['operation'] = 'edit';
        $snapshot = app(MobileVariantTiktokGateway::class)->snapshot($draft);
        $this->assertSame(['sku_dimensions'], $snapshot['addition_contract']['invalid_fields']);
    }

    public function test_partial_zero_dimensions_keep_positive_existing_measurements(): void
    {
        $this->live['package_dimensions'] = ['length' => '0', 'width' => '20', 'height' => '3', 'unit' => 'CENTIMETER'];
        $this->live['skus'][0]['sku_dimensions'] = ['length' => '0', 'width' => '20', 'height' => '3', 'unit' => 'CENTIMETER'];
        $this->review = $this->live;
        $plan = $this->plan();
        $expected = ['length' => '2', 'width' => '20', 'height' => '3', 'unit' => 'CENTIMETER'];
        $this->assertSame($expected, $plan['body']['package_dimensions']);
        $this->assertSame($expected, $plan['body']['skus'][0]['sku_dimensions']);
        $this->assertSame($this->draft()['sku_dimensions'], $plan['body']['skus'][1]['sku_dimensions']);
    }

    public function test_positive_sku_dimensions_fill_empty_product_dimensions_without_manual_guess(): void
    {
        $this->live['package_dimensions'] = ['length' => '0', 'width' => '0', 'height' => '0', 'unit' => 'CENTIMETER'];
        $this->live['skus'][0]['sku_dimensions'] = ['length' => '18', 'width' => '14', 'height' => '4', 'unit' => 'CENTIMETER'];
        $this->review = $this->live;
        $draft = array_diff_key($this->draft(), ['sku_dimensions' => true]);
        $snapshot = app(MobileVariantTiktokGateway::class)->snapshot($draft);
        $this->assertSame([], $snapshot['addition_contract']['ambiguous_fields']);
        $plan = app(MobileVariantTiktokGateway::class)->prepare($draft,
            ['account_key' => 'tiktok-agnishopbjm', 'shop_id' => '33', 'product_id' => '90', 'action' => 'add']);
        $this->assertSame($this->live['skus'][0]['sku_dimensions'], $plan['body']['package_dimensions']);
        $this->assertSame($this->live['skus'][0]['sku_dimensions'], $plan['body']['skus'][1]['sku_dimensions']);
    }

    public function test_existing_unsent_plan_without_product_package_pin_can_still_submit_when_no_product_package_changes(): void
    {
        $this->live['package_weight'] = ['value' => '100.0', 'unit' => 'GRAM'];
        $this->review = $this->live;
        $plan = $this->plan();
        $plan['before'] = app(\App\Services\StockHubTiktokVariantPayload::class)->retained($this->live);
        unset($plan['before_product_packages']);
        app(MobileVariantTiktokGateway::class)->submit($plan);
        $this->assertCount(2, $this->submitted['skus']);
    }

    public function test_add_upload_submit_and_review_then_live_proof(): void
    {
        $gateway = app(MobileVariantTiktokGateway::class);
        $this->assertSame('uploaded-uri', $gateway->upload(['bytes'=>'jpeg']));
        $plan = $this->plan();
        $gateway->submit($plan);
        [$retained,$row] = $this->submitted['skus'];
        $this->assertSame('901', $retained['id']);
        $this->assertSame('25000', $retained['price']['sale_price']);
        $this->assertSame(7, $retained['inventory'][0]['quantity']);
        $this->assertSame(['warehouse_id'=>'wh','quantity'=>0], $row['inventory'][0]);
        $this->assertSame(['amount'=>'30000','currency'=>'IDR'], $row['price']);
        $this->assertSame('100', $row['sales_attributes'][0]['id']);
        $this->assertSame('blue-uri', $row['sales_attributes'][0]['sku_img']['uri']);
        $this->assertSame($this->draft()['sku_weight'], $row['sku_weight']);
        $this->assertSame($this->draft()['sku_dimensions'], $row['sku_dimensions']);
        $this->review['skus'][] = ['id'=>'902'] + $row;
        $this->review['audit']['status'] = 'AUDITING';
        $this->assertSame('under_review', $gateway->verify($plan)['status']);
        $this->live = $this->review;
        $this->live['audit']['status'] = $this->review['audit']['status'] = 'APPROVED';
        $this->assertSame('902', $gateway->verify($plan)['variant_id']);
        $this->assertSame('verified', $gateway->verify($plan)['status']);
        $this->assertSame(1,$this->edits);
    }

    public function test_edit_pins_id_and_readback_after_lost_response_never_resubmits(): void
    {
        $this->connectionFailure = true;
        $gateway = app(MobileVariantTiktokGateway::class);
        $plan = $this->plan(true);
        try { $gateway->submit($plan); $this->fail('Expected uncertain response'); } catch (\RuntimeException $e) {}
        $this->assertSame(0,$this->submitted['skus'][0]['inventory'][0]['quantity']);
        $this->assertCount(1,$this->submitted['skus']);
        $this->assertSame('901',$this->submitted['skus'][0]['id']);
        $this->assertSame('BLUE',$this->submitted['skus'][0]['seller_sku']);
        $this->assertSame('unverified',$gateway->verify($plan)['status']);
        $this->assertSame(1,$this->edits);
    }

    public function test_new_sku_owned_by_other_product_blocks_prepare(): void
    {
        $this->foreign = true;
        $this->expectException(\DomainException::class);
        $this->plan();
    }

    public function test_readback_distinguishes_numeric_looking_attribute_labels(): void
    {
        $gateway = app(MobileVariantTiktokGateway::class);
        $draft = $this->draft();
        $draft['variation_values'][0]['value'] = '001';
        $plan = $gateway->prepare($draft, ['account_key'=>'tiktok-agnishopbjm', 'shop_id'=>'33', 'product_id'=>'90', 'action'=>'edit', 'variant_id'=>'901']);
        $this->review['skus'] = $plan['body']['skus'];
        $this->review['skus'][0]['sales_attributes'][0]['value_name'] = '1';
        $this->live = $this->review;
        $this->assertSame('unverified', $gateway->verify($plan)['status']);
    }

    public function test_missing_authoritative_stock_blocks_edit(): void
    {
        $draft = $this->draft();
        unset($draft['stock']);
        try {
            app(MobileVariantTiktokGateway::class)->prepare($draft, ['account_key'=>'tiktok-agnishopbjm','shop_id'=>'33','product_id'=>'90','action'=>'edit','variant_id'=>'901']);
            $this->fail('Missing Stock Master quantity accepted');
        } catch (\DomainException $e) {
            $this->assertSame(0, $this->edits);
        }
    }

    public function test_foreign_ownership_acquired_after_preparation_blocks_write(): void
    {
        $gateway = app(MobileVariantTiktokGateway::class);
        $plan = $this->plan();
        $this->foreign = true;
        try { $gateway->prepareSubmission($plan); $this->fail('Late ownership change accepted'); }
        catch (\DomainException $e) { $this->assertSame(0, $this->edits); }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retainedChanges')]
    public function test_readback_detects_retained_sibling_drift(string $field): void
    {
        $this->live['skus'][0]['inventory'][0]['warehouse_id'] = '01';
        $this->live['skus'][0]['price']['tax_exclusive_price'] = '23000';
        $this->review = $this->live;
        $plan = $this->plan();
        $rows = $plan['body']['skus'];
        $rows[1]['id'] = '902';
        $rows[1]['price'] = ['sale_price'=>'30000.00','currency'=>'IDR'];
        $this->live['skus'] = $this->review['skus'] = $rows;
        $gateway = app(MobileVariantTiktokGateway::class);
        $this->assertSame('verified', $gateway->verify($plan)['status']);
        if ($field === 'price') { $rows[0]['price']['tax_exclusive_price'] = '24000'; }
        else { foreach ($rows as &$row) { $row['inventory'][0]['warehouse_id'] = '1'; } unset($row); }
        $this->live['skus'] = $this->review['skus'] = $rows;
        $this->assertSame('unverified', $gateway->verify($plan)['status']);
    }

    public static function retainedChanges(): array { return [['warehouse'], ['price']]; }

    public function test_divergent_live_and_review_block_edit(): void
    {
        $this->review['skus'][0]['inventory'][0]['quantity']++;
        $this->expectException(\DomainException::class);
        $this->plan();
    }
}
