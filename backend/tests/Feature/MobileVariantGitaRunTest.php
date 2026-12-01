<?php

namespace Tests\Feature;

use App\Services\MobileVariantRunService;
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
    public static function cases(): array
    {
        return [['skip'], ['blocked'], ['add'], ['edit']];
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
        $product = $action === 'skip' ? null : '400';
        $values = [['name' => 'Color', 'value' => 'Blue']];
        $draft = ['request_key' => (string) Str::uuid(), 'operation' => 'edit', 'source_product_id' => '100',
            'source_variant_id' => '202', 'seller_sku' => 'NEW', 'prices' => ['agni' => 50, 'gita' => 80],
            'variation_values' => $values];
        $runner = app(MobileVariantRunService::class);
        if ($action === 'add') {
            Storage::fake('local');
            $image = UploadedFile::fake()->image('gita.png', 300, 300);
            $bytes = file_get_contents($image->getRealPath());
            $draft['images']['gita'] = app(MobileVariantImages::class)->store($image, $draft['request_key'])['asset_id'];
        }
        $id = $runner->start($draft)['run_id'];
        $source = ['account_key' => $agni, 'shop_id' => '11', 'product_id' => '100', 'variant_id' => '202',
            'action' => 'edit', 'status' => 'verified', 'seller_sku' => 'NEW'];
        $target = ['account_key' => $gita, 'shop_id' => '12', 'product_id' => $product, 'variant_id' => $variant,
            'action' => $action === 'blocked' ? 'add' : $action, 'reason' => null];
        $pin = array_diff_key($source, ['status' => null, 'seller_sku' => null]) + ['variant' => ['seller_sku' => 'OLD']];
        foreach ([$source, ...($variant ? [$target] : [])] as $row) {
            DB::table('marketplace_listings')->insert(['account_key' => $row['account_key'], 'stock_master_id' => $stock,
                'channel' => 'shopee', 'remote_product_id' => $row['product_id'], 'remote_variant_id' => $row['variant_id'],
                'remote_identity_hash' => hash('sha256', $row['account_key']), 'seller_sku' => 'NEW', 'is_active' => true]);
        }
        $state = ['input' => $draft, 'source_pin' => $pin, 'source_fingerprint' => hash('sha256', json_encode($pin)),
            'plan' => ['source' => $source, 'source_variant' => $pin['variant'], 'accounts' => [$agni => $source, $gita => $target]]];
        DB::table('mobile_variant_runs')->where('id', $id)->update(['phase' => 'gita_preparing', 'stock_master_id' => $stock,
            'state' => json_encode($state)]);
        $gateway = $this->createMock(MobileVariantShopeeGateway::class);
        $this->app->instance(MobileVariantShopeeGateway::class, $gateway);
        $gateway->method('snapshot')->willReturn(['shop_id' => '12', 'product_id' => $action === 'blocked' ? '401' : $product,
            'sku_owners' => [], 'variants' => $variant ? [['id' => $variant, 'seller_sku' => 'OLD', 'variation_values' => $values]] : []]);
        if (in_array($action, ['edit', 'add'], true)) {
            if ($action === 'add') {
                $gateway->expects($this->once())->method('upload')->with($gita, ['bytes' => $bytes])->willReturn('gita-image');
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
        $this->assertSame(match ($action) {'skip' => 'skipped', 'blocked' => 'blocked', default => 'verified'}, $result['accounts'][$gita]['status']);
        $this->assertSame(isset($kind), $sawUnknown);
        $this->assertSame($source, $result['accounts'][$agni]);
        $this->assertDatabaseCount('mobile_variant_attempts', isset($kind) ? 1 : 0);
        $this->assertDatabaseCount('marketplace_listings', isset($kind) ? 2 : 1);
    }
}
