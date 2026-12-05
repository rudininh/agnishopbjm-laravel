<?php

namespace App\Services;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class MobileVariantInterlock
{
    private const BUSY = 'Proses varian mobile masih aktif. Periksa status proses varian.';

    /** Legacy and mobile starts take the same source row lock before reserving work. */
    public static function lockSource(string $product): object
    {
        $id = MobileVariantInput::canonicalDecimalId($product);
        DB::table('mobile_variant_guards')->insertOrIgnore(['source_product_id' => $id]);
        return DB::table('mobile_variant_guards')->where('source_product_id', $id)->lockForUpdate()->firstOrFail();
    }

    public static function assertLegacyStartAvailable(string $source): void
    {
        abort_if(self::lockSource($source)->run_id !== null, 409, self::BUSY);
    }

    public static function assertSourceAvailable(string $product): void
    {
        if (DB::table('mobile_variant_guards')->where('source_product_id', MobileVariantInput::canonicalDecimalId($product))
            ->whereNotNull('run_id')->exists()) {
            throw new ConflictHttpException(self::BUSY);
        }
    }

    public static function claimSource(string $product): Lock
    {
        $lock = Cache::lock('mobile-variant-admission:'.MobileVariantInput::canonicalDecimalId($product), 900);
        abort_unless($lock->get(), 409, 'Perubahan varian produk sedang berjalan. Coba lagi setelah proses selesai.');
        return $lock;
    }

    public static function duringShopeeWrite(string $shop, string $product, callable $write): mixed
    {
        // Compare the signed shop, since legacy requests can supply credentials and a different account label.
        [$agni, $gita] = MobileVariantRunService::ACCOUNT_KEYS;
        $accounts = DB::table('shopee_tokens')->where('shop_id', $shop)->whereRaw('is_active IS TRUE')->pluck('account_key');
        $sources = $accounts->contains($agni) ? [$product] : [];
        if ($accounts->contains($gita)) {
            $linked = DB::table('marketplace_listings as t')->join('marketplace_listings as s', 's.stock_master_id', '=', 't.stock_master_id')
                ->where('t.account_key', $gita)->where('t.remote_product_id', $product)
                ->where('s.account_key', $agni)->pluck('s.remote_product_id');
            $sources = array_unique([...$sources, ...$linked]);
        }

        $locks = [];
        try {
            foreach ($sources as $source) {
                $locks[] = self::claimSource($source);
                self::assertSourceAvailable($source);
            }
            if ($accounts->contains($gita)) {
                self::assertTargetAvailable($gita, $product, $shop);
            }
            return $write();
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
    }

    public static function assertTargetAvailable(string $account, string $product, ?string $shop = null): void
    {
        $active = DB::table('mobile_variant_guards as g')->join('mobile_variant_runs as r', 'r.id', '=', 'g.run_id');
        $path = 'r.state->plan->accounts->'.$account;
        $pinned = (clone $active)->where($path.'->product_id', $product);
        if ($shop !== null) {
            $pinned->where($path.'->shop_id', $shop);
        }
        if ($pinned->exists()) {
            throw new ConflictHttpException(self::BUSY);
        }

        // A draft can already have a linked destination before its first marketplace read.
        $mapped = $active->join('marketplace_listings as s', 's.remote_product_id', '=', 'g.source_product_id')
            ->join('marketplace_listings as t', 's.stock_master_id', '=', 't.stock_master_id')
            ->where('s.account_key', MobileVariantRunService::ACCOUNT_KEYS[0])
            ->where('t.account_key', $account)->where('t.remote_product_id', $product);
        if ($mapped->exists()) {
            throw new ConflictHttpException(self::BUSY);
        }
    }

    public static function assertTiktokStepAvailable(object $run): void
    {
        if ($run->attempted_at !== null) {
            return; // Previously submitted edits still need their readback.
        }
        self::assertSourceAvailable($run->source_product_id);
        if ($run->target_product_id !== null) {
            self::assertTargetAvailable(MobileVariantRunService::ACCOUNT_KEYS[2], $run->target_product_id);
        }
    }
}
