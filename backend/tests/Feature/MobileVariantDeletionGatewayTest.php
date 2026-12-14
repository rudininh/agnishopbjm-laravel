<?php

namespace Tests\Feature;

use App\Services\MobileVariantDeletionGateway;
use App\Services\MobileVariantShopeeGateway;
use App\Services\MobileVariantTiktokGateway;
use App\Services\OrphanVariantGateway;
use Tests\TestCase;

class MobileVariantDeletionGatewayTest extends TestCase
{
    public function test_agni_snapshot_rejects_a_detail_read_that_disagrees_with_catalog_identity(): void
    {
        $this->mock(MobileVariantShopeeGateway::class)->shouldReceive('snapshot')->once()->andReturn([
            'shop_id' => '11', 'product_id' => '100', 'variants' => [
                ['id' => '101', 'seller_sku' => 'INT-100-PELANGI',
                    'variation_values' => [['name' => 'Warna', 'value' => 'PELANGI']]],
                ['id' => '102', 'seller_sku' => 'INT-100-MERAH',
                    'variation_values' => [['name' => 'Warna', 'value' => 'MERAH']]],
            ], 'sku_owners' => [],
        ]);
        $this->mock(OrphanVariantGateway::class)->shouldReceive('accountProduct')->once()->andReturn([
            'shop_id' => '11', 'complete' => true, 'variants' => [
                ['id' => '101', 'seller_sku' => 'INT-100-BERBEDA'],
                ['id' => '102', 'seller_sku' => 'INT-100-MERAH'],
            ], 'detail' => ['models' => []],
        ]);

        $this->expectException(\DomainException::class);
        app(MobileVariantDeletionGateway::class)->snapshot('shopee-agnishopbjm', '100');
    }

    public function test_complete_tiktok_scan_can_report_product_absent_without_a_delete_target(): void
    {
        $this->mock(MobileVariantTiktokGateway::class)->shouldReceive('snapshot')->once()->andReturn([
            'shop_id' => '33', 'product_id' => null, 'variants' => [], 'sku_owners' => [],
        ]);

        $snapshot = app(MobileVariantDeletionGateway::class)->snapshot('tiktok-agnishopbjm', '100');

        $this->assertTrue($snapshot['complete']);
        $this->assertNull($snapshot['product_id']);
        $this->assertSame('33', $snapshot['shop_id']);
        $this->assertSame([], $snapshot['variants']);
    }

    public function test_delete_rejects_a_snapshot_from_another_account_before_http(): void
    {
        $this->expectException(\DomainException::class);
        app(MobileVariantDeletionGateway::class)->prepareDelete('shopee-gitacollectionbjm', [
            'account_key' => 'tiktok-agnishopbjm', 'source_product_id' => '100',
            'product_id' => '200', 'complete' => true, 'variants' => [
                ['id' => '201', 'seller_sku' => 'INT-100-PELANGI'],
                ['id' => '202', 'seller_sku' => 'INT-100-MERAH'],
            ], 'detail' => [],
        ], '201', '00000000-0000-4000-8000-000000000000');
    }
}
