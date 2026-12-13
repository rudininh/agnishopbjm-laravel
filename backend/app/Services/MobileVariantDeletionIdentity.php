<?php

namespace App\Services;

use DomainException;

final class MobileVariantDeletionIdentity
{
    private const ORDER = ['shopee-gitacollectionbjm', 'tiktok-agnishopbjm', 'shopee-agnishopbjm'];

    public function prepare(string $sourceVariantId, array $source, array $gita, array $tiktok, array $owner): array
    {
        $stockId = $owner['stock_master_id'] ?? null;
        $this->need(is_int($stockId) && $stockId > 0 && ctype_digit($sourceVariantId), 'Pemilik stok varian tidak jelas.');
        $snapshots = [
            'shopee-agnishopbjm' => $source,
            'shopee-gitacollectionbjm' => $gita,
            'tiktok-agnishopbjm' => $tiktok,
        ];
        foreach ($snapshots as $account => $snapshot) {
            $this->validateSnapshot($account, $snapshot);
        }

        $sourceId = (string) $source['product_id'];
        $this->need($sourceId !== '', 'Produk Agni tidak ditemukan.');
        $sourceVariant = $this->variantById($source['variants'], $sourceVariantId);
        $this->need($sourceVariant !== null && trim($sourceVariant['seller_sku']) !== '', 'Varian Agni tidak ditemukan.');
        $sku = $sourceVariant['seller_sku'];
        $listing = $owner['listings']['shopee-agnishopbjm'] ?? null;
        $this->need($this->listingMatches($listing, $sourceId, $sourceVariantId, $sku), 'Relasi Stock Master dan Agni tidak sesuai.');
        $this->need(count($source['variants']) > 1, 'Varian terakhir produk Agni tidak dapat dihapus.');

        $pins = [];
        foreach ($snapshots as $account => $snapshot) {
            $productId = $snapshot['product_id'] === null ? null : (string) $snapshot['product_id'];
            $linked = $owner['listings'][$account] ?? null;
            $targetId = $account === 'shopee-agnishopbjm' ? $sourceVariantId : ($linked['variant_id'] ?? null);
            $this->need($account === 'shopee-agnishopbjm' || $linked === null || $productId === null
                || (string) $linked['product_id'] === $productId, 'Relasi produk tujuan berubah.');
            $target = $productId === null || $targetId === null ? null : $this->variantById($snapshot['variants'], (string) $targetId);
            $sameSku = array_values(array_filter($snapshot['variants'], static fn (array $v): bool => $v['seller_sku'] === $sku));
            $this->need($target !== null || $sameSku === [], 'SKU target ada tanpa relasi ID yang pasti.');
            foreach ($snapshot['sku_owners'] ?? [] as $remote) {
                if (($remote['seller_sku'] ?? null) === $sku) {
                    $this->need($target !== null && (string) ($remote['product_id'] ?? '') === $productId
                        && (string) ($remote['variant_id'] ?? '') === (string) $targetId,
                        'SKU target dimiliki varian lain.');
                }
            }
            if ($target !== null) {
                $this->need($this->listingMatches($linked, $productId, (string) $targetId, $sku)
                    && $target['seller_sku'] === $sku
                    && $this->combination($target['variation_values'] ?? []) === $this->combination($sourceVariant['variation_values'] ?? []),
                    'Identitas varian tujuan tidak sesuai.');
                $this->need(count($snapshot['variants']) > 1, 'Varian terakhir produk tujuan tidak dapat dihapus.');
            }
            $survivors = array_values(array_filter($snapshot['variants'], static fn (array $v): bool => $v['id'] !== $targetId));
            $pins[$account] = [
                'account_key' => $account,
                'shop_id' => (string) $snapshot['shop_id'],
                'product_id' => $productId,
                'variant_id' => $target === null ? null : (string) $targetId,
                'status' => $target === null ? 'absent' : 'present',
                'survivor_fingerprint' => $this->fingerprint($survivors),
            ];
        }

        $plan = ['order' => self::ORDER, 'stock_master_id' => $stockId,
            'source_product_id' => $sourceId, 'source_variant_id' => $sourceVariantId,
            'seller_sku' => $sku, 'pins' => $pins];
        $plan['revision'] = $this->fingerprint($plan);

        return $plan;
    }

