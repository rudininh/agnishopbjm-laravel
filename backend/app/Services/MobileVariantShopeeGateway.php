<?php

namespace App\Services;

use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;

class MobileVariantShopeeGateway
{
    private const AGNI = 'shopee-agnishopbjm';

    private const GITA = 'shopee-gitacollectionbjm';

    private const STATUSES = ['NORMAL', 'UNLIST', 'BANNED', 'REVIEWING', 'SELLER_DELETE', 'SHOPEE_DELETE'];

    public function __construct(private MarketplaceStockMirrorTransport $transport) {}

    public function snapshot(string $accountKey, array $draft, ?MobileVariantScanBudget $budget = null): array
    {
        $this->channel($accountKey);
        $sourceId = $this->id($draft['source_product_id']);
        $shop = $this->shop($accountKey);
        $read = $this->transport->prepareShopeeVariantRead($accountKey, $shop);

        return $this->accountSnapshot($accountKey, $shop, $sourceId, $draft['verified_source']['shop_id'] ?? null,
            $read, $budget);
    }

    public function tierDefinitions(string $productId): array
    {
        $id = $this->id($productId);
        $product = $this->product($this->transport->prepareShopeeVariantRead(self::AGNI, $this->shop(self::AGNI)), $id);
        $this->need($product['tiers'] !== [] && ! in_array($product['base']['item_status'] ?? null,
            ['SELLER_DELETE', 'SHOPEE_DELETE'], true), 'Tingkat variasi produk Agni tidak tersedia.');
        $standard = $product['tier_key'] === 'standardise_tier_variation';

        return [
            'tiers' => array_map(fn (array $tier) => ['name' => $this->tierName($tier, $standard)], $product['tiers']),
            'variants' => array_map(fn (array $variant) => $variant['variation_values'], $product['variants']),
            'model_defaults' => $this->modelDefaults($product['models']),
        ];
    }

    private function modelDefaults(array $models): ?array
    {
        if ($models === []) return null;
        $price = $grams = null;
        foreach ($models as $model) {
            $rawPrice = data_get($model, 'price_info.0.original_price');
            if (! is_int($rawPrice) && (! is_string($rawPrice) || ! ctype_digit($rawPrice))) return null;
            $currentPrice = filter_var($rawPrice, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $currentGrams = $this->weightInGrams($model['weight'] ?? null);
            if ($currentPrice === false || $currentGrams === null) return null;
            if ($price !== null && ($price !== $currentPrice || $grams !== $currentGrams)) return null;
            $price = $currentPrice;
            $grams = $currentGrams;
        }

        return ['price' => $price, 'sku_weight' => ['value' => $grams, 'unit' => 'GRAM'],
            'source_count' => count($models)];
    }

    private function weightInGrams(mixed $weight): ?string
    {
        if (! is_int($weight) && ! is_float($weight) && ! is_string($weight)) return null;
        $kilograms = (string) $weight;
        if (! preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]+))?$/D', $kilograms, $match)) return null;
        $fraction = $match[2] ?? '';
        $digits = $match[1].$fraction;
        $scale = strlen($fraction) - 3;
        if ($scale <= 0) {
            $grams = ltrim($digits.str_repeat('0', -$scale), '0');
        } else {
            $digits = str_pad($digits, $scale + 1, '0', STR_PAD_LEFT);
            $grams = ltrim(substr($digits, 0, -$scale), '0').'.'.rtrim(substr($digits, -$scale), '0');
            $grams = rtrim($grams, '.');
        }
        if ($grams === '' || $grams === '0' || strlen($grams) > 20) return null;

