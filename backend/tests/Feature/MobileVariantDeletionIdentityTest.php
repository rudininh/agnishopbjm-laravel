<?php

namespace Tests\Feature;

use App\Services\MobileVariantDeletionIdentity;
use DomainException;
use PHPUnit\Framework\TestCase;

class MobileVariantDeletionIdentityTest extends TestCase
{
    private function snapshots(): array
    {
        $source = [
            'account_key' => 'shopee-agnishopbjm', 'shop_id' => '11',
            'product_id' => '100', 'complete' => true,
            'variants' => [
                ['id' => '101', 'seller_sku' => 'INT-100-PELANGI', 'variation_values' => [['name' => 'Warna', 'value' => 'PELANGI']]],
                ['id' => '102', 'seller_sku' => 'INT-100-MERAH', 'variation_values' => [['name' => 'Warna', 'value' => 'MERAH']]],
            ],
        ];
        $gita = [
            'account_key' => 'shopee-gitacollectionbjm', 'shop_id' => '22',
            'product_id' => '200', 'complete' => true,
            'variants' => [
                ['id' => '201', 'seller_sku' => 'INT-100-PELANGI', 'variation_values' => [['name' => 'Warna', 'value' => 'PELANGI']]],
                ['id' => '202', 'seller_sku' => 'INT-100-MERAH', 'variation_values' => [['name' => 'Warna', 'value' => 'MERAH']]],
            ],
        ];
        $tiktok = [
            'account_key' => 'tiktok-agnishopbjm', 'shop_id' => '33',
            'product_id' => '300', 'complete' => true,
            'variants' => [
                ['id' => '301', 'seller_sku' => 'INT-100-PELANGI', 'variation_values' => [['name' => 'Warna', 'value' => 'PELANGI']]],
                ['id' => '302', 'seller_sku' => 'INT-100-MERAH', 'variation_values' => [['name' => 'Warna', 'value' => 'MERAH']]],
            ],
        ];
        $owner = ['stock_master_id' => 7, 'listings' => [
            'shopee-agnishopbjm' => ['product_id' => '100', 'variant_id' => '101', 'seller_sku' => 'INT-100-PELANGI', 'is_active' => true],
            'shopee-gitacollectionbjm' => ['product_id' => '200', 'variant_id' => '201', 'seller_sku' => 'INT-100-PELANGI', 'is_active' => true],
            'tiktok-agnishopbjm' => ['product_id' => '300', 'variant_id' => '301', 'seller_sku' => 'INT-100-PELANGI', 'is_active' => true],
        ]];
        return [$source, $gita, $tiktok, $owner];
    }

    public function test_plan_pins_exact_remote_ids_and_deletes_agni_last(): void
    {
        [$source, $gita, $tiktok, $owner] = $this->snapshots();

        $plan = (new MobileVariantDeletionIdentity)->prepare('101', $source, $gita, $tiktok, $owner);

        $this->assertSame(['shopee-gitacollectionbjm', 'tiktok-agnishopbjm', 'shopee-agnishopbjm'], $plan['order']);
        $this->assertSame('201', $plan['pins']['shopee-gitacollectionbjm']['variant_id']);
        $this->assertSame('301', $plan['pins']['tiktok-agnishopbjm']['variant_id']);
        $this->assertSame('101', $plan['pins']['shopee-agnishopbjm']['variant_id']);
        $this->assertSame(7, $plan['stock_master_id']);
        $this->assertSame('INT-100-PELANGI', $plan['seller_sku']);
    }

    public function test_last_variant_in_any_existing_product_blocks_entire_plan(): void
    {
        [$source, $gita, $tiktok, $owner] = $this->snapshots();
        $tiktok['variants'] = [$tiktok['variants'][0]];

        $this->expectException(DomainException::class);
        (new MobileVariantDeletionIdentity)->prepare('101', $source, $gita, $tiktok, $owner);
    }

    public function test_absent_target_is_not_assumed_when_same_sku_is_owned_elsewhere(): void
    {
        [$source, $gita, $tiktok, $owner] = $this->snapshots();
        $tiktok['product_id'] = null;
        $tiktok['variants'] = [];
        $tiktok['sku_owners'] = [[
            'product_id' => '999', 'variant_id' => '888', 'seller_sku' => 'INT-100-PELANGI',
        ]];

        $this->expectException(DomainException::class);
        (new MobileVariantDeletionIdentity)->prepare('101', $source, $gita, $tiktok, $owner);
    }

    public function test_readback_proves_target_absent_only_when_all_survivors_are_unchanged(): void
    {
        [, $gita] = $this->snapshots();
        $after = $gita;
        $after['variants'] = [$gita['variants'][1]];
        $identity = new MobileVariantDeletionIdentity();

        $this->assertTrue($identity->verifyAbsent($gita, $after, '201'));
        $after['variants'][0]['seller_sku'] = 'CHANGED';
        $this->assertFalse($identity->verifyAbsent($gita, $after, '201'));
    }
}
