<?php

namespace Tests\Feature;

use App\Services\MobileVariantIdentity;
use App\Services\MobileVariantRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MobileVariantIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_scoped_identity_and_conflicts(): void
    {
        [$agni, $gita, $tiktok] = MobileVariantRunService::ACCOUNT_KEYS;
        $draft = ['operation' => 'edit', 'source_product_id' => '11', 'source_variant_id' => '12',
            'seller_sku' => 'NEW', 'variation_values' => [['name' => 'Color', 'value' => 'Red']]];
        $snapshots = [];
        foreach ([$agni => ['11','12'], $gita => ['21','22'], $tiktok => ['31','32']] as $key => [$p,$v]) {
            DB::table('marketplace_listings')->insert(['stock_master_id' => 7, 'account_key' => $key,
                'channel' => explode('-', $key)[0], 'remote_product_id' => $p, 'remote_variant_id' => $v,
                'remote_identity_hash' => hash('sha256', $v), 'seller_sku' => 'OLD']);
            $snapshots[$key] = ['shop_id' => $key, 'product_id' => $p, 'sku_owners' => [],
                'variants' => [['id' => $v, 'seller_sku' => 'OLD', 'variation_values' => []]]];
        }
        $prepare = fn () => app(MobileVariantIdentity::class);
        $plan = $prepare()->prepare($draft, $snapshots);
        foreach ([$agni => '12', $gita => '22', $tiktok => '32'] as $key => $id) {
            $this->assertSame('edit', $plan['accounts'][$key]['action']);
            $this->assertSame($id, $plan['accounts'][$key]['variant_id']);
        }
        $snapshots[$gita]['variants'][] = ['id' => '23', 'seller_sku' => 'OLD', 'variation_values' => []];
        $this->assertSame('blocked', $prepare()->prepare($draft, $snapshots)['accounts'][$gita]['action']);
        $snapshots[$gita]['product_id'] = '999';
        $this->assertSame('blocked', $prepare()->prepare($draft, $snapshots)['accounts'][$gita]['action']);
        DB::table('marketplace_listings')->whereIn('account_key', [$gita,$tiktok])->delete();
        $snapshots[$gita]['variants'] = [['id' => '23', 'seller_sku' => 'NEW', 'variation_values' => []]];
        $this->assertSame('blocked', $prepare()->prepare($draft, $snapshots)['accounts'][$gita]['action']);
        $snapshots[$gita]['variants'] = [];
        $snapshots[$tiktok]['product_id'] = null;
        $snapshots[$tiktok]['variants'] = [];
        $plan = $prepare()->prepare($draft, $snapshots);
        $this->assertSame('add', $plan['accounts'][$gita]['action']);
        $this->assertSame('skip', $plan['accounts'][$tiktok]['action']);
        $snapshots[$gita]['sku_owners'][] = ['product_id' => '88', 'variant_id' => '99','seller_sku' => 'NEW'];
        $this->assertSame('blocked', $prepare()->prepare($draft, $snapshots)['accounts'][$gita]['action']);
    }
}