        return str_starts_with($grams, '.') ? '0'.$grams : $grams;
    }

    private function accountSnapshot(string $accountKey, string $shop, string $sourceId, ?string $sourceShop,
        Closure $read, ?MobileVariantScanBudget $budget, array $knownProducts = []): array
    {
        $source = $accountKey === self::AGNI
            ? ($knownProducts[$sourceId] ?? $this->product($read, $sourceId))
            : $this->product($this->sourceRead($shop, $sourceShop), $sourceId);
        $catalog = $this->catalog($read, $budget);
        $owners = [];
        $candidates = [];
        $selected = $accountKey === self::AGNI ? $source : null;
        $links = $accountKey === self::GITA ? $this->gitaLinks($sourceId) : [];
        $titleMatches = [];
        $deletedRelated = false;

        if ($accountKey === self::AGNI) {
            $catalog[$sourceId] ??= $source['base']['item_status'] ?? 'NORMAL';
        }

        foreach ($catalog as $rawId => $status) {
            $budget?->check();
            $id = (string) $rawId;
            $product = $accountKey === self::AGNI && $id === $sourceId ? $source : ($knownProducts[$id] ?? $this->product($read, $id));
            $parentSku = trim($product['base']['item_sku']);
            if ($parentSku !== '') {
                $owners[] = ['product_id' => $id, 'variant_id' => '0', 'seller_sku' => $parentSku];
            }
            foreach ($product['variants'] as $variant) {
                if ($variant['seller_sku'] !== '') {
                    $owners[] = ['product_id' => $id, 'variant_id' => $variant['id'], 'seller_sku' => $variant['seller_sku']];
                }
            }
            if ($accountKey === self::GITA && $this->gitaRelated($sourceId, $source, $product, $links)) {
                if (in_array($status, ['SELLER_DELETE', 'SHOPEE_DELETE'], true)) {
                    $deletedRelated = true;
                } else {
                    $candidates[] = $id;
                    $selected = $product;
                }
            } elseif ($accountKey === self::GITA && $this->key($source['base']['item_name']) === $this->key($product['base']['item_name'])) {
                $titleMatches[] = $id;
            }
        }

        $this->need($candidates !== [] || ! $deletedRelated, 'Produk Gita yang terkait telah dihapus.');
        $this->need(count($candidates) <= 1 && ! array_diff($links, $candidates)
            && ($candidates !== [] || $titleMatches === []), 'Relasi produk Gita tidak pasti.');
        $this->need($selected === null || $selected['tiers'] !== [], 'Tier variasi Shopee tidak sesuai.');
        $id = $accountKey === self::AGNI ? $sourceId : ($candidates[0] ?? null);

        return [
            'shop_id' => $shop, 'product_id' => $id, 'product_name' => $selected['base']['item_name'] ?? null,
            'variants' => array_values($selected['variants'] ?? []), 'sku_owners' => $owners,
        ];
    }

    public function prepare(string $accountKey, array $draft, array $identity, bool $requireNewOptionImage = false): array
    {
        $channel = $this->channel($accountKey);
        $this->need(($identity['account_key'] ?? null) === $accountKey, 'Identitas akun Shopee tidak sesuai.');
        $shop = $this->id($identity['shop_id'] ?? null);
        $productId = $this->id($identity['product_id'] ?? null);
        $action = $identity['action'] ?? null;
        $this->need(in_array($action, ['add', 'edit'], true)
            && ($accountKey !== self::AGNI || ($productId === $draft['source_product_id'] && $action === $draft['operation'])),
            'Identitas produk Shopee tidak sesuai.');
        $modelId = $action === 'edit' ? $this->id($identity['variant_id'] ?? null) : null;
        $this->need($accountKey !== self::AGNI || $modelId === ($draft['source_variant_id'] ?? null), 'Identitas model Agni berubah.');
        $read = $this->transport->prepareShopeeVariantRead($accountKey, $shop);
        $product = $this->product($read, $productId);
        $this->need(! in_array($product['base']['item_status'] ?? null, ['SELLER_DELETE', 'SHOPEE_DELETE'], true), 'Produk Shopee telah dihapus.');
        if ($accountKey === self::GITA) {
            $sourceId = $this->id($draft['source_product_id']);
            $sourceShop = $this->id($draft['verified_source']['shop_id'] ?? $this->shop(self::AGNI));
            $source = $this->product($this->sourceRead($shop, $sourceShop), $sourceId);
            $sourceModel = $this->id($draft['verified_source']['variant_id'] ?? null);
            $sourceValues = $draft['verified_source']['variation_values'] ?? $draft['variation_values'];
            $this->assertSourceModel($source, $sourceModel, $draft['seller_sku'], $sourceValues);
            $this->need($this->gitaRelated($sourceId, $source, $product, $this->gitaLinks($sourceId)), 'Relasi produk Gita berubah.');
        }
        $this->need($modelId === null || isset($product['models'][$modelId]), 'Model Shopee yang dipilih tidak ditemukan.');
        if ($accountKey === self::AGNI && $modelId !== null && array_key_exists('variant', $identity)) {
            $this->need($product['variants'][$modelId] === $identity['variant'], 'Identitas model Agni berubah.');
        }
        $existing = $product['models'][$modelId] ?? [];
        $sku = $draft['seller_sku'];
        $this->need(is_string($sku) && $sku !== '' && mb_strlen($sku) <= 100, 'SKU Shopee harus berisi 1 sampai 100 karakter.');
        foreach ($product['variants'] as $variant) {
            $this->need($variant['id'] === $modelId || $variant['seller_sku'] !== $sku, 'SKU sudah digunakan model lain.');
        }
        $image = $draft['image_id'] ?? null;
        $this->need($image === null || (is_string($image) && $image !== ''), 'ID gambar varian tidak valid.');
        try {
            $tier = $this->planTiers($product, $draft['variation_values'], $modelId, $image);
        } catch (DomainException $exception) {
            throw new MobileVariantCorrectionRequired(['variation_values'], $exception->getMessage());
        }
        if ($requireNewOptionImage && $accountKey === self::AGNI && $action === 'add' && $image === null
            && $tier['indexes'][0] === count($product['tiers'][0][
            $product['tier_key'] === 'standardise_tier_variation' ? 'variation_option_list' : 'option_list'])
            && collect($product['tiers'][0][$product['tier_key'] === 'standardise_tier_variation'
                ? 'variation_option_list' : 'option_list'])->every(fn ($option, $index) => $this->optionImage($product, 0, $index) !== null)) {
            throw new MobileVariantCorrectionRequired(['images.'.$channel], 'Foto opsi varian Shopee perlu diunggah.');
        }
        $price = $draft['prices'][$channel] ?? $draft['prices']['agni'] ?? null;
        $this->need(is_int($price) && $price > 0, 'Harga Shopee tidak valid.');
        $stock = $draft['stock'] ?? ($action === 'add' ? ($draft['initial_stock'] ?? null) : null);
        $this->need($stock === null || (is_int($stock) && $stock >= 0), 'Stok Shopee tidak valid.');
        $metadata = $this->metadata($draft);
        $body = ['item_id' => (int) $productId];
        $mutations = [];
        $before = [];
        if ($tier['changed']) {
            $mutations['update_tier_variation'] = $body + [
                $product['tier_key'] => $tier['tiers'], 'model_list' => $tier['retained'],
            ];
        }
        if ($action === 'add') {
            $this->need($stock !== null, 'Stok awal Shopee tidak tersedia.');
            $mutations['add_model'] = $body + ['model_list' => [[
                'tier_index' => $tier['indexes'], 'model_sku' => $sku, 'original_price' => $price,
                'seller_stock' => $this->stockPayload(reset($product['models']) ?: [], $stock),
            ] + $metadata]];
        } else {
            $pin = ['model_id' => (int) $modelId];
            if ($existing['model_sku'] !== $sku || ! $this->matchesMetadata($existing, $metadata)) {
                $mutations['update_model'] = $body + ['model' => [$pin + ['model_sku' => $sku] + $metadata]];
                $before['update_model'] = $this->modelFields($existing, 'update_model', $metadata);
            }
            if (! $this->matchesNumber(data_get($existing, 'price_info.0.original_price'), $price)) {
                $mutations['update_price'] = $body + ['price_list' => [$pin + ['original_price' => $price]]];
                $before['update_price'] = $this->modelFields($existing, 'update_price', $metadata);
            }
            if ($stock !== null && $this->stock($existing) !== $stock) {
                $mutations['update_stock'] = $body + ['stock_list' => [$pin + ['seller_stock' => $this->stockPayload($existing, $stock)]]];
                $before['update_stock'] = $this->modelFields($existing, 'update_stock', $metadata);
            }
        }

        return [
            'account_key' => $accountKey, 'shop_id' => $shop, 'product_id' => $productId, 'variant_id' => $modelId,
            'seller_sku' => $sku, 'variation_values' => $tier['values'], 'image_id' => $image, 'image_tier' => $tier['image_tier'],
            'price' => $price, 'stock' => $stock, 'metadata' => $metadata, 'mutations' => $mutations,
            'tier_before' => $tier['changed'] ? $this->tierState($product) : null,
            'model_before' => $before,
            'existing_model_ids' => $action === 'add' ? array_column($product['variants'], 'id') : [],
        ] + ($accountKey === self::GITA ? ['source_product_id' => $sourceId, 'source_shop_id' => $sourceShop,
            'source_variant_id' => $sourceModel, 'source_variation_values' => $sourceValues] : []);
    }

    public function upload(string $accountKey, array $asset): string
    {
        $this->channel($accountKey);
        $this->need(is_string($asset['bytes'] ?? null) && $asset['bytes'] !== '', 'Data gambar varian tidak tersedia.');

        return $this->transport->uploadShopeeVariantImage($accountKey, $asset['bytes']);
    }

    public function prepareUpload(string $accountKey, array $asset): Closure
    {
        $this->channel($accountKey);
        $this->need(is_string($asset['shop_id'] ?? null) && $asset['shop_id'] !== '', 'Identitas toko Shopee tidak tersedia.');
        $this->need(is_string($asset['bytes'] ?? null) && $asset['bytes'] !== '', 'Data gambar varian tidak tersedia.');

        return $this->transport->prepareShopeeVariantImageUpload($accountKey, $asset['bytes'], $asset['shop_id']);
    }

    public function prepareSubmission(string $accountKey, array $plan): Closure
    {
        $this->channel($accountKey);
        $kind = $plan['kind'] ?? null;
        $this->need(is_string($kind), 'Jenis mutasi Shopee tidak valid.');
        $body = $plan['mutations'][$kind] ?? null;
        $productId = $this->id($plan['product_id'] ?? null);
        $this->need(($plan['account_key'] ?? null) === $accountKey
            && is_array($body) && (string) ($body['item_id'] ?? '') === $productId, 'Rencana mutasi Shopee tidak valid.');
        $shop = $this->id($plan['shop_id'] ?? null);
        $read = $this->transport->prepareShopeeVariantRead($accountKey, $shop);
        $modelId = $plan['variant_id'] ?? null;
        $this->need($this->hasExclusiveSku($accountKey, $plan, $read, [], $modelId), 'SKU sudah digunakan produk atau model lain.');
        // A catalog scan may take minutes. Re-read the exact product at the write boundary.
        $product = $this->product($read, $productId);
        if ($accountKey === self::GITA) {
            $this->checkGitaSource($shop, $plan['source_shop_id'], $plan['source_product_id'],
                $this->id($plan['source_variant_id'] ?? null), $plan['seller_sku'], $plan['source_variation_values']);
        }
        $this->need(! in_array($product['base']['item_status'] ?? null, ['SELLER_DELETE', 'SHOPEE_DELETE'], true), 'Produk Shopee telah dihapus.');
        $this->need($modelId === null || isset($product['models'][$modelId]), 'Model Shopee yang dipilih tidak ditemukan.');
        $this->need(trim($product['base']['item_sku']) !== $plan['seller_sku'], 'SKU sudah digunakan produk Shopee.');
        foreach ($product['variants'] as $variant) {
            $this->need($variant['id'] === $modelId || $variant['seller_sku'] !== $plan['seller_sku'], 'SKU sudah digunakan model lain.');
        }
        if ($kind === 'update_tier_variation') {
            $this->need($this->tierState($product) === ($plan['tier_before'] ?? null), 'Tier Shopee berubah sebelum pengiriman.');
            $expected = $this->planTiers($product, $plan['variation_values'], $modelId, $plan['image_id']);
            $this->need($this->sameModelList($body['model_list'] ?? null, $expected['retained'])
                && ($body[$product['tier_key']] ?? null) === $expected['tiers'], 'Tier atau model Shopee pada rencana berubah.');
        } elseif ($kind === 'add_model') {
            $tier = $this->planTiers($product, $plan['variation_values'], null, $plan['image_id']);
            $this->need(! $tier['changed'] && $tier['indexes'] === ($body['model_list'][0]['tier_index'] ?? null)
                && count($body['model_list']) === 1 && ! isset($body['model_list'][0]['model_id']), 'Opsi model Shopee belum terlihat pada indeks yang direncanakan.');
        } else {
            $list = match ($kind) {
                'update_model' => 'model',
                'update_price' => 'price_list',
                'update_stock' => 'stock_list',
                default => throw new DomainException('Jenis mutasi Shopee tidak valid.'),
            };
            $rows = $body[$list] ?? null;
            $this->need($modelId !== null && is_array($rows) && count($rows) === 1
                && (string) ($rows[0]['model_id'] ?? '') === $modelId, 'ID model Shopee pada rencana berbeda.');
            $this->need($this->modelFields($product['models'][$modelId], $kind, $plan['metadata']) === ($plan['model_before'][$kind] ?? null),
                'Data model Shopee berubah sebelum pengiriman.');
        }
        $send = $this->transport->prepareShopeeVariantMutation($accountKey, $shop, '/api/v2/product/'.$kind);

        return function () use ($send, $body): array {
            $response = $send($body);
            if (! empty($response['failure_list']) || ! empty($response['failed_list'])) {
                throw new \RuntimeException('Hasil mutasi model Shopee belum pasti.');
            }

            return $response;
        };
    }

    public function submit(string $accountKey, array $plan): array
    {
        return ($this->prepareSubmission($accountKey, $plan))();
    }

    public function verifyMutation(string $accountKey, array $plan, string $kind): array
    {
        $this->channel($accountKey);
        $id = $this->id($plan['product_id'] ?? null);
        $body = $plan['mutations'][$kind] ?? null;
        $this->need(($plan['account_key'] ?? null) === $accountKey && is_array($body)
            && (string) ($body['item_id'] ?? '') === $id, 'Rencana mutasi Shopee tidak valid.');
        $read = $this->transport->prepareShopeeVariantRead($accountKey, $this->id($plan['shop_id'] ?? null));
        $product = $this->product($read, $id);
        $modelId = $plan['variant_id'];
        $result = ['verified' => false, 'product_id' => $id, 'variant_id' => $modelId];
        if (in_array($product['base']['item_status'] ?? null, ['SELLER_DELETE', 'SHOPEE_DELETE'], true)) {
            return $result;
        }
        if ($kind === 'update_tier_variation') {
            $result['verified'] = $this->matchesTierMutation($product, $body);
        } elseif ($kind === 'add_model') {
            $row = $body['model_list'][0];
            $matches = array_filter($product['models'], fn ($model) => $model['model_sku'] === $row['model_sku']);
            $model = count($matches) === 1 ? reset($matches) : null;
            $candidate = $model ? (string) $model['model_id'] : null;
            $existing = $plan['existing_model_ids'] ?? array_map('strval', array_keys($plan['tier_before']['indexes'] ?? []));
            if ($candidate !== null && ($modelId === null || $modelId === $candidate)
                && (isset($plan['existing_model_ids']) || isset($plan['tier_before']['indexes']))
                && ! in_array($candidate, $existing, true)
                && $model['tier_index'] === $row['tier_index']
                && $product['variants'][$candidate]['variation_values'] === $plan['variation_values']
                && $this->matchesNumber(data_get($model, 'price_info.0.original_price'), $row['original_price'])
                && $this->matchesStockMutation($model, $row['seller_stock'])
                && $this->matchesMetadata($model, $row)) {
                $result['verified'] = true;
                $result['variant_id'] = $candidate;
            }
        } else {
            $list = match ($kind) {
                'update_model' => 'model',
                'update_price' => 'price_list',
                'update_stock' => 'stock_list',
                default => throw new DomainException('Jenis mutasi Shopee tidak valid.'),
            };
            $row = $body[$list][0];
            $this->need($modelId !== null && (string) $row['model_id'] === $modelId, 'ID model Shopee pada rencana berbeda.');
            $model = $product['models'][$modelId] ?? null;
            $result['verified'] = $model !== null && match ($kind) {
                'update_model' => $model['model_sku'] === $row['model_sku'] && $this->matchesMetadata($model, $row),
                'update_price' => $this->matchesNumber(data_get($model, 'price_info.0.original_price'), $row['original_price']),
                'update_stock' => $this->matchesStockMutation($model, $row['seller_stock']),
            };
        }

        return $result;
    }

    private function matchesStockMutation(array $model, array $expected): bool
    {
        $rows = data_get($model, 'stock_info_v2.seller_stock');

        return is_array($rows) && count($rows) === 1 && $this->stock($model) === $expected[0]['stock']
            && (! isset($expected[0]['location_id']) || ($rows[0]['location_id'] ?? null) === $expected[0]['location_id']);
    }

    private function matchesTierMutation(array $product, array $body): bool
    {
        $expected = $body[$product['tier_key']] ?? [];
        if ($expected === [] || count($product['tiers']) !== count($expected)) {
            return false;
        }
        $standard = $product['tier_key'] === 'standardise_tier_variation';
        $list = $standard ? 'variation_option_list' : 'option_list';
        foreach ($expected as $i => $tier) {
            $actual = $product['tiers'][$i];
            if ($standard && isset($tier['variation_id'])) {
                $plannedId = $tier['variation_id'];
                $observedId = $actual['variation_id'] ?? null;
                if ((! is_int($plannedId) && ! is_string($plannedId))
                    || (! is_int($observedId) && ! is_string($observedId))
                    || ! ctype_digit((string) $plannedId) || (string) $observedId !== (string) $plannedId) {
                    return false;
                }
            }
            if ($this->tierName($tier, $standard) !== $this->tierName($actual, $standard)
                || count($tier[$list]) !== count($actual[$list])) {
                return false;
            }
            foreach ($tier[$list] as $j => $option) {
                $observed = $actual[$list][$j];
                $image = $standard ? ($option['image_id'] ?? null) : ($option['image']['image_id'] ?? null);
                if ($this->optionName($option, $standard) !== $this->optionName($observed, $standard)
                    || $this->optionImage($product, $i, $j) !== $image
                    || (! empty($option['variation_option_id']) && $option['variation_option_id'] !== ($observed['variation_option_id'] ?? null))) {
                    return false;
                }
            }
        }
        foreach ($body['model_list'] as $row) {
            if (($product['models'][$row['model_id']]['tier_index'] ?? null) !== $row['tier_index']) {
                return false;
            }
        }

        return true;
    }

    // delete_model can leave the option (and its image) in Seller Centre.
    // A recorded update is read back only, including after a lost response.
    public function cleanupDeletedOptions(array $pin, ?array $receipt, Closure $record): bool
    {
        $account = $pin['account_key'];
        $this->channel($account);
        $id = $this->id($pin['product_id']);
        $shop = $this->id($pin['shop_id']);
        $read = $this->transport->prepareShopeeVariantRead($account, $shop);
        $identity = new MobileVariantDeletionIdentity();
        $load = function () use ($read, $id, $identity, $pin) {
            $product = $this->product($read, $id);
            $this->need($product['models'] !== [] && !isset($product['models'][$pin['variant_id']])
                && !in_array($pin['target']['seller_sku'], array_column($product['variants'], 'seller_sku'), true)
                && $identity->fingerprint(array_values($product['variants'])) === $pin['survivor_fingerprint'],
                'Model Shopee berubah setelah penghapusan.');
            return $product;
        };
        $product = $load();
        if ($receipt === null) {
            $models = $product['models'];
            $this->need($identity->fingerprint(array_values($models)) === $pin['contract']
                && $pin['target']['id'] === $pin['variant_id'], 'Data model Shopee berubah.');
            $standard = $product['tier_key'] === 'standardise_tier_variation';
            $list = $standard ? 'variation_option_list' : 'option_list';
            $tiers = $product['tiers'];
            $values = $pin['target']['variation_values'];
            $this->need(count($tiers) === count($values), 'Tingkat variasi Shopee berubah.');
            foreach ($tiers as $i => $tier) {
                $this->need($this->tierName($tier, $standard) === $values[$i]['name'], 'Nama variasi Shopee berubah.');
                foreach ($tier[$list] as $index => $option) {
                    if ($this->optionName($option, $standard) !== $values[$i]['value']) continue;
                    foreach ($models as $model) {
                        if ($model['tier_index'][$i] === $index) continue 3;
                    }
                    array_splice($tiers[$i][$list], $index, 1);
                    foreach ($models as $key => $model) {
                        if ($model['tier_index'][$i] > $index) $models[$key]['tier_index'][$i]--;
                    }
                    break;
                }
            }
            if ($tiers === $product['tiers']) return true;
            $body = ['item_id' => (int) $id, $product['tier_key'] => $tiers,
                'model_list' => array_map(fn ($m) => ['model_id' => (int) $m['model_id'], 'tier_index' => $m['tier_index']], array_values($models))];
            $send = $this->transport->prepareShopeeVariantMutation($account, $shop, '/api/v2/product/update_tier_variation');
            $receipt = ['body' => $body, 'contract' => $identity->fingerprint(array_values($models))];
            $record($receipt);
            try {
                $send($body);
            } catch (\RuntimeException) {
                // Shopee can apply the tier update without returning a response object.
                // Only the subsequent product read can establish success.
            }
            $product = $load();
        }
        return $identity->fingerprint(array_values($product['models'])) === $receipt['contract']
            && $this->matchesTierMutation($product, $receipt['body']);
    }

    public function verify(string $accountKey, array $plan): array
    {
        $this->channel($accountKey);
        $this->need(($plan['account_key'] ?? null) === $accountKey, 'Akun verifikasi Shopee tidak sesuai.');
        $read = $this->transport->prepareShopeeVariantRead($accountKey, $this->id($plan['shop_id'] ?? null));
        $id = $this->id($plan['product_id'] ?? null);
        $product = $this->product($read, $id);
        if (in_array($product['base']['item_status'] ?? null, ['SELLER_DELETE', 'SHOPEE_DELETE'], true)) {
            return ['verified' => false];
        }
        $matches = array_filter($product['variants'], fn (array $variant) => $variant['seller_sku'] === $plan['seller_sku']);
        if (count($matches) !== 1) {
            return ['verified' => false];
        }
        $variant = reset($matches);
        $model = $product['models'][$variant['id']];
        $image = $plan['image_tier'] === null ? null : $this->optionImage(
            $product, $plan['image_tier'], $model['tier_index'][$plan['image_tier']] ?? -1
        );
        if (($plan['variant_id'] !== null && $variant['id'] !== $plan['variant_id'])
            || $model['model_sku'] !== $plan['seller_sku']
            || $variant['variation_values'] !== $plan['variation_values']
            || ($plan['image_id'] !== null && $image !== $plan['image_id'])
            || ! $this->matchesNumber(data_get($model, 'price_info.0.original_price'), $plan['price'])
            || ($plan['stock'] !== null && $this->stock($model) !== $plan['stock'])
            || ! $this->matchesMetadata($model, $plan['metadata'])) {
            return ['verified' => false];
        }

        if (! $this->hasExclusiveSku($accountKey, $plan, $read, [$id => $product], $variant['id'])) {
            return ['verified' => false];
        }

        return ['verified' => true, 'product_id' => $id, 'variant_id' => $variant['id'], 'seller_sku' => $variant['seller_sku']];
    }

    private function hasExclusiveSku(string $account, array $plan, Closure $read, array $knownProducts, ?string $modelId): bool
    {
        $sourceId = $account === self::AGNI ? $plan['product_id'] : $this->id($plan['source_product_id'] ?? null);
        $sourceShop = $account === self::AGNI ? $plan['shop_id'] : $this->id($plan['source_shop_id'] ?? null);
        $budget = new MobileVariantScanBudget();
        $snapshot = $this->accountSnapshot($account, $plan['shop_id'], $sourceId, $sourceShop, $read, $budget, $knownProducts);
        $budget->check();
        $this->need($snapshot['product_id'] === $plan['product_id'], 'Relasi produk Shopee berubah.');
        foreach ($snapshot['sku_owners'] as $owner) {
            if ($owner['seller_sku'] === $plan['seller_sku']
                && ($owner['product_id'] !== $plan['product_id'] || $owner['variant_id'] !== $modelId)) {
                return false;
            }
        }

        return true;
    }

    private function modelFields(array $model, string $kind, array $metadata): array
    {
        if ($kind === 'update_stock') {
            $rows = data_get($model, 'stock_info_v2.seller_stock', []);

            return array_map(fn (array $row) => [
                'location_id' => $row['location_id'] ?? null, 'stock' => $this->numericField($row['stock'] ?? null),
            ], $rows);
        }
        if ($kind === 'update_price') {
            return ['price' => $this->numericField(data_get($model, 'price_info.0.original_price'))];
        }

        $fields = ['model_sku' => $model['model_sku']];
        if (isset($metadata['weight'])) {
            $fields['weight'] = $this->numericField($model['weight'] ?? null);
        }
        foreach ($metadata['dimension'] ?? [] as $side => $value) {
            $fields[$side] = $this->numericField($model['dimension'][$side] ?? null);
        }

        return $fields;
    }

    private function numericField(mixed $value): ?string
    {
        $this->need($value === null || is_numeric($value), 'Data angka model Shopee tidak valid.');

        return $value === null ? null : (string) (float) $value;
    }

    private function product(Closure $read, string $id): array
    {
        $response = $read('/api/v2/product/get_item_base_info', ['item_id_list' => $id]);
        $items = $this->readList($response, 'item_list');
        $this->requireReadFields($items !== null && $items !== []);
        $this->need(count($items) === 1, 'Identitas produk Shopee tidak sesuai.');
        $base = $this->readRow($items[0]);
        $this->need(! array_key_exists('item_id', $base) || $this->id($base['item_id']) === $id, 'Identitas produk Shopee tidak sesuai.');
        foreach (['item_name', 'item_sku'] as $field) {
            $this->need(! array_key_exists($field, $base) || is_string($base[$field]), 'Identitas produk Shopee tidak sesuai.');
        }
        $this->need(! array_key_exists('has_model', $base) || is_bool($base['has_model']), 'Definisi model Shopee tidak valid.');
        $this->requireReadFields(isset($base['item_id'], $base['item_name'], $base['item_sku']));
        $result = ['base' => $base, 'tier_key' => 'tier_variation', 'tiers' => [], 'variants' => [], 'models' => []];
        if (($base['has_model'] ?? null) === false) {
            return $result;
        }

        $detail = $read('/api/v2/product/get_model_list', ['item_id' => $id]);
        $standardTiers = $this->readList($detail, 'standardise_tier_variation');
        $legacyTiers = $this->readList($detail, 'tier_variation');
        $standard = $standardTiers !== null && $standardTiers !== [];
        $tiers = $standard ? $standardTiers : $legacyTiers;
        $models = $this->readList($detail, 'model');
        $list = $standard ? 'variation_option_list' : 'option_list';
        $this->need($tiers !== [] || empty($models), 'Variasi produk Shopee tidak lengkap.');

        // Validate both formats. Only missing fields in the selected format require a retry.
        $standardComplete = $this->validateReadTiers($standardTiers ?? [], true);
        $legacyComplete = $this->validateReadTiers($legacyTiers ?? [], false);
        $complete = $models !== null && ($models === [] || $tiers !== null) && ($standard ? $standardComplete : $legacyComplete);

        $combinations = [];
        foreach ($models ?? [] as $model) {
            $model = $this->readRow($model);
            if (array_key_exists('model_id', $model)) {
                $modelId = $this->id($model['model_id']);
                $this->need(! isset($result['models'][$modelId]), 'Identitas model Shopee ambigu.');
                $result['models'][$modelId] = $model;
            } else {
                $complete = false;
            }
            if (array_key_exists('model_sku', $model)) {
                $this->need(is_string($model['model_sku']), 'Identitas model Shopee ambigu.');
            } else {
                $complete = false;
            }
            $index = $this->readList($model, 'tier_index');
            if ($index === null) {
                $complete = false;
                continue;
            }
            $this->need(count($index) >= 1 && count($index) <= 2 && ($tiers === null || count($index) === count($tiers)),
                'Indeks model Shopee tidak valid.');
            foreach ($index as $i => $position) {
                $this->need(is_int($position) && $position >= 0, 'Indeks model Shopee tidak valid.');
                if (isset($tiers[$i][$list])) {
                    $this->need(array_key_exists($position, $tiers[$i][$list]), 'Opsi model Shopee tidak ditemukan.');
                }
            }
            $key = implode(',', $index);
            $this->need(! isset($combinations[$key]), 'Kombinasi model Shopee ambigu.');
            $combinations[$key] = true;
        }
        $this->requireReadFields($complete);

        $result['tiers'] = $tiers ?? [];
        $result['tier_key'] = $standard ? 'standardise_tier_variation' : 'tier_variation';
        foreach ($result['models'] as $model) {
            $modelId = (string) $model['model_id'];
            $values = [];
            foreach ($model['tier_index'] as $i => $position) {
                $tier = $tiers[$i];
                $values[] = ['name' => $this->tierName($tier, $standard), 'value' => $this->optionName($tier[$list][$position], $standard)];
            }
            $result['variants'][$modelId] = ['id' => $modelId, 'seller_sku' => trim($model['model_sku']), 'variation_values' => $values];
        }

        return $result;
    }

    private function validateReadTiers(array $tiers, bool $standard): bool
    {
        $this->need(count($tiers) <= 2, 'Variasi produk Shopee tidak lengkap.');
        $complete = true;
        $names = [];
        foreach ($tiers as $tier) {
            $tier = $this->readRow($tier);
            $label = $standard && array_key_exists('variation_name', $tier) ? 'variation_name' : 'name';
            $this->readLabel($tier, $label, $names, $complete);
            $options = $this->readList($tier, $standard ? 'variation_option_list' : 'option_list');
            if ($options === null) {
                $complete = false;
                continue;
            }
            $seen = [];
            foreach ($options as $option) {
                $this->readLabel($this->readRow($option), $standard ? 'variation_option_name' : 'option', $seen, $complete);
            }
        }

        return $complete;
    }

    private function readList(array $row, string $key): ?array
    {
        if (! array_key_exists($key, $row)) {
            return null;
        }
        $this->need(is_array($row[$key]) && array_is_list($row[$key]), 'Daftar produk atau variasi Shopee tidak valid.');

        return $row[$key];
    }

    private function readRow(mixed $row): array
    {
        $this->need(is_array($row) && ($row === [] || ! array_is_list($row)), 'Data produk atau variasi Shopee tidak valid.');

        return $row;
    }

    private function readLabel(array $row, string $key, array &$seen, bool &$complete): void
    {
        if (! array_key_exists($key, $row)) {
            $complete = false;
            return;
        }
        $label = $row[$key];
        $this->need(is_string($label) && trim($label) !== '', 'Nama variasi Shopee tidak valid.');
        $normalized = $this->key($label);
        $this->need(! isset($seen[$normalized]), 'Nama variasi Shopee ambigu.');
        $seen[$normalized] = true;
    }

    private function tierState(array $product): array
    {
        $indexes = array_map(fn (array $model) => $model['tier_index'], $product['models']);
        ksort($indexes);

        return ['tier_key' => $product['tier_key'], 'tiers' => $product['tiers'], 'indexes' => $indexes];
    }

    private function planTiers(array $product, array $requested, ?string $modelId, ?string $image): array
    {
        $tiers = $product['tiers'];
        $this->need($tiers !== [] && count($requested) === count($tiers), 'Tier variasi Shopee tidak sesuai.');
        $standard = $product['tier_key'] === 'standardise_tier_variation';
        $list = $standard ? 'variation_option_list' : 'option_list';
        $wanted = [];
        foreach ($requested as $pair) {
            $wanted[$this->key($pair['name'])] = trim($pair['value']);
        }
        $indexes = $values = [];
        foreach ($tiers as $i => &$tier) {
            $name = $this->tierName($tier, $standard);
            $value = $wanted[$this->key($name)] ?? '';
            $this->need($value !== '', 'Nama atau nilai variasi Shopee tidak sesuai.');
            $index = null;
            foreach ($tier[$list] as $iOption => $option) {
                if ($this->key($this->optionName($option, $standard)) === $this->key($value)) {
                    $index = $iOption;
                    $this->need($this->optionName($option, $standard) === $value, 'Penulisan opsi Shopee berbeda dari opsi yang sudah ada.');
                    break;
                }
            }
            if ($index === null) {
                $index = count($tier[$list]);
                $tier[$list][] = $standard ? ['variation_option_id' => 0, 'variation_option_name' => $value] : ['option' => $value];
            }
            $indexes[] = $index;
            $values[] = ['name' => $name, 'value' => $value];
        }
        unset($tier);
        $retained = [];
        $imageTier = $image === null ? null : 0;
        foreach ($product['models'] as $model) {
            $id = (string) $model['model_id'];
            $used = $model['tier_index'];
            if ($id !== $modelId) {
                $this->need($used !== $indexes, 'Kombinasi variasi sudah digunakan model lain.');
                if ($imageTier !== null && $used[$imageTier] === $indexes[$imageTier]) {
                    $this->need($this->optionImage($product, $imageTier, $used[$imageTier]) === $image,
                        'Opsi gambar dipakai model Shopee lain.');
                }
            }
            $retained[] = ['model_id' => (int) $id, 'tier_index' => $id === $modelId ? $indexes : $used];
        }
        if ($imageTier !== null && $this->optionImage($product, $imageTier, $indexes[$imageTier]) !== $image) {
            $option = &$tiers[$imageTier][$list][$indexes[$imageTier]];
            if ($standard) {
                $option['image_id'] = $image;
            } else {
                $option['image'] = ['image_id' => $image];
            }
        }
        $changed = $tiers !== $product['tiers'] || ($modelId !== null && $product['models'][$modelId]['tier_index'] !== $indexes);

        return compact('changed', 'tiers', 'retained', 'indexes', 'values') + ['image_tier' => $imageTier];
    }

    private function sameModelList(mixed $planned, array $expected): bool
    {
        if (! is_array($planned) || ! array_is_list($planned) || count($planned) !== count($expected)) {
            return false;
        }
        $byId = fn (array $left, array $right) => strcmp((string) $left['model_id'], (string) $right['model_id']);
        usort($planned, $byId);
        usort($expected, $byId);

        return $planned === $expected;
    }

    private function optionImage(array $product, int $tier, int $index): ?string
    {
        $row = $product['tiers'][$tier] ?? [];

        return $product['tier_key'] === 'standardise_tier_variation'
            ? ($row['variation_option_list'][$index]['image_id'] ?? null)
            : ($row['option_list'][$index]['image']['image_id'] ?? null);
    }

    private function tierName(array $tier, bool $standard): string
    {
        return trim((string) ($standard ? ($tier['variation_name'] ?? $tier['name'] ?? '') : ($tier['name'] ?? '')));
    }

    private function optionName(array $option, bool $standard): string
    {
        return trim((string) ($option[$standard ? 'variation_option_name' : 'option'] ?? ''));
    }

    private function key(string $text): string
    {
        return mb_strtolower(trim($text));
    }

    private function metadata(array $draft): array
    {
        $metadata = [];
        if (isset($draft['sku_weight'])) {
            $weight = $draft['sku_weight'];
            $this->need(is_numeric($weight['value'] ?? null) && (float) $weight['value'] > 0
                && in_array($weight['unit'] ?? null, ['GRAM', 'KILOGRAM'], true), 'Berat model Shopee tidak valid.');
            $metadata['weight'] = (float) $weight['value'] / ($weight['unit'] === 'GRAM' ? 1000 : 1);
            $this->need(is_finite($metadata['weight']), 'Berat model Shopee tidak valid.');
        }
        if (isset($draft['sku_dimensions'])) {
            $dimensions = $draft['sku_dimensions'];
            $this->need(in_array($dimensions['unit'] ?? null, ['CENTIMETER', 'INCH'], true), 'Satuan dimensi Shopee tidak valid.');
            foreach (['length', 'width', 'height'] as $side) {
                $value = $dimensions[$side] ?? null;
                $this->need(is_numeric($value) && (float) $value > 0, 'Dimensi model Shopee tidak valid.');
                $cm = (float) $value * ($dimensions['unit'] === 'INCH' ? 2.54 : 1);
                $this->need(is_finite($cm) && $cm < PHP_INT_MAX, 'Dimensi model Shopee tidak valid.');
                $metadata['dimension']['package_'.$side] = (int) ceil($cm);
            }
        }

        return $metadata;
    }

    private function matchesMetadata(array $model, array $metadata): bool
    {
        if (isset($metadata['weight']) && ! $this->matchesNumber($model['weight'] ?? null, $metadata['weight'])) {
            return false;
        }
        foreach ($metadata['dimension'] ?? [] as $key => $value) {
            if (! $this->matchesNumber($model['dimension'][$key] ?? null, $value)) {
                return false;
            }
        }

        return true;
    }

    private function matchesNumber(mixed $actual, int|float $expected): bool
    {
        return is_numeric($actual) && (float) $actual === (float) $expected;
    }

    private function stock(array $model): ?int
    {
        $rows = data_get($model, 'stock_info_v2.seller_stock');
        if (! is_array($rows) || $rows === []) {
            return null;
        }
        $total = 0;
        foreach ($rows as $row) {
            $stock = $row['stock'] ?? null;
            if ((! is_int($stock) && ! (is_string($stock) && ctype_digit($stock))) || (int) $stock < 0) {
                return null;
            }
            $total += (int) $stock;
        }

        return $total;
    }

    private function stockPayload(array $model, int $stock): array
    {
        $rows = data_get($model, 'stock_info_v2.seller_stock', []);
        $this->need(is_array($rows) && count($rows) <= 1, 'Lokasi stok Shopee perlu dipilih secara eksplisit.');
        $location = $rows[0]['location_id'] ?? '';

        return [($location === '' ? [] : ['location_id' => $location]) + ['stock' => $stock]];
    }

    private function catalog(Closure $read, ?MobileVariantScanBudget $budget): array
    {
        $catalog = [];
        foreach (self::STATUSES as $status) {
            $offset = 0;
            $total = null;
            $count = 0;
            do {
                $budget?->check();
                $page = $read('/api/v2/product/get_item_list', ['item_status' => $status, 'offset' => $offset, 'page_size' => 100]);
                $more = $page['has_next_page'] ?? null;
                $rows = $this->readList($page, 'item');
                $reported = $page['total_count'] ?? null;
                if (array_key_exists('total_count', $page)) {
                    $this->need((is_int($reported) || (is_string($reported) && (string) (int) $reported === $reported))
                        && (int) $reported >= 0, 'Jumlah produk Shopee tidak valid.');
                    $total ??= (int) $reported;
                    $this->need($total === (int) $reported, 'Jumlah produk Shopee berubah selama pemeriksaan.');
                }
                $this->need(! array_key_exists('has_next_page', $page) || is_bool($more), 'Paginasi produk Shopee tidak valid.');
                $next = $page['next_offset'] ?? null;
                if ($more === true && array_key_exists('next_offset', $page)) {
                    $this->need(is_int($next) && $next > $offset, 'Offset katalog Shopee tidak valid.');
                }
                if ($rows === null && $total === 0 && $more === false) {
                    $rows = [];
                }
                $complete = $rows !== null && $reported !== null && $more !== null;
                foreach ($rows ?? [] as $row) {
                    $row = $this->readRow($row);
                    if (! array_key_exists('item_id', $row)) {
                        $complete = false;
                        continue;
                    }
                    $id = $this->id($row['item_id']);
                    $this->need(! isset($catalog[$id]), 'Identitas katalog Shopee ambigu.');
                    $catalog[$id] = $status;
                }
                $count += count($rows ?? []);
                $this->need($total === null || ($count <= $total && ($more !== true || $count < $total)), 'Jumlah produk Shopee tidak valid.');
                $this->requireReadFields($complete);
                if ($more) {
                    $this->requireReadFields($next !== null && $rows !== []);
                    $offset = $next;
                } else {
                    $this->requireReadFields($count === $total);
                }
            } while ($more);
        }

        return $catalog;
    }

    private function gitaLinks(string $id): array
    {
        $owners = DB::table('marketplace_listings')->where('account_key', self::AGNI)->where('remote_product_id', $id)->pluck('stock_master_id');

        return DB::table('marketplace_listings')->where('account_key', self::GITA)->whereIn('stock_master_id', $owners)
            ->distinct()->pluck('remote_product_id')->map(fn ($product) => $this->id($product))->all();
    }

    private function gitaRelated(string $sourceId, array $source, array $target, array $links): bool
    {
        $sourceSku = trim($source['base']['item_sku']);
        $targetSku = trim($target['base']['item_sku']);
        $targetSkus = [$targetSku, ...array_column($target['variants'], 'seller_sku')];

        return in_array((string) $target['base']['item_id'], $links, true)
            || ($sourceSku !== '' && $sourceSku === $targetSku)
            || preg_grep('/^INT-'.preg_quote($sourceId, '/').'(?:-|$)/iD', $targetSkus) !== [];
    }

    private function sourceRead(string $targetShop, ?string $sourceShop = null): Closure
    {
        $sourceShop ??= $this->shop(self::AGNI);
        $this->need($sourceShop !== $targetShop, 'Toko Shopee sumber dan tujuan sama.');

        return $this->transport->prepareShopeeVariantRead(self::AGNI, $sourceShop);
    }

    public function checkGitaSource(string $targetShop, string $sourceShop, string $sourceId, string $modelId,
        string $sku, array $values): void
    {
        $source = $this->product($this->sourceRead($targetShop, $sourceShop), $sourceId);
        $this->assertSourceModel($source, $modelId, $sku, $values);
    }

    private function assertSourceModel(array $source, string $modelId, string $sku, array $values): void
    {
        $this->need(! in_array($source['base']['item_status'] ?? null, ['SELLER_DELETE', 'SHOPEE_DELETE'], true)
            && ($source['models'][$modelId]['model_sku'] ?? null) === $sku
            && ($source['variants'][$modelId]['variation_values'] ?? null) === $values, 'Varian sumber Agni berubah.');
    }

    private function shop(string $account): string
    {
        return $this->id($this->transport->context($account, false, 8)['shop_id'] ?? null);
    }

    private function channel(string $account): string
    {
        return match ($account) {
            self::AGNI => 'agni',
            self::GITA => 'gita',
            default => throw new DomainException('Akun Shopee tidak valid.'),
        };
    }

    private function id(mixed $id): string
    {
        $this->need((is_int($id) || is_string($id)) && ctype_digit((string) $id)
            && (int) $id > 0 && (string) (int) $id === (string) $id, 'ID Shopee tidak valid.');

        return (string) $id;
    }

    private function requireReadFields(bool $present): void
    {
        if (! $present) {
            throw new MobileVariantIncompleteRead('Data produk atau variasi Shopee tidak lengkap.');
        }
    }

    private function need(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new DomainException($message);
        }
    }
}
