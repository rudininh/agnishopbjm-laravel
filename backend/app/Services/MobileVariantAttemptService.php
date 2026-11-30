<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class MobileVariantAttemptService
{
    private const TABLE = 'mobile_variant_attempts';

    public function dispatch(string $runId, string $accountKey, string $kind, int $sequence, callable $prepare, callable $verify): array
    {
        if (DB::transactionLevel() > 0) {
            return ['outcome' => 'not_sent', 'result' => ['reason' => 'Pengiriman varian harus dilakukan di luar transaksi database.']];
        }

        $key = $this->key($runId, $accountKey, $kind, $sequence);
        if (DB::table(self::TABLE)->where($key)->exists()) {
            return $this->recover($key, $verify);
        }

        try {
            $send = $prepare();
            if (! is_callable($send)) {
                throw new \UnexpectedValueException('Invalid mutation callback.');
            }
        } catch (Throwable $exception) {
            if (DB::table(self::TABLE)->where($key)->exists()) {
                return $this->recover($key, $verify);
            }
            return ['outcome' => 'not_sent', 'result' => ['reason' => $exception->getMessage()]];
        }

        $token = (string) Str::uuid();
        $ownsAttempt = DB::transaction(function () use ($key, $token) {
            DB::table('mobile_variant_runs')->where('id', $key['run_id'])->lockForUpdate()->firstOrFail();
            if (DB::table(self::TABLE)->where($key)->lockForUpdate()->exists()) {
                return false;
            }
            DB::table(self::TABLE)->insert($key + ['id' => Str::uuid(), 'attempted_at' => now(), 'outcome' => 'attempted',
                'owner_token' => $token, 'lease_until' => now()->addMinutes(2)]);
            return true;
        }, 3);
        if (! $ownsAttempt) {
            return $this->recover($key, $verify);
        }

        try {
            $send();
        } catch (StockHubTiktokProductRejected|StockHubAgniSkuRejected $exception) {
            return $this->finish($key, $token, 'rejected', ['reason' => $exception->getMessage()]);
        } catch (Throwable) {
            // Delivery is uncertain. Only marketplace readback can resolve the attempt.
        }
        return $this->readback($key, $token, $verify);
    }

    public function reconcile(string $runId, string $accountKey, string $kind, int $sequence, callable $verify): array
    {
        return $this->recover($this->key($runId, $accountKey, $kind, $sequence), $verify);
    }

    private function key(string $runId, string $accountKey, string $kind, int $sequence): array
    {
        return ['run_id' => $runId, 'account_key' => $accountKey, 'mutation_kind' => $kind, 'sequence' => $sequence];
    }

    private function recover(array $key, callable $verify): array
    {
        $token = (string) Str::uuid();
        $claimed = DB::table(self::TABLE)->where($key)
            ->where(fn ($q) => $q->whereNull('outcome')->orWhereIn('outcome', ['attempted', 'submitted_unverified']))
            ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
            ->update(['owner_token' => $token, 'lease_until' => now()->addMinutes(2)]);
        return $claimed ? $this->readback($key, $token, $verify) : $this->stored($key);
    }

    private function readback(array $key, string $token, callable $verify): array
    {
        try {
            $result = $verify();
            $status = $result['status'] ?? null;
            $outcome = match (true) {
                $status === 'verified', ($result['verified'] ?? false) === true => 'verified',
                $status === 'blocked', $status === 'rejected' => 'rejected',
                default => 'submitted_unverified',
            };
        } catch (Throwable $exception) {
            $result = ['reason' => $exception->getMessage()];
            $outcome = 'submitted_unverified';
        }
        return $this->finish($key, $token, $outcome, $result);
    }

    private function finish(array $key, string $token, string $outcome, array $result): array
    {
        DB::table(self::TABLE)->where($key)->where('owner_token', $token)->update([
            'outcome' => $outcome, 'result' => json_encode($result, JSON_THROW_ON_ERROR),
            'owner_token' => null, 'lease_until' => null,
        ]);
        return $this->stored($key);
    }

    private function stored(array $key): array
    {
        $row = DB::table(self::TABLE)->where($key)->first();
        if (! $row) {
            return ['outcome' => 'not_sent', 'result' => []];
        }
        return ['outcome' => $row->outcome && $row->outcome !== 'attempted' ? $row->outcome : 'submitted_unverified',
            'result' => json_decode($row->result ?? '[]', true, flags: JSON_THROW_ON_ERROR)];
    }
}
