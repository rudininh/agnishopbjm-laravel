<?php

namespace Tests\Feature;

use App\Services\MobileVariantDeletionReconciler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MobileVariantDeletionReconcilerTest extends TestCase
{
    public function test_verified_tiktok_removal_preserves_shopee_and_survivor_mappings(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->artisan('migrate')->assertExitCode(0);
        Schema::create('stock_master', function (Blueprint $table): void {
            $table->id();
            $table->string('tiktok_product_id')->nullable();
            $table->string('tiktok_sku')->nullable();
            $table->string('internal_sku');
            $table->integer('stock_qty');
            $table->timestamps();
        });
        Schema::create('tiktok_products', function (Blueprint $table): void {
            $table->id();
            $table->string('account_key');
            $table->string('product_id');
            $table->string('sku_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        foreach ([7 => '301', 8 => '302'] as $stock => $variant) {
            DB::table('stock_master')->insert(['id' => $stock, 'internal_sku' => 'LOCAL-'.$stock,
                'stock_qty' => 9, 'tiktok_product_id' => '200', 'tiktok_sku' => $variant]);
            DB::table('sku_mappings')->insert(['stock_master_id' => $stock, 'shopee_item_id' => '100',
                'shopee_model_id' => '201', 'tiktok_product_id' => '200', 'tiktok_sku_id' => $variant]);
            DB::table('tiktok_products')->insert(['account_key' => 'tiktok-agnishopbjm', 'product_id' => '200', 'sku_id' => $variant]);
        }
        app(MobileVariantDeletionReconciler::class)->markVerified('tiktok-agnishopbjm', '200', '301', 7);
        $this->assertDatabaseHas('sku_mappings', ['stock_master_id' => 7, 'tiktok_sku_id' => null, 'shopee_model_id' => '201']);
        $this->assertDatabaseHas('sku_mappings', ['stock_master_id' => 8, 'tiktok_sku_id' => '302']);
        $this->assertDatabaseHas('stock_master', ['id' => 7, 'internal_sku' => 'LOCAL-7', 'tiktok_sku' => null, 'stock_qty' => 9]);
        $this->assertDatabaseHas('stock_master', ['id' => 8, 'tiktok_sku' => '302']);
        $this->assertDatabaseHas('tiktok_products', ['sku_id' => '301', 'is_active' => false]);
        $this->assertDatabaseHas('tiktok_products', ['sku_id' => '302', 'is_active' => true]);
    }
}
