<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class MobileVariantIdentity
{
    public function prepare(array $draft, array $snapshots): array
    {
        $agni = MobileVariantRunService::ACCOUNT_KEYS[0];
        $editing = $draft['operation'] === 'edit';
        $product = $draft['source_product_id'];
        $variant = $draft['source_variant_id'] ?? null;
        $owner = $editing ? $this->remoteOwner($agni, $product, $variant) : null;
        $oldSku = collect($snapshots[$agni]['variants'] ?? [])->firstWhere('id', $variant)['seller_sku'] ?? null;
        $accounts = [];
        foreach (MobileVariantRunService::ACCOUNT_KEYS as $key) {
            $snapshot = $snapshots[$key] ?? [];
            $listing = $owner === null ? null : DB::table('marketplace_listings')
                ->where('stock_master_id', $owner)->where('account_key', $key)->first();
            $accounts[$key] = $this->classify($key, $snapshot, $draft, $listing, $owner, $oldSku);
        }

        return array_merge($draft, [
            'source' => $accounts[$agni], 'accounts' => $accounts, 'stock_master_id' => $owner,
            'product_name' => $snapshots[$agni]['product_name'] ?? null,
            'variant_name' => implode(' / ', array_column($draft['variation_values'], 'value')),
        ]);
    }

    private function remoteOwner(string $account, string $product, string $variant): ?int
    {
        $id = DB::table('marketplace_listings')->where('account_key', $account)
            ->where('remote_product_id', $product)->where('remote_variant_id', $variant)->value('stock_master_id');

        return $id === null ? null : (int) $id;
    }

    private function classify(string $key, array $snapshot, array $draft, ?object $listing, ?int $owner, ?string $oldSku): array
    {
        $product = isset($snapshot['product_id']) ? (string) $snapshot['product_id'] : null;
        $base = ['account_key' => $key, 'shop_id' => $snapshot['shop_id'] ?? null, 'product_id' => $product, 'variant_id' => null];
        $blocked = fn (string $reason) => $base + ['action' => 'blocked', 'reason' => $reason];
        $source = $key === MobileVariantRunService::ACCOUNT_KEYS[0];
        $editing = $draft['operation'] === 'edit';
        if (empty($base['shop_id']) || ! array_key_exists('product_id', $snapshot)
            || ! is_array($snapshot['variants'] ?? null) || ! is_array($snapshot['sku_owners'] ?? null)) {
            return $blocked('Snapshot akun tidak lengkap.');
        }
        if (($source && $product !== $draft['source_product_id'])
            || ($listing && (! $listing->is_active || $product !== (string) $listing->remote_product_id))) {
            return $blocked('Relasi produk tidak sesuai.');
        }
        if ($source && $editing && $owner === null) {
            return $blocked('Pemilik stok varian sumber tidak ditemukan.');
        }
        $candidateId = $listing ? (string) $listing->remote_variant_id : null;
        $skus = array_filter([$draft['seller_sku'], $oldSku], fn ($sku) => $sku !== null && $sku !== '');
        $matches = [];
        $variants = [];
        $combination = $this->combination($draft['variation_values']);
        foreach ($snapshot['variants'] as $variant) {
            $id = (string) $variant['id'];
            if ($id === '' || isset($variants[$id])) {
                return $blocked('ID varian ambigu.');
            }
            if ($id !== $candidateId && $this->combination($variant['variation_values']) === $combination) {
                return $blocked('Kombinasi variasi sudah digunakan.');
            }
            $variants[$id] = $variant;
            if (in_array($variant['seller_sku'], $skus, true)) {
                $matches[] = $id;
            }
        }
        if (count($matches) > 1 || ($candidateId !== null && (! isset($variants[$candidateId])
            || ($matches && $matches[0] !== $candidateId)))) {
            return $blocked('Identitas varian tidak sesuai.');
        }
        if ($candidateId === null && $matches) {
            return $blocked('SKU sudah digunakan.');
        }
        foreach ($snapshot['sku_owners'] as $remote) {
            if (in_array($remote['seller_sku'], $skus, true)
                && ((string) $remote['product_id'] !== $product || (string) $remote['variant_id'] !== $candidateId)) {
                return $blocked('SKU dimiliki varian lain.');
            }
        }
        if ($product === null) {
            return $variants ? $blocked('Produk varian tidak diketahui.') : $base + ['action' => 'skip', 'reason' => 'Produk tujuan tidak ditemukan.'];
        }
        if ($candidateId !== null) {
            $remoteOwner = $this->remoteOwner($key, $product, $candidateId);
            if ($remoteOwner !== null && $remoteOwner !== $owner) {
                return $blocked('Relasi varian dimiliki stok lain.');
            }
            $base['variant_id'] = $candidateId;

            return $base + ['action' => 'edit', 'reason' => null];
        }

        return $base + ['action' => 'add', 'reason' => null];
    }

    private function combination(array $values): array
    {
        $pairs = [];
        foreach ($values as $value) {
            $pairs[] = [mb_strtolower(trim($value['name'])), mb_strtolower(trim($value['value']))];
        }
        usort($pairs, static fn (array $left, array $right): int =>
            strcmp($left[0], $right[0]) ?: strcmp($left[1], $right[1])
        );

        return $pairs;
    }
}
