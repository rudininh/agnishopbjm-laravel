<?php

namespace App\Services;

use Closure;
use DomainException;

final class MobileVariantDeletionGateway
{
    public function __construct(
        private MobileVariantShopeeGateway $shopee,
        private MobileVariantTiktokGateway $tiktok,
        private OrphanVariantGateway $products,
        private StockHubTiktokVariantGateway $tiktokReadback,
        private TiktokPartialEditSkuPayloadBuilder $tiktokPayload,
        private MobileVariantDeletionIdentity $identity,
        private StockHubTiktokPackageTemplate $packages,
    ) {}

    public function snapshot(string $accountKey, string $sourceProductId): array
    {
        if (! in_array($accountKey, MobileVariantRunService::ACCOUNT_KEYS, true)
            || ! ctype_digit($sourceProductId)) {
            throw new DomainException('Identitas akun atau produk tidak valid.');
        }
        $budget = new MobileVariantScanBudget($accountKey === 'tiktok-agnishopbjm' ? 360 : 180);
        $raw = $accountKey === 'tiktok-agnishopbjm'
            ? $this->tiktok->snapshot(['source_product_id' => $sourceProductId], $budget, forDeletion: true)
            : $this->shopee->snapshot($accountKey, ['source_product_id' => $sourceProductId], $budget);
        if (! is_string($raw['shop_id'] ?? null) || $raw['shop_id'] === ''
            || ! array_key_exists('product_id', $raw) || ! is_array($raw['variants'] ?? null)
            || ! array_is_list($raw['variants']) || ! is_array($raw['sku_owners'] ?? null)) {
            throw new MobileVariantIncompleteRead('Snapshot akun tidak lengkap.');
        }
        $productId = $raw['product_id'] === null ? null : (string) $raw['product_id'];
        if ($productId === null) {
            if ($raw['variants'] !== []) throw new MobileVariantIncompleteRead('Produk tujuan tidak lengkap.');
            return ['account_key' => $accountKey, 'shop_id' => $raw['shop_id'],
                'source_product_id' => $sourceProductId, 'product_id' => null, 'complete' => true, 'variants' => [],
                'sku_owners' => $raw['sku_owners'], 'detail' => null];
        }

        if ($accountKey === 'tiktok-agnishopbjm') {
            $detail = $raw['detail'] ?? null;
            if (! is_array($detail) || (string) ($detail['id'] ?? '') !== $productId) {
                throw new MobileVariantIncompleteRead('Detail produk TikTok tidak lengkap.');
            }
            return ['account_key' => $accountKey, 'shop_id' => $raw['shop_id'],
                'source_product_id' => $sourceProductId, 'product_id' => $productId, 'complete' => true,
                'variants' => $raw['variants'], 'sku_owners' => $raw['sku_owners'],
                'name' => $detail['title'] ?? '', 'detail' => $detail];
        }

        $detail = $this->products->accountProduct($accountKey, $productId);
        if (! ($detail['complete'] ?? false) || ($detail['shop_id'] ?? null) !== $raw['shop_id']
            || $this->identities($detail['variants'] ?? []) !== $this->identities($raw['variants'])) {
            throw new MobileVariantIncompleteRead('Detail produk berubah selama pemeriksaan.');
        }

        return ['account_key' => $accountKey, 'shop_id' => $raw['shop_id'],
            'source_product_id' => $sourceProductId, 'product_id' => $productId, 'complete' => true, 'variants' => $raw['variants'],
            'sku_owners' => $raw['sku_owners'], 'name' => $detail['name'] ?? '', 'detail' => $detail['detail']];
    }

    public function readback(string $sourceProductId, array $pin): array
    {
        $account = $pin['account_key'];
        if ($account !== 'tiktok-agnishopbjm') {
            return $this->snapshot($account, $sourceProductId);
        }

        $shop = $pin['shop_id'];
        $product = $this->tiktokReadback->target($pin['product_id'], normalizeMeasurements: true, expectedShopId: $shop);
        $this->tiktokReadback->assertTargetShop($shop);
        $variants = array_map(static fn (array $sku): array => ['id' => (string) $sku['id']], $product['skus']);
        return ['account_key' => $account, 'product_id' => $pin['product_id'], 'shop_id' => $shop,
            'complete' => true, 'variants' => $variants, 'detail' => $product];
    }

