<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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

    /** A database transaction or OS file handle owns admission, including long Shopee batches. */
    public static function claimSources(array $products, bool $shared = false): Closure
    {
        $busy = 'Perubahan varian produk sedang berjalan. Coba lagi setelah proses selesai.';
        $connection = DB::connection();
        $keys = array_map(static fn ($id) => 'mobile-variant-admission:'.MobileVariantInput::canonicalDecimalId($id), $products);
        if ($keys && $connection->getDriverName() === 'pgsql') {
            // Mobile already owns its draft transaction. Legacy HTTP uses an independent
            // transaction so a pooled backend stays pinned without changing legacy commits.
            $owner = $shared ? $connection : app('db.factory')->make($connection->getConfig());
            if (! $shared) {
                $owner->beginTransaction();
            }
            try {
                $owner->statement('SET LOCAL idle_in_transaction_session_timeout = 0');
                $fn = $shared ? 'pg_try_advisory_xact_lock_shared' : 'pg_try_advisory_xact_lock';
                foreach ($keys as $key) {
                    $row = $owner->selectOne("SELECT CASE WHEN {$fn}(hashtextextended(?, 0)) THEN 1 ELSE 0 END AS held", [$key]);
                    abort_unless((int) $row->held === 1, 409, $busy);
                }
            } catch (\Throwable $error) {
                if (! $shared) {
                    $owner->rollBack();
                }
                throw $error;
            }
            return static function () use ($owner, $shared): void {
                if (! $shared) {
                    $owner->rollBack();
                }
            };
        }

        // SQLite workers coordinate on the filesystem that holds their shared database.
        $database = $connection->getDatabaseName();
        $directory = $database === ':memory:' ? storage_path('framework/cache/data/mobile-variants') : $database.'.variant-locks';
        $files = [];
        foreach ($keys as $key) {
            File::ensureDirectoryExists($directory);
            $file = fopen($directory.'/'.hash('sha256', $key).'.lock', 'c+');
            abort_if($file === false, 503, 'Koordinasi perubahan varian tidak tersedia.');
            $files[] = $file;
            abort_unless(flock($file, ($shared ? LOCK_SH : LOCK_EX) | LOCK_NB), 409, $busy);
        }
        return static function () use ($files): void {
            foreach ($files as $file) {
                fclose($file);
            }
        };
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

        $release = self::claimSources($sources);
        try {
            foreach ($sources as $source) {
                self::assertSourceAvailable($source);
            }
            if ($accounts->contains($gita)) {
                self::assertTargetAvailable($gita, $product, $shop);
            }
            return $write();
        } finally {
            $release();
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