    public function verifyAbsent(array $before, array $after, string $variantId): bool
    {
        if (! ($before['complete'] ?? false) || ! ($after['complete'] ?? false)
            || ($before['account_key'] ?? null) !== ($after['account_key'] ?? null)
            || ($before['shop_id'] ?? null) !== ($after['shop_id'] ?? null)
            || ($before['product_id'] ?? null) !== ($after['product_id'] ?? null)
            || ! is_array($before['variants'] ?? null) || ! is_array($after['variants'] ?? null)) {
            return false;
        }
        $survivors = array_values(array_filter($before['variants'], static fn (array $v): bool => $v['id'] !== $variantId));
        if (count($survivors) === count($before['variants'])
            || $this->variantById($after['variants'], $variantId) !== null) {
            return false;
        }
        return $this->fingerprint($survivors) === $this->fingerprint($after['variants']);
    }

    private function validateSnapshot(string $account, array $snapshot): void
    {
        $this->need(($snapshot['account_key'] ?? null) === $account && ($snapshot['complete'] ?? false) === true
            && is_string($snapshot['shop_id'] ?? null) && $snapshot['shop_id'] !== ''
            && array_key_exists('product_id', $snapshot)
            && is_array($snapshot['variants'] ?? null) && array_is_list($snapshot['variants']), 'Snapshot akun tidak lengkap.');
        $ids = [];
        foreach ($snapshot['variants'] as $variant) {
            $id = $variant['id'] ?? null;
            $this->need(is_string($id) && ctype_digit($id) && ! isset($ids[$id])
                && is_string($variant['seller_sku'] ?? null)
                && is_array($variant['variation_values'] ?? null), 'Identitas varian akun tidak lengkap.');
            $ids[$id] = true;
        }
        $this->need($snapshot['product_id'] !== null || $snapshot['variants'] === [], 'Produk tujuan tidak lengkap.');
    }

    private function listingMatches(?array $listing, string $product, string $variant, string $sku): bool
    {
        return $listing !== null && ($listing['is_active'] ?? false) === true
            && (string) ($listing['product_id'] ?? '') === $product
            && (string) ($listing['variant_id'] ?? '') === $variant
            && ($listing['seller_sku'] ?? null) === $sku;
    }

    private function variantById(array $variants, string $id): ?array
    {
        foreach ($variants as $variant) {
            if (($variant['id'] ?? null) === $id) return $variant;
        }
        return null;
    }

    private function combination(array $values): array
    {
        $pairs = [];
        foreach ($values as $value) {
            $this->need(is_string($value['name'] ?? null) && is_string($value['value'] ?? null), 'Pilihan varian tidak lengkap.');
            $pairs[] = [mb_strtolower(trim($value['name'])), mb_strtolower(trim($value['value']))];
        }
        sort($pairs);
        return $pairs;
    }

    private function fingerprint(array $value): string
    {
        $canonical = function (array $rows) use (&$canonical): array {
            foreach ($rows as &$row) {
                if (is_array($row)) $row = $canonical($row);
            }
            unset($row);
            if (array_is_list($rows)) {
                usort($rows, static fn ($a, $b): int => strcmp(json_encode($a), json_encode($b)));
            } else {
                ksort($rows, SORT_STRING);
            }
            return $rows;
        };
        return hash('sha256', json_encode($canonical($value), JSON_THROW_ON_ERROR));
    }

    private function need(bool $condition, string $message): void
    {
        if (! $condition) throw new DomainException($message);
    }
}
