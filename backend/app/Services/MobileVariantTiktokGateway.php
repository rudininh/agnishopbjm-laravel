<?php

namespace App\Services;

use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MobileVariantTiktokGateway
{
    private const ACCOUNT = StockHubTiktokProductGateway::TARGET;
    public const UNSUPPORTED_PRESALE = 'Aturan prapesan untuk SKU TikTok baru belum dapat dipastikan.';

    public function __construct(
        private StockHubTiktokVariantGateway $variants,
        private StockHubTiktokProductGateway $products,
        private StockHubTiktokVariantPayload $payload,
        private MarketplaceStockMirrorTransport $transport,
    ) {}

    public function snapshot(array $draft, ?MobileVariantScanBudget $budget = null, bool $forDeletion = false): array
    {
        $shop = $this->variants->targetShop();
        $sourceId = $draft['source_product_id'];
        $source = $this->variants->source($sourceId);
        if (isset($draft['verified_source'])) {
            $pin = $draft['verified_source'];
            $variant = collect($source['variants'])->first(fn ($row) => $row['id'] === $pin['variant_id']);
            $this->need($source['shop_id'] === $pin['shop_id'] && $variant !== null && $variant['seller_sku'] === $draft['seller_sku'],
                'Identitas varian sumber Agni berubah.');
            $values = array_column($variant['attributes'], 'value_name', 'name');
            $expected = array_column($draft['variation_values'], 'value', 'name');
            ksort($values, SORT_STRING);
            ksort($expected, SORT_STRING);
            $this->need($values === $expected, 'Pilihan variasi sumber Agni berubah.');
        }
        $linked = DB::table('marketplace_listings as s')->join('marketplace_listings as t', 's.stock_master_id', '=', 't.stock_master_id')
            ->where('s.account_key', StockHubTiktokProductGateway::SOURCE)->where('s.remote_product_id', $sourceId)
            ->where('t.account_key', self::ACCOUNT)->pluck('t.remote_product_id')->all();
        if (Schema::hasColumn('sku_mappings', 'tiktok_product_id')) {
            $linked = array_merge($linked, DB::table('sku_mappings')->where('shopee_item_id', $sourceId)
                ->whereNotNull('tiktok_product_id')->where('tiktok_product_id', '<>', '')->pluck('tiktok_product_id')->all());
        }
        $owners = $seen = $cursors = $matches = $titles = [];
        $cursor = $total = null;
        do {
            $budget?->check();
            $page = $forDeletion ? $this->products->page($cursor, $shop) : $this->products->page($cursor);
            if ($page['total'] !== null) {
                $this->need(ctype_digit((string) $page['total']) && ($total === null || $total === (int) $page['total']), 'Jumlah katalog TikTok berubah.');
                $total = (int) $page['total'];
            }
            foreach ($page['ids'] as $id) {
                $this->need(! isset($seen[$id]), 'Produk TikTok berulang.');
                $seen[$id] = true;
                foreach ([false, true] as $review) {
                    $budget?->check();
                    $p = $forDeletion ? $this->products->target($id, $review, $shop) : $this->products->target($id, $review);
                    foreach ($p['skus'] as $sku) {
                        $owners[] = ['product_id' => $id, 'variant_id' => (string) $sku['id'], 'seller_sku' => $sku['seller_sku']];
                    }
                    $relation = $this->products->duplicate($source, $p);
                    if ($relation === 'exists' || in_array($id, $linked)) {
                        $matches[$id] = $id;
                    } elseif ($relation === 'ambiguous') {
                        $titles[$id] = true;
                    }
                }
            }
            $cursor = $page['next'];
            $this->need($cursor === null || ! isset($cursors[$cursor]), 'Paginasi TikTok berulang.');
            $cursors[$cursor] = true;
        } while ($cursor !== null);
        $linkedParentAbsent = $forDeletion && count(array_unique($linked)) === 1
            && $matches === [] && $titles === [] && array_intersect($linked, array_keys($seen)) === [];
        $this->need(($total === null || $total === count($seen)) && ($linkedParentAbsent || ! array_diff($linked, $matches))
            && count($matches) <= 1 && ($matches || ! $titles), 'Relasi produk TikTok tidak pasti.');
        $id = array_values($matches)[0] ?? null;
        $budget?->check();
        $target = $id === null ? null : ($forDeletion
            ? $this->variants->target($id, normalizeMeasurements: true, expectedShopId: $shop)
            : $this->variants->target($id));
        $rows = $target === null ? [] : $this->payload->retained($target, true);
        $this->variants->assertTargetShop($shop);
        return ['shop_id' => $shop, 'product_id' => $id, 'sku_owners' => array_values(array_unique($owners, SORT_REGULAR)),
            ...($forDeletion ? ['detail' => $target] : []),
            'addition_contract' => $rows ? $this->additionContract($rows) : null,
            'variants' => array_map(fn ($r) => ['id' => $r['id'], 'seller_sku' => $r['seller_sku'],
                'variation_values' => array_map(fn ($a) => ['name' => $a['name'], 'value' => $a['value_name']], $r['sales_attributes'])], $rows)];
    }

    private function additionContract(array $rows): array
    {
        $ambiguous = $invalid = [];
        foreach (['sku_weight' => 'weight', 'sku_dimensions' => 'dimensions'] as $field => $kind) {
            $reference = $rows[0][$field] ?? null;
            if (is_array($reference)) { ksort($reference, SORT_STRING); }
            $different = false;
            foreach ($rows as $row) {
                $measurement = $row[$field] ?? null;
                if (is_array($measurement)) { ksort($measurement, SORT_STRING); }
                if (! $this->validPackage($measurement, $kind)) { $invalid[$field] = $field; }
                $different = $different || $measurement !== $reference || ! $this->validPackage($measurement, $kind);
            }
            if ($different) { $ambiguous[] = $field; }
        }
        $presale = null;
        foreach ($rows as $row) {
            if (! isset($row['pre_sale'])) {
                continue;
            }
            if ($row['pre_sale'] !== ['type' => 'NONE']) {
                return ['ambiguous_fields' => $ambiguous, 'invalid_fields' => array_values($invalid),
                    'reason' => self::UNSUPPORTED_PRESALE, 'pre_sale' => null];
            }
            $presale = ['type' => 'NONE'];
        }
        return ['ambiguous_fields' => $ambiguous, 'invalid_fields' => array_values($invalid),
            'reason' => null, 'pre_sale' => $presale];
    }

    public function assertAdditionContract(array $draft, array $contract): void
    {
        $this->need($contract['reason'] === null, self::UNSUPPORTED_PRESALE);
        $missing = array_values(array_diff($contract['ambiguous_fields'], array_keys($draft)));
        if ($missing) {
            throw new MobileVariantCorrectionRequired($missing, 'Lengkapi ukuran paket untuk SKU TikTok baru.');
        }
    }

    public function prepare(array $draft, array $identity, ?array $snapshot = null): array
    {
        $this->need(($identity['account_key'] ?? null) === self::ACCOUNT && ctype_digit($identity['product_id'] ?? '')
            && in_array($identity['action'] ?? null, ['edit','add'], true), 'Identitas TikTok tidak sesuai.');
        $this->variants->assertTargetShop($identity['shop_id']);
        $this->assertOwnership($draft, $identity, $snapshot);
        $target = $this->variants->target($identity['product_id']);
        $before = $rows = $this->payload->retained($target, true);
        $edit = $identity['action'] === 'edit';
        $index = $edit ? array_search($identity['variant_id'], array_column($rows, 'id'), true) : count($rows);
        $this->need($index !== false, 'ID varian TikTok berubah.');
        $base = $rows[$index] ?? $rows[0];
        $row = $base;
        if (! $edit) {
            $contract = $this->additionContract($rows);
            $this->assertAdditionContract($draft, $contract);
            $identity['addition_contract'] = $contract;
            $packageFields = [];
            $packages = new StockHubTiktokPackageTemplate();
            foreach (['sku_weight' => 'weight', 'sku_dimensions' => 'dimensions'] as $field => $kind) {
                $provided = $draft[$field] ?? null;
                foreach ($rows as &$old) {
                    if ($this->validPackage($old[$field], $kind)) { continue; }
                    $this->need($this->validPackage($provided, $kind), 'Ukuran paket TikTok harus positif.');
                    $old[$field] = $packages->fillMissing($old[$field], $provided, $kind);
                }
                unset($old);
                $productField = 'package_'.$kind;
                if (! $this->validPackage($target[$productField] ?? null, $kind)) {
                    $candidate = $this->validPackage($provided, $kind) ? $provided : ($rows[0][$field] ?? null);
                    $this->need($this->validPackage($candidate, $kind), 'Ukuran paket produk TikTok harus positif.');
                    $packageFields[$productField] = $packages->fillMissing($target[$productField] ?? null, $candidate, $kind);
                }
            }
            $base = $rows[0];
            $row = $base;
            unset($row['id'], $row['pre_sale']);
            if ($contract['pre_sale'] !== null) {
                $row['pre_sale'] = $contract['pre_sale'];
            }
        }
        $row['seller_sku'] = $draft['seller_sku'];
        $schema = array_map(fn ($a) => ['id' => $a['id'], 'name' => $a['name']], $base['sales_attributes']);
        $attrs = $this->payload->mapAttributes(array_map(fn ($a) => ['name' => $a['name'], 'value_name' => $a['value']], $draft['variation_values']), $schema);
        foreach ($attrs as $i => $attr) {
            foreach ($rows as $old) {
                $existing = $old['sales_attributes'][$i];
                if ($existing['value_name'] === $attr['value_name']) {
                    $attrs[$i] = $existing;
                    break;
                }
            }
        }
        if (isset($draft['image_id'])) { $attrs[0]['sku_img'] = ['uri' => $draft['image_id']]; }
        $row['sales_attributes'] = $attrs;
        $price = $draft['prices']['tiktok'] ?? $draft['prices']['agni'] ?? null;
        $this->need(is_int($price) && $price > 0, 'Harga IDR TikTok tidak valid.');
        $row['price'] = ['amount' => (string) $price, 'currency' => 'IDR'];
        $stock = $draft['stock'] ?? ($edit ? null : ($draft['initial_stock'] ?? null));
        $this->need(is_int($stock) && $stock >= 0, 'Stok TikTok tidak valid.');
        $row['inventory'][0]['quantity'] = $stock;
        foreach (['sku_weight', 'sku_dimensions'] as $field) {
            $row[$field] = $draft[$field] ?? $row[$field];
        }
        foreach (['length', 'width', 'height'] as $side) {
            $row['sku_dimensions'][$side] = (string) $row['sku_dimensions'][$side];
        }
        $rows[$index] = $row;
        // A temporary ID lets the shared validator check the complete writable SKU set before TikTok assigns its ID.
        $validation = $rows;
        if (! $edit) { $validation[$index]['id'] = str_repeat('0', max(array_map('strlen', array_column($before, 'id'))) + 1); }
        $this->payload->retained(['skus' => $validation]);
        return $identity + ['source_product_id' => $draft['source_product_id'], 'seller_sku' => $row['seller_sku'], 'before' => $before,
            'before_product_packages' => array_intersect_key($target, array_flip(['package_weight', 'package_dimensions'])),
            'body' => ['save_mode' => 'LISTING', 'category_version' => 'v2', 'skus' => $rows, ...($packageFields ?? [])]];
    }

    private function assertOwnership(array $draft, array $identity, ?array $snapshot = null): void
    {
        $snapshot ??= $this->snapshot($draft);
        $this->need($snapshot['shop_id'] === $identity['shop_id'] && $snapshot['product_id'] === $identity['product_id'], 'Relasi produk TikTok berubah.');
        foreach ($snapshot['sku_owners'] as $owner) {
            $this->need($owner['seller_sku'] !== $draft['seller_sku'] || ($owner['product_id'] === $identity['product_id']
                && $owner['variant_id'] === ($identity['variant_id'] ?? null)), 'SKU TikTok dimiliki varian lain.');
        }
    }

    public function upload(array $asset): string
    {
        return ($this->prepareUpload($asset))();
    }

    public function prepareUpload(array $asset): Closure
    {
        $this->need(is_string($asset['bytes'] ?? null) && $asset['bytes'] !== '', 'Data gambar TikTok tidak tersedia.');
        return $this->transport->prepareTiktokImageUpload($asset['bytes'], 'ATTRIBUTE_IMAGE', retry: false, expectedShopId: $asset['shop_id'] ?? null);
    }

    public function prepareSubmission(array $plan): Closure
    {
        $this->need($plan['account_key'] === self::ACCOUNT, 'Akun TikTok berbeda.');
        $this->variants->assertTargetShop($plan['shop_id']);
        $target = $this->variants->target($plan['product_id']);
        $this->need($plan['before'] === $this->payload->retained($target, array_key_exists('before_product_packages', $plan))
            && $this->matchesBeforeProductPackages($plan, $target), 'Varian TikTok berubah sebelum pengiriman.');
        $this->assertOwnership($plan, $plan);
        $target = $this->variants->target($plan['product_id']);
        $this->need($plan['before'] === $this->payload->retained($target, array_key_exists('before_product_packages', $plan))
            && $this->matchesBeforeProductPackages($plan, $target), 'Varian TikTok berubah sebelum pengiriman.');
        $send = $this->variants->prepareEdit($plan['product_id'], $plan['shop_id']);

        return fn (): array => $send($plan['body']);
    }

    public function submit(array $plan): array
    {
        return ($this->prepareSubmission($plan))();
    }

    public function verify(array $plan): array
    {
        $result = ['product_id' => $plan['product_id'], 'variant_id' => null];
        try {
            $this->need($plan['account_key'] === self::ACCOUNT, 'Akun TikTok berbeda.');
            $this->variants->assertTargetShop($plan['shop_id']);
            $review = $this->products->target($plan['product_id'], true);
            $live = $this->products->target($plan['product_id']);
            $this->variants->assertTargetShop($plan['shop_id']);
            foreach (['weight', 'dimensions'] as $kind) {
                $field = 'package_'.$kind;
                if (isset($plan['body'][$field])) {
                    $this->need($this->validPackage($review[$field] ?? null, $kind)
                        && (new StockHubTiktokPackageTemplate())->matches($plan['body'][$field], $review[$field], $kind),
                        'Ukuran paket produk TikTok belum terverifikasi.');
                }
            }
            $id = $this->provenId($review, $plan);
            $status = $review['audit']['status'] ?? null;
            if ($id !== null && in_array($status, ['REJECTED','FAILED'], true)) {
                return ['status' => 'blocked', 'variant_id' => $id, 'product_id' => $plan['product_id']];
            }
            if ($id !== null && in_array($status, ['PENDING','AUDITING'], true)) {
                return ['status' => 'under_review', 'variant_id' => $id, 'product_id' => $plan['product_id']];
            }
            foreach (['weight', 'dimensions'] as $kind) {
                $field = 'package_'.$kind;
                if (isset($plan['body'][$field])) {
                    $this->need($this->validPackage($live[$field] ?? null, $kind)
                        && (new StockHubTiktokPackageTemplate())->matches($plan['body'][$field], $live[$field], $kind),
                        'Ukuran paket produk TikTok belum terverifikasi.');
                }
            }
            if ($id !== null && $status === 'APPROVED' && ($live['audit']['status'] ?? null) === 'APPROVED'
                && in_array($live['status'] ?? null, ['ACTIVATE','ACTIVE',4], true) && $id === $this->provenId($live, $plan)) {
                return ['status' => 'verified', 'variant_id' => $id, 'product_id' => $plan['product_id']];
            }
        } catch (DomainException|\RuntimeException $e) {
            return $result + ['status' => 'unverified', 'reason' => $e->getMessage()];
        }
        return $result + ['status' => 'unverified'];
    }

    private function provenId(array $product, array $plan): ?string
    {
        $actual = array_column($this->payload->retained($product), null, 'seller_sku');
        $expected = $plan['body']['skus'];
        if (count($expected) !== count($actual)) { return null; }
        foreach ($expected as $row) {
            $got = $actual[$row['seller_sku']] ?? null;
            if ($got === null || (isset($row['id']) && $got['id'] !== $row['id'])) { return null; }
            foreach ($row['sales_attributes'] as $i => $attr) {
                if (! isset($attr['value_id'])) { unset($got['sales_attributes'][$i]['value_id']); }
            }
            if ($got['sales_attributes'] !== $row['sales_attributes']) { return null; }
            if ($got['inventory'] !== $row['inventory']) { return null; }
            foreach (['sku_dimensions' => 'dimensions', 'sku_weight' => 'weight'] as $field => $kind) {
                $expected = $row[$field] ?? null;
                $observed = $got[$field] ?? null;
                if ($observed != $expected && (! is_array($expected) || ! is_array($observed)
                    || ! (new StockHubTiktokPackageTemplate())->matches($expected, $observed, $kind))) return null;
            }
            if (($got['pre_sale'] ?? null) != ($row['pre_sale'] ?? null)) return null;
            if ($row['seller_sku'] !== $plan['seller_sku']) {
                $actualPrice = $got['price'];
                $expectedPrice = $row['price'];
                ksort($actualPrice);
                ksort($expectedPrice);
                if ($actualPrice !== $expectedPrice) { return null; }
            }
            if (($got['price']['sale_price'] ?? $got['price']['amount']) !== ($row['price']['sale_price'] ?? $row['price']['amount'])) { return null; }
        }
        return $actual[$plan['seller_sku']]['id'] ?? null;
    }

    private function need(bool $condition, string $reason): void
    {
        if (! $condition) { throw new DomainException($reason); }
    }

    private function validPackage(mixed $value, string $kind): bool
    {
        return is_array($value) && (new StockHubTiktokPackageTemplate())->matches($value, $value, $kind);
    }

    private function matchesBeforeProductPackages(array $plan, array $target): bool
    {
        if (! array_key_exists('before_product_packages', $plan)) {
            return ! isset($plan['body']['package_weight']) && ! isset($plan['body']['package_dimensions']);
        }
        return $plan['before_product_packages'] === array_intersect_key($target,
            array_flip(['package_weight', 'package_dimensions']));
    }
}
