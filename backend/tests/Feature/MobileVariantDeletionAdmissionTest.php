<?php

namespace Tests\Feature;

use App\Services\MobileVariantInterlock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MobileVariantDeletionAdmissionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->artisan('migrate')->assertExitCode(0);
    }

    public function test_deletion_run_guard_and_attempt_have_durable_tables(): void
    {
        $this->assertTrue(Schema::hasTable('mobile_variant_deletion_runs'));
        $this->assertTrue(Schema::hasTable('mobile_variant_deletion_attempts'));
        $this->assertTrue(Schema::hasColumn('mobile_variant_guards', 'delete_run_id'));
        $runId = (string) Str::uuid();
        DB::table('mobile_variant_deletion_runs')->insert([
            'id' => $runId,
            'request_key' => (string) Str::uuid(),
            'source_product_id' => '100',
            'source_variant_id' => '201',
            'status' => 'running',
            'phase' => 'gita',
            'state' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('mobile_variant_guards')->insert([
            'source_product_id' => '100',
            'delete_run_id' => $runId,
        ]);
        DB::table('mobile_variant_deletion_attempts')->insert([
            'id' => (string) Str::uuid(),
            'run_id' => $runId,
            'account_key' => 'shopee-gitacollectionbjm',
            'attempted_at' => now(),
            'outcome' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame($runId, DB::table('mobile_variant_guards')->where('source_product_id', '100')->value('delete_run_id'));
        $this->assertDatabaseHas('mobile_variant_deletion_attempts', [
            'run_id' => $runId, 'account_key' => 'shopee-gitacollectionbjm',
        ]);
    }

    public function test_active_deletion_blocks_a_new_mobile_add_draft(): void
    {
        $this->reserveDeletion();

        $this->postJson('/api/mobile/variant-runs', [
            'request_key' => (string) Str::uuid(), 'operation' => 'add',
            'source_product_id' => '100',
            'variation_values' => [['name' => 'Warna', 'value' => 'Biru']],
            'seller_sku' => 'INT-100-BIRU', 'prices' => ['agni' => 10000],
            'initial_stock' => 0,
        ])->assertConflict();

        $this->assertDatabaseCount('mobile_variant_runs', 0);
    }

    public function test_active_deletion_blocks_legacy_shopee_source_write(): void
    {
        $this->reserveDeletion();

        try {
            MobileVariantInterlock::assertLegacyStartAvailable('100');
            $this->fail('Legacy Shopee write was admitted during deletion.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    public function test_active_deletion_blocks_source_mutations_but_not_other_products(): void
    {
        $this->reserveDeletion();

        MobileVariantInterlock::assertSourceAvailable('101');
        try {
            MobileVariantInterlock::assertSourceAvailable('100');
            $this->fail('Source mutation was admitted during deletion.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    public function test_only_the_owning_deletion_run_can_pass_its_source_guard(): void
    {
        $runId = $this->reserveDeletion();

        MobileVariantInterlock::assertDeletionOwner('100', $runId);
        try {
            MobileVariantInterlock::assertDeletionOwner('100', (string) Str::uuid());
            $this->fail('Another deletion run passed the source guard.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    public function test_active_deletion_blocks_a_linked_gita_target_write(): void
    {
        $this->reserveDeletion();
        foreach ([
            ['shopee-agnishopbjm', '100', '201'],
            ['shopee-gitacollectionbjm', '200', '301'],
        ] as [$account, $product, $variant]) {
            DB::table('marketplace_listings')->insert([
                'stock_master_id' => 7,
                'account_key' => $account,
                'channel' => 'shopee',
                'remote_product_id' => $product,
                'remote_variant_id' => $variant,
                'remote_identity_hash' => hash('sha256', $account.'|'.$product.'|'.$variant),
                'seller_sku' => 'INT-100-PELANGI',
                'is_active' => DB::raw('TRUE'),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        MobileVariantInterlock::assertTargetAvailable('shopee-gitacollectionbjm', '201');
        try {
            MobileVariantInterlock::assertTargetAvailable('shopee-gitacollectionbjm', '200');
            $this->fail('Linked Gita target write was admitted during deletion.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    private function reserveDeletion(): string
    {
        $runId = (string) Str::uuid();
        DB::table('mobile_variant_deletion_runs')->insert([
            'id' => $runId, 'request_key' => (string) Str::uuid(),
            'source_product_id' => '100', 'source_variant_id' => '201',
            'status' => 'running', 'phase' => 'gita', 'state' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('mobile_variant_guards')->insert([
            'source_product_id' => '100', 'delete_run_id' => $runId,
        ]);
        return $runId;
    }
}
