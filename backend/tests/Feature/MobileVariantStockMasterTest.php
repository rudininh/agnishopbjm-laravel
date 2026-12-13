<?php

namespace Tests\Feature;

use App\Services\MobileVariantRunService;
use App\Services\MobileVariantStockMaster;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MobileVariantStockMasterTest extends TestCase
{
    use RefreshDatabase;

    public static function balances(): array
    {
        return [[0],[8]];
    }

    #[DataProvider('balances')]
    public function test_initial_stock_replay_and_verified_rename(int $qty): void
    {
        Schema::create('stock_master', function (Blueprint $t) {
            $t->id();
            $t->string('internal_sku')->unique();
            foreach (['product_name','variant_name','shopee_product_id','shopee_sku','shopee_seller_sku'] as $col) {
                $t->string($col)->nullable();
            }
            $t->integer('stock_qty');
            $t->timestamps();
        });
        $draft = ['request_key' => (string) Str::uuid(), 'operation' => 'add','source_product_id' => '11',
            'seller_sku' => 'NEW', 'variation_values' => [['name' => 'Color','value' => 'Red']],
            'prices' => ['agni' => 200], 'initial_stock' => $qty];
        $run = app(MobileVariantRunService::class)->start($draft)['run_id'];
        $source = ['action' => 'add','product_id' => '11','variant_id' => null];
        $plan = $draft + ['source' => $source,'accounts' => ['shopee-agnishopbjm' => $source],
            'stock_master_id' => null,'product_name' => 'Shirt','variant_name' => 'Red'];
        $plan['accounts']['shopee-gitacollectionbjm'] = ['action' => 'blocked', 'reason' => 'Konflik tujuan.'];
        $stock = app(MobileVariantStockMaster::class);
        $id = $stock->recordInitialStock($run, $plan);
        $this->assertSame($id, $stock->recordInitialStock($run, $plan));
        $this->assertDatabaseCount('stock_master', 1);
        $this->assertDatabaseCount('marketplace_listings', 0);
        $this->assertDatabaseHas('stock_master', ['id' => $id,'stock_qty' => $qty,'shopee_sku' => null]);
        $this->assertDatabaseCount('stock_adjustments', $qty ? 1 : 0);
        $verified = ['product_id' => '11','variant_id' => '12','seller_sku' => 'NEW'];
        $this->assertSame($id, $stock->linkVerifiedAgni($run, $plan, $verified));
        DB::table('mobile_variant_guards')->where('run_id', $run)->update(['run_id' => null]);
        unset($draft['initial_stock']);
        $draft['request_key'] = (string) Str::uuid();
        $draft['operation'] = 'edit';
        $draft['source_variant_id'] = '12';
        $draft['seller_sku'] = 'RENAMED';
        $edit = app(MobileVariantRunService::class)->start($draft)['run_id'];
        $source = ['action' => 'edit','product_id' => '11','variant_id' => '12'];
        $plan = array_merge($plan, $draft, ['stock_master_id' => $id,'source' => $source,
            'accounts' => ['shopee-agnishopbjm' => $source]]);
        $this->assertSame($id, $stock->recordInitialStock($edit, $plan));
        $this->assertDatabaseHas('stock_master', ['id' => $id,'internal_sku' => 'NEW']);
        $verified['seller_sku'] = 'RENAMED';
        $stock->linkVerifiedAgni($edit, $plan, $verified);
        $this->assertDatabaseHas('stock_master', ['id' => $id,'stock_qty' => $qty,
            'internal_sku' => 'RENAMED','shopee_seller_sku' => 'RENAMED']);
        $this->assertDatabaseCount('stock_adjustments', $qty ? 1 : 0);
        $this->assertDatabaseCount('marketplace_listings', 1);
    }
}
