<?php

namespace App\Services;

use Closure;
use Illuminate\Database\Connection;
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

    public static function canPauseForDeletion(object $run, array $state): bool
    {
        return $run->operation === 'add' && $run->phase === 'prepare'
            && in_array($run->status, ['draft', 'running'], true)
            && !isset($run->stock_master_id) && !isset($run->source_variant_id)
            && empty($state['queued_by_server']) && !isset($state['plan'])
            && !DB::table('mobile_variant_attempts')->where('run_id', $run->id)->exists()
            && !DB::table('mobile_variant_queue')->where('run_id', $run->id)->exists()
            && !DB::table('mobile_variant_runs')->where('source_product_id', $run->source_product_id)
                ->where('status', 'queued')->exists();
    }

    public static function assertLegacyStartAvailable(string $source): void
    {
        $guard = self::lockSource($source);
        abort_if($guard->run_id !== null || $guard->delete_run_id !== null, 409, self::BUSY);
    }

    public static function assertSourceAvailable(string $product): void
    {
        $guard = DB::table('mobile_variant_guards')->where('source_product_id', MobileVariantInput::canonicalDecimalId($product))
            ->first(['run_id', 'delete_run_id']);
        if ($guard !== null && ($guard->run_id !== null
            || $guard->delete_run_id !== null)) {
            throw new ConflictHttpException(self::BUSY);
        }
    }

    public static function assertDeletionOwner(string $product, string $runId): void
    {
        $guard = DB::table('mobile_variant_guards')->where('source_product_id', MobileVariantInput::canonicalDecimalId($product))
            ->first(['run_id', 'delete_run_id']);
        if ($guard === null || $guard->run_id !== null || $guard->delete_run_id !== $runId) {
            throw new ConflictHttpException(self::BUSY);
        }
    }

    /** A database transaction or OS file handle owns admission, including long Shopee batches. */
    public static function claimSources(array $products, bool $shared = false): Closure
    {
        return self::claimKeys(self::admissionKeys($products), $shared);
    }

    public static function claimGitaTarget(string $shop, string $product): Closure
    {
        return self::claimKeys([self::shopeeTargetKey($shop, $product)], true);
    }

    public static function claimDeletionShopeeTargets(array $pins): Closure
    {
        $keys = [];
        foreach ($pins as $pin) {
            $product = $pin['product_id'] ?? $pin['listed_product_id'];
            if ($product !== null) $keys[] = self::shopeeTargetKey($pin['shop_id'], $product);
        }
        return self::claimKeys(array_unique($keys), true);
    }

    private static function shopeeTargetKey(string $shop, string $product): string
    {
        return 'mobile-variant-admission:gita:'.MobileVariantInput::canonicalDecimalId($shop)
            .':'.MobileVariantInput::canonicalDecimalId($product);
    }

    private static function claimKeys(array $keys, bool $shared): Closure
    {
        $busy = 'Perubahan varian produk sedang berjalan. Coba lagi setelah proses selesai.';
        $connection = DB::connection();
        if ($keys && $connection->getDriverName() === 'pgsql') {
            abort_unless($connection->transactionLevel() > 0, 503, 'Koordinasi perubahan varian tidak tersedia.');
            $connection->statement('SET LOCAL idle_in_transaction_session_timeout = 0');
            $fn = $shared ? 'pg_try_advisory_xact_lock_shared' : 'pg_try_advisory_xact_lock';
            foreach ($keys as $key) {
                $row = $connection->selectOne("SELECT CASE WHEN {$fn}(hashtextextended(?, 0)) THEN 1 ELSE 0 END AS held", [$key]);
                abort_unless((int) $row->held === 1, 409, $busy);
            }
            return static function (): void {}; // PostgreSQL releases these locks when this transaction ends.
        }

        if (! $keys) return static function (): void {};
        // Use the file that SQLite actually opened, independent of the worker's working directory.
        $main = collect($connection->select('PRAGMA database_list'))->firstWhere('name', 'main');
        abort_unless($main !== null, 503, 'Koordinasi perubahan varian tidak tersedia.');
        $database = $main->file === '' ? '' : realpath($main->file);
        abort_if($database === false, 503, 'Koordinasi perubahan varian tidak tersedia.');
        $directory = $database === '' ? storage_path('framework/cache/data/mobile-variants') : $database.'.variant-locks';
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

    private static function admissionKeys(array $products): array
    {
        return array_values(array_unique(array_map(static fn ($id) => 'mobile-variant-admission:'.MobileVariantInput::canonicalDecimalId($id), $products)));
    }

    private static function postgresOwnershipCheck(Connection $connection, array $keys): Closure
    {
        // Use the original PDO, transaction ID and locks. A replacement transaction can pass a ping.
        $pdo = $connection->getPdo();
        $xid = $pdo->query('SELECT pg_current_xact_id()::text')->fetchColumn();
        $proof = $pdo->prepare(<<<'SQL'
            SELECT count(*) FROM pg_locks
            WHERE locktype = 'advisory' AND pid = pg_backend_pid() AND granted AND mode = 'ExclusiveLock'
              AND pg_current_xact_id_if_assigned()::text = ? AND objsubid = 1
              AND ((classid::bigint << 32) | objid::bigint) IN
                (SELECT hashtextextended(value, 0) FROM jsonb_array_elements_text(?::jsonb))
            SQL);
        $bindings = [$xid, json_encode($keys, JSON_THROW_ON_ERROR)];
        return static function () use ($pdo, $proof, $bindings, $keys): void {
            try {
                $owned = $pdo->inTransaction() && $proof->execute($bindings) && (int) $proof->fetchColumn() === count($keys);
            } catch (\PDOException) {
                $owned = false;
            }
            abort_unless($owned, 503, 'Koordinasi varian terputus. Periksa hasil di Shopee sebelum melanjutkan.');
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

        $connection = DB::connection();
        $keys = [...self::admissionKeys($sources), self::shopeeTargetKey($shop, $product)];
        $postgres = $connection->getDriverName() === 'pgsql';
        $operation = static function () use ($keys, $sources, $accounts, $agni, $gita, $product, $shop, $write, $connection, $postgres) {
            $release = self::claimKeys($keys, false);
            try {
                self::assertDeletionTargetAvailable($agni, $product, $shop);
                if (! $accounts->contains($gita)) {
                    self::assertDeletionTargetAvailable($gita, $product, $shop);
                }
                foreach ($sources as $source) {
                    self::assertSourceAvailable($source);
                }
                if ($accounts->contains($gita)) {
                    self::assertTargetAvailable($gita, $product, $shop);
                }
                $verify = $postgres ? self::postgresOwnershipCheck($connection, $keys) : null;
                return $write($verify);
            } finally {
                $release();
            }
        };
        // Keep guard reads, dispatch and local persistence on the same pooled connection. Never replay this closure.
        return $postgres && $connection->transactionLevel() === 0 ? $connection->transaction($operation, 1) : $operation();
    }

    public static function deletionTargetReserved(string $account, string $product, ?string $shop = null, ?string $exceptRun = null): bool
    {
        if (! ctype_digit($product)) return false;
        $product = MobileVariantInput::canonicalDecimalId($product);
        $path = 'r.state->plan->pins->'.$account;
        $pinned = DB::table('mobile_variant_guards as g')
            ->join('mobile_variant_deletion_runs as r', 'r.id', '=', 'g.delete_run_id')
            ->where(fn ($q) => $q->where($path.'->product_id', $product)
                ->orWhere(fn ($q) => $q->whereNull($path.'->product_id')->where($path.'->listed_product_id', $product)));
        if ($shop !== null) $pinned->where($path.'->shop_id', $shop);
        if ($exceptRun !== null) $pinned->where('r.id', '<>', $exceptRun);

        return $pinned->exists();
    }

    public static function assertDeletionTargetAvailable(string $account, string $product, ?string $shop = null): void
    {
        if (self::deletionTargetReserved($account, $product, $shop)) {
            throw new ConflictHttpException(self::BUSY);
        }
    }

    public static function assertTargetAvailable(string $account, string $product, ?string $shop = null, ?string $exceptDeletionRun = null): void
    {
        if (self::deletionTargetReserved($account, $product, $shop, $exceptDeletionRun)) {
            throw new ConflictHttpException(self::BUSY);
        }
        $active = DB::table('mobile_variant_guards as g')->join('mobile_variant_runs as r', 'r.id', '=', 'g.run_id');
        $path = 'r.state->plan->accounts->'.$account;
        $pinned = (clone $active)->where($path.'->product_id', $product);
        if ($shop !== null) {
            $pinned->where($path.'->shop_id', $shop);
        }
        if ($pinned->exists()) {
            throw new ConflictHttpException(self::BUSY);
        }

        if ($shop !== null && str_starts_with($account, 'shopee-') && ! DB::table('shopee_tokens')
            ->where('account_key', $account)->where('shop_id', $shop)->whereRaw('is_active IS TRUE')->exists()) {
            return;
        }

        // A draft can already have a linked destination before its first marketplace read.
        $mapped = $active->join('marketplace_listings as s', 's.remote_product_id', '=', 'g.source_product_id')
            ->join('marketplace_listings as t', 's.stock_master_id', '=', 't.stock_master_id')
            ->where('s.account_key', MobileVariantRunService::ACCOUNT_KEYS[0])
            ->where('t.account_key', $account)->where('t.remote_product_id', $product);
        if ($mapped->exists()) {
            throw new ConflictHttpException(self::BUSY);
        }

        if ($exceptDeletionRun !== null) return;

        $deleting = DB::table('mobile_variant_guards as g')
            ->join('marketplace_listings as s', 's.remote_product_id', '=', 'g.source_product_id')
            ->join('marketplace_listings as t', 't.stock_master_id', '=', 's.stock_master_id')
            ->whereNotNull('g.delete_run_id')
            ->where('s.account_key', MobileVariantRunService::ACCOUNT_KEYS[0])
            ->where('t.account_key', $account)->where('t.remote_product_id', $product);
        if ($deleting->exists()) {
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