    public function contract(array $snapshot, ?string $excludedVariant, bool $normalizeMeasurements = true,
        bool $stableImageUrls = true): string
    {
        $detail = $snapshot['detail'];
        if ($detail === null) return hash('sha256', '[]');

        if ($snapshot['account_key'] === 'tiktok-agnishopbjm') {
            $rows = $this->tiktokPayload->retainedSkus($detail, $excludedVariant === null ? [] : [$excludedVariant]);
            if ($stableImageUrls) {
                // TikTok rotates delivery URLs between reads. Only compare the stable image metadata.
                foreach ($rows as $index => $row) {
                    foreach ($row['sales_attributes'] as $key => $attribute) {
                        $uri = $attribute['sku_img']['uri'] ?? null;
                        if (!is_string($uri) || trim($uri) === '' || str_contains($uri, '://')) continue;
                        unset($rows[$index]['sales_attributes'][$key]['sku_img']['urls'],
                            $rows[$index]['sales_attributes'][$key]['sku_img']['thumb_urls']);
                    }
                }
            }
            if ($normalizeMeasurements) {
                foreach ($rows as &$row) {
                    foreach (['weight', 'dimensions'] as $kind) {
                        $field = 'sku_'.$kind;
                        if (isset($row[$field])) $row[$field] = $this->packages->canonicalMeasurement($row[$field], $kind);
                    }
                }
                unset($row);
            }
        } else {
            $rows = array_values(array_filter($detail['models'], static fn (array $model): bool =>
                (string) $model['model_id'] !== $excludedVariant));
        }
        return $this->identity->fingerprint($rows);
    }

    public function prepareDelete(string $accountKey, array $snapshot, string $variantId, string $runId): Closure
    {
        $productId = $snapshot['product_id'] ?? null;
        $sourceId = $snapshot['source_product_id'] ?? null;
        $variants = $snapshot['variants'] ?? null;
        if (! in_array($accountKey, MobileVariantRunService::ACCOUNT_KEYS, true)
            || ($snapshot['account_key'] ?? null) !== $accountKey || ($snapshot['complete'] ?? false) !== true
            || ! is_string($productId) || ! ctype_digit($productId)
            || ! is_string($sourceId) || ! ctype_digit($sourceId)
            || ! is_array($variants) || count($variants) < 2 || ! ctype_digit($variantId)
            || count(array_filter($variants, static fn (array $row): bool => ($row['id'] ?? null) === $variantId)) !== 1) {
            throw new DomainException('Snapshot varian yang akan dihapus tidak sesuai.');
        }
        if ($accountKey === 'shopee-agnishopbjm') {
            if ($productId !== $sourceId) throw new DomainException('Produk sumber Agni tidak sesuai.');
            return $this->products->prepareAgniDelete($productId, $snapshot, $variantId, $runId);
        }
        return $this->products->prepareDelete($accountKey, [
            'account_key' => $accountKey, 'source_product_id' => $sourceId,
            'target_product_id' => $productId, 'target_variants' => $variants, 'target_shop_id' => $snapshot['shop_id'] ?? null,
            'target_detail' => $snapshot['detail'] ?? null,
        ], [$variantId], $runId);
    }

    private function identities(array $variants): array
    {
        $ids = [];
        foreach ($variants as $variant) {
            if (! is_string($variant['id'] ?? null) || ! ctype_digit($variant['id'])
                || ! is_string($variant['seller_sku'] ?? null) || isset($ids[$variant['id']])) {
                throw new MobileVariantIncompleteRead('Identitas varian produk tidak lengkap.');
            }
            $ids[$variant['id']] = $variant['seller_sku'];
        }
        ksort($ids, SORT_STRING);
        return $ids;
    }
}
