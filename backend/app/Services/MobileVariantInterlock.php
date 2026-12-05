<?php

namespace App\Services;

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

    public static function assertShopeeAvailable(string $shop, string $product): void
    {
        // Compare the signed shop, since legacy requests can supply credentials and a different account label.
        [$agni, $gita] = MobileVariantRunService::ACCOUNT_KEYS;
        $accounts = DB::table('shopee_tokens')->where('shop_id', $shop)->whereRaw('is_active IS TRUE')->pluck('account_key');
        if ($accounts->isEmpty() || $accounts->contains($agni)) {
            self::assertSourceAvailable($product);
        }
        if ($accounts->isEmpty() || $accounts->contains($gita)) {
            self::assertTargetAvailable($gita, $product, $shop);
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
