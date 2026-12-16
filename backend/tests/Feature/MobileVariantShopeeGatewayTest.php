<?php

namespace Tests\Feature;

use App\Services\MarketplaceStockMirrorTransport;
use App\Services\MobileVariantIncompleteRead;
use App\Services\MobileVariantShopeeGateway;
use App\Services\StockHubAgniSkuRejected;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MobileVariantShopeeGatewayTest extends TestCase
{
    private int $attempts = 0;

    private ?\Closure $changeReadback = null;

    private ?string $otherProductSku = null;

    private ?array $catalogPage = null;

    private ?\Closure $duringCatalogScan = null;

    public static function changedModelFields(): array
    {
        return [
            ['update_model', 'model_sku', 'EXTERNAL'],
            ['update_model', 'weight', 0.8],
            ['update_model', 'dimension.package_width', 14],
            ['update_price', 'price_info.0.original_price', 65000],
            ['update_stock', 'stock_info_v2.seller_stock.0.stock', 9],
            ['update_stock', 'stock_info_v2.seller_stock.0.location_id', 'OTHER'],
        ];
    }

    #[DataProvider('changedModelFields')]
    public function test_edit_preflight_blocks_changed_fields(string $kind, string $field, mixed $external): void
    {
        $account = 'shopee-agnishopbjm';
        $gateway = $this->gateway();
        $draft = array_replace($this->draft(), ['operation' => 'edit', 'source_variant_id' => '101', 'stock' => 7,
            'sku_weight' => ['value' => 500, 'unit' => 'GRAM'],
            'sku_dimensions' => ['length' => 20, 'width' => 12, 'height' => 8, 'unit' => 'CENTIMETER']]);
        $plan = $gateway->prepare($account, $draft, $this->identity('101'));
        $this->changeReadback = function (&$tiers, &$models) use ($field, $external) {
            data_set($models[0], $field, $external);
        };

        try {
            $gateway->submit($account, $plan + ['kind' => $kind]);
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('berubah', $exception->getMessage());
        }
        $this->assertSame(0, $this->attempts);
    }

    public function test_preflight_checks_new_sku_owner_on_another_product(): void
    {
        $account = 'shopee-agnishopbjm';
        $gateway = $this->gateway();
        $plan = $gateway->prepare($account, $this->draft(), $this->identity());
        $this->otherProductSku = 'NEW';

        try {
            $gateway->submit($account, $plan + ['kind' => 'update_tier_variation']);
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('SKU', $exception->getMessage());
        }
        $this->assertSame(0, $this->attempts);
    }

    public function test_preflight_reads_the_affected_price_after_the_account_scan(): void
    {
        $account = 'shopee-agnishopbjm';
        $gateway = $this->gateway();
        $draft = array_replace($this->draft(), ['operation' => 'edit', 'source_variant_id' => '101']);
        $plan = $gateway->prepare($account, $draft, $this->identity('101'));
        $this->duringCatalogScan = function () {
            $this->changeReadback = function (&$tiers, &$models) {
                $models[0]['price_info'][0]['original_price'] = 61000;
            };
        };

        try {
            $gateway->submit($account, $plan + ['kind' => 'update_price']);
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('berubah', $exception->getMessage());
        }
        $this->assertSame(0, $this->attempts);
    }

    public function test_final_verification_refuses_new_account_sku_collision(): void
    {
        $account = 'shopee-agnishopbjm';
        $gateway = $this->gateway('readback');
        $plan = $gateway->prepare($account, $this->draft(), $this->identity());
        $gateway->submit($account, $plan + ['kind' => 'update_tier_variation']);
        $gateway->submit($account, $plan + ['kind' => 'add_model']);
        $this->otherProductSku = 'NEW';

        $this->assertFalse($gateway->verify($account, $plan)['verified']);
        $this->assertSame(2, $this->attempts);
    }

    public function test_gita_preflight_requires_the_pinned_source_relation_after_planning(): void
    {
        $this->withGitaListings(function () {
            $account = 'shopee-gitacollectionbjm';
            $gateway = $this->gateway('verified-source');
            $draft = $this->draft() + ['verified_source' => ['shop_id' => '11', 'variant_id' => '101']];
            $plan = $gateway->prepare($account, $draft, ['account_key' => $account, 'shop_id' => '22',
                'product_id' => '201', 'action' => 'edit', 'variant_id' => '301']);
            DB::table('marketplace_listings')->where('account_key', $account)->delete();
            try {
                $gateway->submit($account, $plan + ['kind' => 'update_price']);
            } catch (\DomainException $exception) {
                $this->assertStringContainsString('Relasi', $exception->getMessage());
            }
            $this->assertSame(0, $this->attempts);
        });
    }

    public static function sourceChanges(): array
    {
        return [['renamed'], ['options'], ['deleted']];
    }

    #[DataProvider('sourceChanges')]
    public function test_gita_write_rechecks_exact_agni_model_after_catalog_scan(string $change): void
    {
        $this->withGitaListings(function () use ($change) {
            $gita = 'shopee-gitacollectionbjm';
            $gateway = $this->gateway('verified-source');
            $draft = $this->draft() + ['verified_source' => ['shop_id' => '11', 'variant_id' => '101']];
            $identity = ['account_key' => $gita, 'shop_id' => '22', 'product_id' => '201', 'action' => 'edit', 'variant_id' => '301'];
            $plan = $gateway->prepare($gita, $draft, $identity);
            $this->duringCatalogScan = function () use ($change) {
                $this->changeReadback = function (&$tiers, &$models, $gitaRead) use ($change) {
                    if ($gitaRead) {
                        return;
                    }
                    match ($change) {
                        'renamed' => $models[0]['model_sku'] = 'EXTERNAL',
                        'options' => $tiers[0]['option_list'][0]['option'] = 'External',
                        'deleted' => $models = [],
                    };
                };
            };
            try {
                $gateway->submit($gita, $plan + ['kind' => 'update_price']);
            } catch (\DomainException $e) {
                $this->assertStringContainsString('Agni', $e->getMessage());
            }
            $this->assertSame(0, $this->attempts);
        });
    }

    public function test_standardised_tier_readback_pins_variation_id(): void
    {
        $account = 'shopee-agnishopbjm';
        $gateway = $this->gateway('standard');
        $plan = $gateway->prepare($account, $this->draft(), $this->identity());
        $gateway->submit($account, $plan + ['kind' => 'update_tier_variation']);
        foreach ([18, null, true, '17.0', '17'] as $observedId) {
            $this->changeReadback = function (&$tiers) use ($observedId) {
                if ($observedId === null) {
                    unset($tiers[0]['variation_id']);
                } else {
                    $tiers[0]['variation_id'] = $observedId;
                }
            };
            $this->assertSame($observedId === '17', $gateway->verifyMutation($account, $plan, 'update_tier_variation')['verified']);
        }
    }

    public function test_tier_readback_after_lost_response_requires_retained_model_identity(): void
    {
        $account = 'shopee-agnishopbjm';
        $gateway = $this->gateway('lost-tier');
        $plan = $gateway->prepare($account, $this->draft(), $this->identity());
        try {
            $gateway->submit($account, $plan + ['kind' => 'update_tier_variation']);
            $this->fail('Expected a lost response.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(1, $this->attempts);
        }
        $this->changeReadback = function (&$tiers, &$models) {
            $models[0]['tier_index'] = [1];
        };
        $this->assertFalse($gateway->verifyMutation($account, $plan, 'update_tier_variation')['verified']);
        $this->changeReadback = null;
        $this->assertSame(['verified' => true, 'product_id' => '100', 'variant_id' => null],
            $gateway->verifyMutation($account, $plan, 'update_tier_variation'));
        $this->assertSame(1, $this->attempts);
    }

    public function test_added_model_requires_new_id_raw_sku_and_planned_combination(): void
    {
        $account = 'shopee-agnishopbjm';
        $gateway = $this->gateway('readback');
        $plan = $gateway->prepare($account, $this->draft(), $this->identity());
        $gateway->submit($account, $plan + ['kind' => 'update_tier_variation']);
        $gateway->submit($account, $plan + ['kind' => 'add_model']);
        foreach (['missing', 'wrong-sku', 'wrong-index', 'old-id'] as $mode) {
            $this->changeReadback = function (&$tiers, &$models) use ($mode) {
                match ($mode) {
                    'missing' => array_pop($models),
                    'wrong-sku' => $models[1]['model_sku'] .= ' ',
                    'wrong-index' => [$models[0]['tier_index'], $models[1]['tier_index']] = [[1], [0]],
                    'old-id' => [$models[0]['model_id'], $models[1]['model_id']] = [303, 101],
                };
            };
            $this->assertFalse($gateway->verifyMutation($account, $plan, 'add_model')['verified'], $mode);
        }
        $this->changeReadback = null;
        $this->assertSame(['verified' => true, 'product_id' => '100', 'variant_id' => '303'],
            $gateway->verifyMutation($account, $plan, 'add_model'));
        $this->assertSame(2, $this->attempts);
    }

    public function test_edit_steps_prove_only_the_fields_sent_for_pinned_model(): void
    {
        $account = 'shopee-agnishopbjm';
        $gateway = $this->gateway();
        $draft = array_replace($this->draft(), ['operation' => 'edit', 'source_variant_id' => '101',
            'stock' => 7, 'sku_weight' => ['value' => 500, 'unit' => 'GRAM']]);
        $plan = $gateway->prepare($account, $draft, $this->identity('101'));
        foreach (['update_model', 'update_price', 'update_stock'] as $kind) {
            $this->changeReadback = null;
            $gateway->submit($account, $plan + ['kind' => $kind]);
            $this->assertFalse($gateway->verifyMutation($account, $plan, $kind)['verified']);
            $this->changeReadback = function (&$tiers, &$models) use ($kind) {
                $models[0] = array_replace($models[0], match ($kind) {
                    'update_model' => ['model_sku' => 'NEW', 'weight' => '0.50'],
                    'update_price' => ['price_info' => [['original_price' => 70000]]],
                    'update_stock' => ['stock_info_v2' => ['seller_stock' => [['stock' => 7]]]],
                });
            };
            $this->assertSame(['verified' => true, 'product_id' => '100', 'variant_id' => '101'],
                $gateway->verifyMutation($account, $plan, $kind));
        }
        $this->assertSame(3, $this->attempts);
    }

    public function test_signed_mutation_keeps_selected_account_and_sends_once(): void
    {
        $transport = $this->getMockBuilder(MarketplaceStockMirrorTransport::class)
            ->disableOriginalConstructor()->onlyMethods(['context'])->getMock();
        foreach (['agnishopbjm' => '11', 'gitacollectionbjm' => '22'] as $name => $id) {
            $contexts['shopee-'.$name] = [
                'shop_id' => $id, 'token' => 'token-'.$id,
                'config' => ['host' => 'https://test.invalid', 'partner_key' => 'key', 'partner_id' => 1],
            ];
        }
        $transport->method('context')->willReturnCallback(fn ($key) => $contexts[$key]);
        Http::fake(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $q);
            $this->assertSame('token-'.$q['shop_id'], $q['access_token']);
            $path = parse_url($request->url(), PHP_URL_PATH);
            $this->assertSame(hash_hmac('sha256', '1'.$path.$q['timestamp'].$q['access_token'].$q['shop_id'], 'key'), $q['sign']);
            $this->assertSame((int) $q['shop_id'], $request['item_id']);
            return Http::response(['error' => '', 'response' => []]);
        });
        foreach ($contexts as $key => $ctx) {
            foreach (['update_model','update_price','update_stock','add_model','update_tier_variation'] as $kind) {
                $send = $transport->prepareShopeeVariantMutation($key, $ctx['shop_id'], '/api/v2/product/'.$kind);
                $send(['item_id' => (int) $ctx['shop_id']]);
            }
        }
        Http::assertSentCount(10);
    }

    public function test_add_appends_option_then_submits_only_selected_mutation(): void
    {
        $gateway = $this->gateway();
        $plan = $gateway->prepare('shopee-agnishopbjm', $this->draft(), $this->identity());
        $this->assertSame(['update_tier_variation', 'add_model'], array_keys($plan['mutations']));
        $this->assertSame([['model_id' => 101, 'tier_index' => [0]]], $plan['mutations']['update_tier_variation']['model_list']);
        $this->assertSame(['option' => 'Blue', 'image' => ['image_id' => 'uploaded']], $plan['mutations']['update_tier_variation']['tier_variation'][0]['option_list'][1]);
        $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'update_tier_variation']);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
        $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'add_model']);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/add_model')
            && $request['model_list'][0]['tier_index'] === [1]);
        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
        $this->assertFalse($gateway->verify('shopee-agnishopbjm', $plan)['verified']);
    }

    public function test_new_option_requires_photo_when_every_existing_color_has_photo(): void
    {
        $this->changeReadback = function (&$tiers): void {
            $tiers[0]['variation_option_list'][0]['image_id'] = 'red-image';
        };
        $draft = $this->draft();
        unset($draft['image_id']);
        try {
            $this->gateway('standard')->prepare('shopee-agnishopbjm', $draft, $this->identity(), true);
            $this->fail('New color without a photo was accepted');
        } catch (\App\Services\MobileVariantCorrectionRequired $e) {
            $this->assertSame(['images.agni'], $e->fields);
        }
        $this->assertSame(0, $this->attempts);
    }

    public function test_edit_pins_model_and_keeps_price_and_stock_independent(): void
    {
        $gateway = $this->gateway();
        $draft = array_replace($this->draft(), [
            'operation' => 'edit', 'source_variant_id' => '101', 'stock' => 7,
            'sku_weight' => ['value' => '500', 'unit' => 'GRAM'],
            'sku_dimensions' => ['length' => 20, 'width' => 12, 'height' => 8, 'unit' => 'CENTIMETER'],
        ]);
        $plan = $gateway->prepare('shopee-agnishopbjm', $draft, $this->identity('101'));
        $this->assertSame(['update_tier_variation', 'update_model', 'update_price', 'update_stock'], array_keys($plan['mutations']));
        $this->assertSame(['model_id' => 101, 'tier_index' => [1]], $plan['mutations']['update_tier_variation']['model_list'][0]);
        $this->assertSame('NEW', $plan['mutations']['update_model']['model'][0]['model_sku']);
        $this->assertSame(0.5, $plan['mutations']['update_model']['model'][0]['weight']);
        $this->assertSame(20, $plan['mutations']['update_model']['model'][0]['dimension']['package_length']);
        $this->assertSame([['model_id' => 101, 'original_price' => 70000]], $plan['mutations']['update_price']['price_list']);
        $this->assertSame([['model_id' => 101, 'seller_stock' => [['stock' => 7]]]], $plan['mutations']['update_stock']['stock_list']);
        $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'update_price']);
        $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'update_stock']);
        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    public function test_add_cannot_submit_before_option_is_observed(): void
    {
        $gateway = $this->gateway();
        $plan = $gateway->prepare('shopee-agnishopbjm', $this->draft(), $this->identity());
        try {
            $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'add_model']);
            $this->fail('A stale tier index could write the wrong combination.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('Opsi', $exception->getMessage());
        }
        $this->assertCount(0, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    public function test_edit_shared_option_keeps_other_models_unchanged(): void
    {
        $gateway = $this->gateway('shared');
        $draft = array_replace($this->draft(), [
            'operation' => 'edit', 'source_variant_id' => '101',
            'variation_values' => [['name' => 'Color', 'value' => 'Blue'], ['name' => 'Size', 'value' => 'S']],
        ]);
        $plan = $gateway->prepare('shopee-agnishopbjm', $draft, $this->identity('101'));
        $tier = $plan['mutations']['update_tier_variation'];
        $this->assertSame(['option' => 'Red'], $tier['tier_variation'][0]['option_list'][0]);
        $this->assertSame([['model_id' => 101, 'tier_index' => [1, 0]], ['model_id' => 102, 'tier_index' => [0, 1]]], $tier['model_list']);
    }

    public function test_tier_preflight_accepts_reordered_unchanged_models(): void
    {
        $gateway = $this->gateway('shared');
        $draft = array_replace($this->draft(), [
            'operation' => 'edit', 'source_variant_id' => '101',
            'variation_values' => [['name' => 'Color', 'value' => 'Blue'], ['name' => 'Size', 'value' => 'S']],
        ]);
        $plan = $gateway->prepare('shopee-agnishopbjm', $draft, $this->identity('101'));
        $this->changeReadback = function (&$tiers, &$models) { $models = array_reverse($models); };

        $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'update_tier_variation']);

        $this->assertSame(1, $this->attempts);
    }

    public function test_agni_tier_definitions_return_live_names_and_edit_values(): void
    {
        $gateway = $this->gateway('shared');

        $this->assertSame([
            'tiers' => [['name' => 'Color'], ['name' => 'Size']],
            'variants' => ['101' => [['name' => 'Color', 'value' => 'Red'], ['name' => 'Size', 'value' => 'S']],
                '102' => [['name' => 'Color', 'value' => 'Red'], ['name' => 'Size', 'value' => 'M']]],
            'model_defaults' => null,
        ], $gateway->tierDefinitions('100'));
        $this->assertSame(0, $this->attempts);
    }

    public function test_uniform_agni_models_recommend_their_exact_price_and_gram_weight_without_posting(): void
    {
        $this->changeReadback = function (&$tiers, &$models) {
            $tiers[1]['option_list'] = array_map(fn ($n) => ['option' => (string) $n], range(1, 6));
            $models = array_map(fn ($n) => [
                'model_id' => 100 + $n, 'model_sku' => 'SKU-'.$n, 'tier_index' => [0, $n - 1],
                'price_info' => [['original_price' => 9999]], 'weight' => '0.08',
            ], range(1, 6));
        };
        $result = $this->gateway('shared')->tierDefinitions('100');

        $this->assertSame(['price' => 9999, 'sku_weight' => ['value' => '80', 'unit' => 'GRAM'],
            'source_count' => 6], $result['model_defaults'] ?? null);
        $this->assertCount(6, $result['variants']);
        $this->assertSame(0, $this->attempts);
    }

    public function test_mixed_or_invalid_sibling_values_require_manual_entry(): void
    {
        foreach (['mixed_price', 'mixed_weight', 'missing_weight', 'invalid_price', 'empty'] as $case) {
            $this->changeReadback = function (&$tiers, &$models) use ($case) {
                foreach ($models as &$model) {
                    $model['weight'] = '0.08';
                }
                if ($case === 'mixed_price') $models[1]['price_info'] = [['original_price' => 10000]];
                if ($case === 'mixed_weight') $models[1]['weight'] = '0.1';
                if ($case === 'missing_weight') unset($models[1]['weight']);
                if ($case === 'invalid_price') $models[1]['price_info'] = [['original_price' => 0]];
                if ($case === 'empty') $models = [];
            };
            $this->assertNull($this->gateway('shared')->tierDefinitions('100')['model_defaults'] ?? null, $case);
        }
        $this->assertSame(0, $this->attempts);
    }

    public function test_tier_preflight_rejects_changed_planned_model_after_reordering(): void
    {
        $gateway = $this->gateway('shared');
        $draft = array_replace($this->draft(), [
            'operation' => 'edit', 'source_variant_id' => '101',
            'variation_values' => [['name' => 'Color', 'value' => 'Blue'], ['name' => 'Size', 'value' => 'S']],
        ]);
        $plan = $gateway->prepare('shopee-agnishopbjm', $draft, $this->identity('101'));
        $plan['mutations']['update_tier_variation']['model_list'][1]['tier_index'] = [1, 1];
        $this->changeReadback = function (&$tiers, &$models) { $models = array_reverse($models); };

        $this->expectException(\DomainException::class);
        try {
            $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'update_tier_variation']);
        } finally {
            $this->assertSame(0, $this->attempts);
        }
    }

    public function test_submit_rejects_model_id_outside_the_pinned_plan(): void
    {
        $gateway = $this->gateway();
        $draft = array_replace($this->draft(), ['operation' => 'edit', 'source_variant_id' => '101']);
        $plan = $gateway->prepare('shopee-agnishopbjm', $draft, $this->identity('101'));
        $plan['mutations']['update_price']['price_list'][0]['model_id'] = 301;
        try {
            $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'update_price']);
            $this->fail('A foreign model ID was accepted.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('model', $exception->getMessage());
        }
        $this->assertCount(0, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    public function test_add_verifies_exact_model_readback(): void
    {
        $gateway = $this->gateway('readback');
        $plan = $gateway->prepare('shopee-agnishopbjm', $this->draft(), $this->identity());
        $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'update_tier_variation']);
        $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'add_model']);
        $this->assertSame(['verified' => true, 'product_id' => '100', 'variant_id' => '303', 'seller_sku' => 'NEW'],
            $gateway->verify('shopee-agnishopbjm', $plan));
        $this->assertFalse($gateway->verify('shopee-agnishopbjm', array_replace($plan, ['price' => 1]))['verified']);
    }

    public function test_verify_rejects_trailing_whitespace_in_remote_sku(): void
    {
        $gateway = $this->gateway('whitespace');
        $plan = $gateway->prepare('shopee-agnishopbjm', $this->draft(), $this->identity());
        $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'update_tier_variation']);
        $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'add_model']);
        $this->assertFalse($gateway->verify('shopee-agnishopbjm', $plan)['verified']);
    }

    public function test_short_gita_catalog_cannot_establish_missing_parent(): void
    {
        $this->withGitaListings(function () {
            $gateway = $this->gateway('short');
            $this->expectException(MobileVariantIncompleteRead::class);
            $gateway->snapshot('shopee-gitacollectionbjm', $this->draft());
        }, link: false);
    }

    public function test_expired_catalog_stops_before_requesting_another_status(): void
    {
        $gateway = $this->gateway('slow-page');
        $this->expectExceptionMessage(\App\Services\MobileVariantScanBudget::EXHAUSTED);
        try {
            $gateway->snapshot('shopee-agnishopbjm', $this->draft(), new \App\Services\MobileVariantScanBudget());
        } finally {
            $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), '/get_item_list')));
        }
    }

    public static function paginationEvidence(): array
    {
        return [
            'no fields' => [[], true],
            'missing rows' => [['total_count' => 2, 'has_next_page' => false], true],
            'missing next flag' => [['total_count' => 1, 'item' => [['item_id' => 201]]], true],
            'missing item ID' => [['total_count' => 1, 'has_next_page' => false, 'item' => [[]]], true],
            'missing offset' => [['total_count' => 2, 'has_next_page' => true, 'item' => [['item_id' => 201]]], true],
            'empty nonterminal page' => [['total_count' => 2, 'has_next_page' => true, 'item' => [], 'next_offset' => 1], true],
            'invalid ID with missing total' => [['item' => [['item_id' => 0]]], false],
            'invalid row with missing total' => [['item' => [false]], false],
            'duplicate with missing total' => [['item' => [['item_id' => 201], ['item_id' => 201]]], false],
            'explicit null list' => [['item' => null], false],
            'invalid flag' => [['has_next_page' => 0], false],
            'invalid count' => [['total_count' => -1], false],
            'overcount' => [['total_count' => 0, 'has_next_page' => false, 'item' => [['item_id' => 201]]], false],
            'nonadvancing offset' => [['total_count' => 2, 'has_next_page' => true, 'item' => [['item_id' => 201]], 'next_offset' => 0], false],
        ];
    }

    #[DataProvider('paginationEvidence')]
    public function test_catalog_page_classifies_missing_and_malformed_evidence(array $page, bool $incomplete): void
    {
        $this->catalogPage = $page;
        $gateway = $this->gateway();
        try {
            $gateway->snapshot('shopee-agnishopbjm', $this->draft());
            $this->fail('An incomplete or malformed catalog was accepted.');
        } catch (\DomainException $exception) {
            $this->assertSame($incomplete, $exception instanceof MobileVariantIncompleteRead);
        }
        $this->assertSame(0, $this->attempts);
    }

    public function test_snapshot_rejects_selected_tierless_gita_parent(): void
    {
        $this->withGitaListings(function () {
            $gateway = $this->gateway('tierless');
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('Tier variasi Shopee tidak sesuai.');
            $gateway->snapshot('shopee-gitacollectionbjm', $this->draft());
        });
    }

    public function test_gita_discovers_inactive_parent_using_only_gita_catalog_requests(): void
    {
        $this->withGitaListings(function () {
            $gateway = $this->gateway();
            $snapshot = $gateway->snapshot('shopee-gitacollectionbjm', $this->draft());
            $this->assertSame('22', $snapshot['shop_id']);
            $this->assertSame('201', $snapshot['product_id']);
            $this->assertSame([['product_id' => '201', 'variant_id' => '301', 'seller_sku' => 'OLD']], $snapshot['sku_owners']);
            $this->assertCount(6, Http::recorded(fn (Request $request) => str_contains($request->url(), '/get_item_list')));
        });
    }

    public function test_gita_selects_active_related_product_when_deleted_copy_has_same_parent_sku(): void
    {
        $this->withGitaListings(function () {
            $snapshot = $this->gateway('active-and-deleted-copy')
                ->snapshot('shopee-gitacollectionbjm', $this->draft());

            $this->assertSame('202', $snapshot['product_id']);
            $this->assertContains(['product_id' => '201', 'variant_id' => '0', 'seller_sku' => 'P100'], $snapshot['sku_owners']);
            $this->assertSame(0, $this->attempts);
        }, false);
    }

    public function test_catalog_counts_all_pages_and_keeps_unrelated_tierless_sku_owner(): void
    {
        $this->withGitaListings(function () {
            $gateway = $this->gateway('paged');
            $snapshot = $gateway->snapshot('shopee-gitacollectionbjm', $this->draft());
            $this->assertSame('201', $snapshot['product_id']);
            $this->assertContains(['product_id' => '202', 'variant_id' => '0', 'seller_sku' => 'PARENT-ONLY'], $snapshot['sku_owners']);
        });
    }

    public function test_mobile_deletion_cannot_prove_a_historical_gita_link_absent_without_shop_provenance(): void
    {
        $this->withGitaListings(function () {
            $gateway = $this->gateway('empty-gita');
            $this->app->instance(MobileVariantShopeeGateway::class, $gateway);

            $this->expectExceptionMessage('Relasi produk Gita tidak pasti.');
            app(\App\Services\MobileVariantDeletionGateway::class)->snapshot('shopee-gitacollectionbjm', '100');
        });
    }

    public function test_mobile_deletion_does_not_accept_a_replacement_for_a_deleted_linked_gita_parent(): void
    {
        $this->withGitaListings(function () {
            $this->app->instance(MobileVariantShopeeGateway::class, $this->gateway('active-and-deleted-copy'));

            $this->expectExceptionMessage('Relasi produk Gita tidak pasti.');
            app(\App\Services\MobileVariantDeletionGateway::class)->snapshot('shopee-gitacollectionbjm', '100');
        });
    }

    private function withGitaListings(callable $check, bool $link = true): void
    {
        Schema::create('marketplace_listings', function ($table) {
            $table->unsignedBigInteger('stock_master_id');
            $table->string('account_key');
            $table->string('remote_product_id');
        });
        try {
            if ($link) {
                DB::table('marketplace_listings')->insert([
                    ['stock_master_id' => 12, 'account_key' => 'shopee-agnishopbjm', 'remote_product_id' => '100'],
                    ['stock_master_id' => 12, 'account_key' => 'shopee-gitacollectionbjm', 'remote_product_id' => '201'],
                ]);
            }
            $check();
        } finally {
            Schema::drop('marketplace_listings');
        }
    }

    public function test_explicit_rejection_sends_once(): void
    {
        $this->assertFailedMutationSendsOnce('reject');
    }

    public function test_shopee_rejection_keeps_safe_error_code_and_mutation_name(): void
    {
        $gateway = $this->gateway('reject');
        $plan = $gateway->prepare('shopee-agnishopbjm', $this->draft(), $this->identity());

        try {
            $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'update_tier_variation']);
            $this->fail('Expected Shopee rejection.');
        } catch (StockHubAgniSkuRejected $exception) {
            $this->assertStringContainsString('update_tier_variation', $exception->getMessage());
            $this->assertStringContainsString('product.invalid', $exception->getMessage());
            $this->assertStringContainsString('HTTP 400', $exception->getMessage());
            $this->assertStringNotContainsString('token-', $exception->getMessage());
        }
    }

    public function test_connection_timeout_sends_once(): void
    {
        $this->assertFailedMutationSendsOnce('timeout');
    }

    private function assertFailedMutationSendsOnce(string $mode): void
    {
        $gateway = $this->gateway($mode);
        $plan = $gateway->prepare('shopee-agnishopbjm', $this->draft(), $this->identity());
        try {
            $gateway->submit('shopee-agnishopbjm', $plan + ['kind' => 'update_tier_variation']);
            $this->fail('Expected mutation failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($mode === 'reject', $exception instanceof StockHubAgniSkuRejected);
            $this->assertStringNotContainsString('agni-token', $exception->getMessage());
        }
        $this->assertSame(1, $this->attempts);
    }

    public function test_deleted_option_cleanup_reindexes_only_unused_target_and_never_reposts(): void
    {
        $gateway = $this->gateway('standard');
        $identity = new \App\Services\MobileVariantDeletionIdentity();
        $models = [];
        $this->changeReadback = function (&$tiers, &$rows) use (&$models) {
            $options = &$tiers[0]['variation_option_list'];
            $options = [['variation_option_name' => 'Other', 'variation_option_id' => 30], $options[0]];
            if (!$this->attempts) array_splice($options, 1, 0, [['variation_option_name' => 'Gone', 'variation_option_id' => 0]]);
            $rows[0]['tier_index'] = [$this->attempts ? 1 : 2];
            $models = $rows;
        };
        $gateway->tierDefinitions('100');
        $pin = ['account_key' => 'shopee-agnishopbjm', 'shop_id' => '11', 'product_id' => '100', 'variant_id' => '102',
            'target' => ['id' => '102', 'seller_sku' => 'GONE', 'variation_values' => [['name' => 'Color', 'value' => 'Gone']]],
            'contract' => $identity->fingerprint($models),
            'survivor_fingerprint' => $identity->fingerprint([['id' => '101', 'seller_sku' => 'OLD',
                'variation_values' => [['name' => 'Color', 'value' => 'Red']]]])];
        $receipt = null;
        $record = function ($data) use (&$receipt) {
            $this->assertSame(0, $this->attempts);
            $receipt = $data;
        };
        $this->assertTrue($gateway->cleanupDeletedOptions($pin, null, $record));
        $this->assertNotNull($receipt);
        $this->assertTrue($gateway->cleanupDeletedOptions($pin, $receipt, $record));
        $this->assertSame(1, $this->attempts);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && array_column($request['standardise_tier_variation'][0]['variation_option_list'], 'variation_option_name') === ['Other', 'Red']
            && $request['model_list'] === [['model_id' => 101, 'tier_index' => [1]]]);
    }

    public function test_deleted_options_still_used_by_other_models_are_kept(): void
    {
        $gateway = $this->gateway('shared');
        $identity = new \App\Services\MobileVariantDeletionIdentity();
        $models = [];
        $this->changeReadback = function (&$tiers, &$rows) use (&$models) { $models = $rows; };
        $gateway->tierDefinitions('100');
        $variants = array_map(fn ($row) => ['id' => (string) $row['model_id'], 'seller_sku' => $row['model_sku'],
            'variation_values' => [['name' => 'Color', 'value' => 'Red'], ['name' => 'Size', 'value' => $row['tier_index'][1] ? 'M' : 'S']]], $models);
        $pin = ['account_key' => 'shopee-agnishopbjm', 'shop_id' => '11', 'product_id' => '100', 'variant_id' => '103',
            'target' => ['id' => '103', 'seller_sku' => 'GONE', 'variation_values' => [['name' => 'Color', 'value' => 'Red'], ['name' => 'Size', 'value' => 'L']]],
            'contract' => $identity->fingerprint($models), 'survivor_fingerprint' => $identity->fingerprint($variants)];
        $this->assertTrue($gateway->cleanupDeletedOptions($pin, null, fn () => $this->fail('Shared option removed')));
        $this->assertSame(0, $this->attempts);
    }

    private function gateway(string $mode = 'normal'): MobileVariantShopeeGateway
    {
        $transport = $this->getMockBuilder(MarketplaceStockMirrorTransport::class)
            ->disableOriginalConstructor()->onlyMethods(['context'])->getMock();
        $transport->method('context')->willReturnCallback(fn ($key) => [
            'shop_id' => $key === 'shopee-agnishopbjm' ? '11' : '22',
            'token' => $key === 'shopee-agnishopbjm' ? 'agni-token' : 'gita-token',
            'config' => ['host' => 'https://test.invalid', 'partner_key' => 'key', 'partner_id' => 1],
        ]);
        $blue = false;
        $added = null;
        Http::fake(function (Request $request) use (&$blue, &$added, $mode) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $gita = $query['shop_id'] === '22';
            $this->assertSame($gita ? 'gita-token' : 'agni-token', $query['access_token']);
            $kind = basename(parse_url($request->url(), PHP_URL_PATH));
            if ($kind === 'get_item_list' && $this->duringCatalogScan !== null) {
                ($this->duringCatalogScan)();
            }
            if ($request->method() === 'POST') {
                $this->attempts++;
                if ($mode === 'reject') {
                    return Http::response(['error' => 'product.invalid', 'response' => []], 400);
                }
                if ($mode === 'timeout') {
                    return (Http::failedConnection('cURL error 28: timed out using agni-token'))($request);
                }
                if ($kind === 'update_tier_variation') {
                    $blue = true;
                    if ($mode === 'lost-tier') {
                        return (Http::failedConnection('timed out'))($request);
                    }
                }
                if ($kind === 'add_model' && in_array($mode, ['readback', 'whitespace'], true)) {
                    $model = $request['model_list'][0];
                    $added = ['model_id' => 303, 'model_sku' => $model['model_sku'].($mode === 'whitespace' ? ' ' : ''), 'tier_index' => $model['tier_index'],
                        'price_info' => [['original_price' => $model['original_price']]],
                        'stock_info_v2' => ['seller_stock' => $model['seller_stock']]];
                }
            }
            $tiers = [['name' => 'Color', 'option_list' => $blue
                ? [['option' => 'Red'], ['option' => 'Blue', 'image' => ['image_id' => 'uploaded']]]
                : [['option' => 'Red']]]];
            $models = [['model_id' => $gita ? 301 : 101, 'model_sku' => 'OLD', 'tier_index' => [0],
                'price_info' => [['original_price' => 50000]], 'stock_info_v2' => ['seller_stock' => [['stock' => 5]]]]];
            if ($mode === 'shared') {
                $tiers[] = ['name' => 'Size', 'option_list' => [['option' => 'S'], ['option' => 'M']]];
                $models[0]['tier_index'] = [0, 0];
                $models[] = ['model_id' => 102, 'model_sku' => 'OTHER', 'tier_index' => [0, 1]];
            }
            if ($added !== null) {
                $models[] = $added;
            }
            if ($mode === 'standard') {
                $options = [['variation_option_name' => 'Red', 'variation_option_id' => 31]];
                if ($blue) {
                    $options[] = ['variation_option_name' => 'Blue', 'variation_option_id' => 32, 'image_id' => 'uploaded'];
                }
                $tiers = [['variation_id' => 17, 'variation_name' => 'Color', 'variation_option_list' => $options]];
            }
            if ($mode === 'verified-source' && ! $gita) {
                $tiers[0]['option_list'][0]['option'] = 'Blue';
                $models[0]['model_sku'] = 'NEW';
            }
            if ($kind === 'get_model_list' && $this->changeReadback !== null) {
                ($this->changeReadback)($tiers, $models, $gita);
            }
            $catalog = ['item' => $mode === 'short' ? [] : [['item_id' => 201]], 'total_count' => 1, 'has_next_page' => false];
            if ($mode === 'empty-gita' && $gita) {
                $catalog = ['item' => [], 'total_count' => 0, 'has_next_page' => false];
            }
            if ($mode === 'active-and-deleted-copy' && $kind === 'get_item_list') {
                $catalog = match ($query['item_status']) {
                    'NORMAL' => ['item' => [['item_id' => 202]], 'total_count' => 1, 'has_next_page' => false],
                    'SELLER_DELETE' => ['item' => [['item_id' => 201]], 'total_count' => 1, 'has_next_page' => false],
                    default => ['total_count' => 0, 'has_next_page' => false],
                };
            }
            if ($mode === 'slow-page' && $kind === 'get_item_list') {
                $this->travel(181)->seconds();
            }
            if ($mode === 'paged' && $kind === 'get_item_list') {
                $catalog = $query['offset'] === '0'
                    ? ['item' => [['item_id' => 201]], 'total_count' => 2, 'has_next_page' => true, 'next_offset' => 1]
                    : ['item' => [['item_id' => 202]], 'total_count' => 2, 'has_next_page' => false];
            }
            $otherAgni = ! $gita && ($query['item_id_list'] ?? null) === '222';
            $unrelated = $gita && ($query['item_id_list'] ?? null) === '202';

            return Http::response(['error' => '', 'response' => match ($kind) {
                'get_item_list' => $this->catalogPage ?? ($gita && ($query['item_status'] === 'UNLIST' || $mode === 'active-and-deleted-copy')
                    ? $catalog
                    : (! $gita && $query['item_status'] === 'NORMAL' && $this->otherProductSku !== null
                        ? ['item' => [['item_id' => 100], ['item_id' => 222]], 'total_count' => 2, 'has_next_page' => false]
                        : ['total_count' => 0, 'has_next_page' => false])),
                'get_item_base_info' => ['item_list' => [['item_id' => (int) $query['item_id_list'],
                    'item_name' => $unrelated || $otherAgni ? 'Unrelated' : 'Catalog',
                    'item_sku' => $mode === 'active-and-deleted-copy' ? 'P100'
                        : ($otherAgni ? $this->otherProductSku : ($unrelated ? 'PARENT-ONLY' : '')),
                    'item_status' => $mode === 'active-and-deleted-copy' && $gita && ($query['item_id_list'] ?? null) === '201'
                        ? 'SELLER_DELETE' : 'NORMAL',
                    'has_model' => ! $otherAgni && (! $unrelated || $mode === 'active-and-deleted-copy')
                        && ! ($gita && $mode === 'tierless')]]],
                'get_model_list' => [($mode === 'standard' ? 'standardise_tier_variation' : 'tier_variation') => $tiers, 'model' => $models],
                default => [],
            }]);
        });

        return new MobileVariantShopeeGateway($transport);
    }

    private function draft(): array
    {
        return [
            'operation' => 'add', 'source_product_id' => '100', 'seller_sku' => 'NEW',
            'variation_values' => [['name' => 'Color', 'value' => 'Blue']], 'prices' => ['agni' => 70000],
            'initial_stock' => 4, 'image_id' => 'uploaded',
        ];
    }

    private function identity(?string $model = null): array
    {
        return [
            'account_key' => 'shopee-agnishopbjm', 'shop_id' => '11', 'product_id' => '100',
            'variant_id' => $model, 'action' => $model === null ? 'add' : 'edit',
        ];
    }
}
