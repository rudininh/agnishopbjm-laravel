<?php

namespace App\Services;

use DomainException;

final class MobileVariantDeletionGateway
{
    public function __construct(
        private MobileVariantShopeeGateway $shopee,
        private MobileVariantTiktokGateway $tiktok,
        private OrphanVariantGateway $products,
    ) {}

    public function snapshot(string $accountKey, string $sourceProductId): array
    {
        if (! in_array($accountKey, MobileVariantRunService::ACCOUNT_KEYS, true)
            || ! ctype_digit($sourceProductId)) {
            throw new DomainException('Identitas akun atau produk tidak valid.');
        }
        $budget = new MobileVariantScanBudget($accountKey === 'tiktok-agnishopbjm' ? 360 : 180);
        $raw = $accountKey === 'tiktok-agnishopbjm'
            ? $this->tiktok->snapshot(['source_product_id' => $sourceProductId], $budget)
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

        $detail = $this->products->accountProduct($accountKey, $productId);
        if (! ($detail['complete'] ?? false) || ($detail['shop_id'] ?? null) !== $raw['shop_id']
            || $this->identities($detail['variants'] ?? []) !== $this->identities($raw['variants'])) {
            throw new MobileVariantIncompleteRead('Detail produk berubah selama pemeriksaan.');
        }

        return ['account_key' => $accountKey, 'shop_id' => $raw['shop_id'],
            'source_product_id' => $sourceProductId, 'product_id' => $productId, 'complete' => true, 'variants' => $raw['variants'],
            'sku_owners' => $raw['sku_owners'], 'detail' => $detail['detail']];
    }

    public function delete(string $accountKey, array $snapshot, string $variantId, string $runId): void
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
            $this->products->deleteAgni($productId, $snapshot, $variantId, $runId);
            return;
        }
        $this->products->delete($accountKey, [
            'account_key' => $accountKey, 'source_product_id' => $sourceId,
            'target_product_id' => $productId, 'target_variants' => $variants,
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
