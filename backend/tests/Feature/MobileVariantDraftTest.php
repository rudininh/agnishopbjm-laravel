<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileVariantDraftTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/mobile/variant-runs';

    public function test_draft_replays_equivalent_input_and_rejects_changed_input(): void
    {
        $this->actingAs(User::factory()->create());
        $input = $this->input();
        $first = $this->postJson(self::URL, $input)->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.phase', 'prepare')
            ->assertJsonPath('data.required_fields', [])
            ->assertJsonPath('data.accounts', [])
            ->json('data.run_id');

        $equivalent = [...$input, 'seller_sku' => ' RED-S ', 'prices' => ['tiktok' => '12000', 'gita' => 11000, 'agni' => 10000]];
        $this->postJson(self::URL, $equivalent)->assertOk()->assertJsonPath('data.run_id', $first);
        $this->postJson(self::URL, [...$input, 'seller_sku' => 'OTHER'])->assertConflict();
        $this->postJson(self::URL, [...$input, 'source_product_id' => '456'])->assertConflict();
        $this->assertDatabaseCount('mobile_variant_runs', 1);
        $this->assertDatabaseHas('mobile_variant_guards', ['source_product_id' => '123', 'run_id' => $first]);
        $state = json_decode(DB::table('mobile_variant_runs')->where('id', $first)->value('state'), true);
        $this->assertSame(['shopee-agnishopbjm', 'shopee-gitacollectionbjm', 'tiktok-agnishopbjm'], $state['account_keys']);
    }

    public function test_product_guard_admits_only_one_active_draft(): void
    {
        $this->actingAs(User::factory()->create());
        $this->postJson(self::URL, $this->input())->assertOk();
        $this->postJson(self::URL, $this->input())->assertConflict();
        $this->assertDatabaseCount('mobile_variant_runs', 1);
    }

    public function test_draft_rejects_sku_above_shopee_limit_before_creating_a_run(): void
    {
        $this->actingAs(User::factory()->create());
        $this->postJson(self::URL, [...$this->input(), 'seller_sku' => str_repeat('X', 101)])
            ->assertUnprocessable()->assertJsonValidationErrors('seller_sku');
        $this->assertDatabaseCount('mobile_variant_runs', 0);
        $this->postJson(self::URL, [...$this->input(), 'seller_sku' => str_repeat('X', 100)])->assertOk();
    }

    public function test_omitted_destination_values_default_to_agni_before_hashing(): void
    {
        $this->actingAs(User::factory()->create());
        Storage::fake('local');
        $draft = $this->input();
        $stage = fn (string $name): string => $this->post('/api/mobile/variant-assets', [
            'request_key' => $draft['request_key'],
            'image' => UploadedFile::fake()->image($name, 400, 500),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.asset_id');
        $agniImage = $stage('agni.png');
        $gitaImage = $stage('gita.png');
        $input = [
            ...$draft,
            'prices' => ['agni' => 10000, 'gita' => 11000],
            'images' => ['agni' => $agniImage, 'gita' => $gitaImage],
        ];
        $runId = $this->postJson(self::URL, $input)->assertOk()->json('data.run_id');

        $this->postJson(self::URL, [
            ...$input,
            'prices' => ['agni' => 10000, 'gita' => 11000, 'tiktok' => 10000],
            'images' => ['agni' => $agniImage, 'gita' => $gitaImage, 'tiktok' => $agniImage],
        ])->assertOk()->assertJsonPath('data.run_id', $runId);
        $this->postJson(self::URL, [
            ...$input,
            'images' => [...$input['images'], 'tiktok' => null],
        ])->assertConflict();
        $state = json_decode(DB::table('mobile_variant_runs')->where('id', $runId)->value('state'), true);
        $this->assertSame(['agni' => 10000, 'gita' => 11000, 'tiktok' => 10000], $state['input']['prices']);
        $this->assertSame(['agni' => $agniImage, 'gita' => $gitaImage, 'tiktok' => $agniImage], $state['input']['images']);

        $this->postJson(self::URL, [
            ...$this->input(),
            'source_product_id' => '456',
            'prices' => ['agni' => 10000],
        ])->assertOk();
    }

    public function test_decimal_id_aliases_share_a_guard_and_recover_the_same_run(): void
    {
        $this->actingAs(User::factory()->create());
        $productId = '123456789012345678901234567890';
        $variantId = '987654321098765432109876543210';
        $input = [
            ...$this->input(),
            'operation' => 'edit',
            'source_product_id' => '00'.$productId,
            'source_variant_id' => '0'.$variantId,
        ];
        unset($input['initial_stock']);
        $draft = $this->postJson(self::URL, $input)->assertOk()->json();
        $this->getJson(self::URL.'/source/'.$productId)->assertOk()->assertExactJson($draft);
        $this->getJson(self::URL.'/source/0'.$productId)->assertOk()->assertExactJson($draft);
        $this->postJson(self::URL, [
            ...$input,
            'source_product_id' => $productId,
            'source_variant_id' => $variantId,
        ])->assertOk()->assertExactJson($draft);
        $this->postJson(self::URL, [
            ...$input,
            'request_key' => (string) Str::uuid(),
            'source_product_id' => $productId,
        ])->assertConflict();
        $this->assertSame($productId, $draft['data']['source_product_id']);
        $this->assertSame($variantId, $draft['data']['source_variant_id']);
        $this->assertDatabaseCount('mobile_variant_guards', 1);
    }

    public function test_draft_reads_and_creation_make_no_marketplace_requests(): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create());

        $this->getJson(self::URL.'/source/123')->assertOk()->assertExactJson(['data' => null]);
        $draft = $this->postJson(self::URL, $this->input())->assertOk()->json();
        $this->getJson(self::URL.'/'.$draft['data']['run_id'])->assertOk()->assertExactJson($draft);
        $this->getJson(self::URL.'/source/123')->assertOk()->assertExactJson($draft);
        $this->getJson(self::URL.'/'.Str::uuid())->assertNotFound();
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_client_cannot_supply_marketplace_account_or_target_identity(): void
    {
        $this->actingAs(User::factory()->create());
        $input = $this->input();

        foreach (['account_key', 'source_account', 'target_account', 'target_product_id', 'shop_id'] as $key) {
            $this->postJson(self::URL, [...$input, $key => 'arbitrary'])->assertUnprocessable();
        }

        $this->assertDatabaseCount('mobile_variant_runs', 0);
    }

    public function test_edit_requires_a_variant_without_initial_stock(): void
    {
        $this->actingAs(User::factory()->create());
        $input = [...$this->input(), 'operation' => 'edit'];
        $this->postJson(self::URL, $input)->assertUnprocessable();
        $input['source_variant_id'] = '789';
        $this->postJson(self::URL, $input)->assertUnprocessable();
        unset($input['initial_stock']);
        $this->postJson(self::URL, $input)->assertOk()->assertJsonPath('data.source_variant_id', '789');
    }

    public function test_draft_and_status_are_available_without_login(): void
    {
        $runId = $this->postJson(self::URL, $this->input())->assertOk()->json('data.run_id');
        $this->getJson(self::URL.'/'.$runId)->assertOk()->assertJsonPath('data.run_id', $runId);
        $this->getJson(self::URL.'/source/123')->assertOk()->assertJsonPath('data.run_id', $runId);
        $this->postJson(self::URL.'/'.$runId.'/correct', [])->assertStatus(409);
        $missing = (string) Str::uuid();
        $this->postJson(self::URL.'/'.$missing.'/step')->assertNotFound();
        $this->postJson(self::URL.'/'.$missing.'/correct', [])->assertNotFound();
        $this->postJson(self::URL.'/'.$missing.'/assets', [])->assertUnprocessable();
    }

    private function input(): array
    {
        return [
            'request_key' => (string) Str::uuid(),
            'operation' => 'add',
            'source_product_id' => '123',
            'seller_sku' => 'RED-S',
            'variation_values' => [['name' => 'Color', 'value' => 'Red']],
            'prices' => ['agni' => 10000, 'gita' => 11000, 'tiktok' => 12000],
            'initial_stock' => 0,
        ];
    }
}
