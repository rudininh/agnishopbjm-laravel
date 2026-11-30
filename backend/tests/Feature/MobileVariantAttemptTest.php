<?php

namespace Tests\Feature;

use App\Services\MobileVariantAttemptService;
use App\Services\StockHubTiktokProductRejected;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileVariantAttemptTest extends TestCase
{
    use RefreshDatabase;

    private array $key;

    protected function setUp(): void
    {
        parent::setUp();
        $id = (string) Str::uuid();
        DB::table('mobile_variant_runs')->insert(['id' => $id, 'request_key' => Str::uuid(), 'request_hash' => 'hash',
            'source_product_id' => '123', 'operation' => 'add', 'status' => 'draft', 'phase' => 'prepare', 'state' => '{}']);
        $this->key = [$id, 'tiktok-agnishopbjm', 'edit', 1];
    }

    private function dispatch(callable $prepare, callable $verify): array
    {
        return app(MobileVariantAttemptService::class)->dispatch(...[...$this->key, $prepare, $verify]);
    }

    public function test_preflight_failure_records_no_attempt(): void
    {
        $result = $this->dispatch(fn () => throw new \DomainException('wrong shop'), fn () => []);
        $this->assertSame('not_sent', $result['outcome']);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    public function test_send_marker_excludes_a_contending_dispatch(): void
    {
        $competing = null;
        $prepares = 0;
        $send = function () use (&$competing, &$prepares) {
            $competing = $this->dispatch(function () use (&$prepares) {
                $prepares++;
                return fn () => [];
            }, fn () => []);
            return [];
        };
        $result = $this->dispatch(fn () => $send, fn () => ['verified' => true, 'variant_id' => '7']);
        $this->assertSame('submitted_unverified', $competing['outcome']);
        $this->assertSame(0, $prepares);
        $this->assertSame('verified', $result['outcome']);
        $this->assertSame('7', $result['result']['variant_id']);
        $this->assertDatabaseCount('mobile_variant_attempts', 1);
    }

    public function test_explicit_rejection_is_terminal(): void
    {
        $reads = 0;
        $verify = function () use (&$reads) { $reads++; return ['verified' => true]; };
        $result = $this->dispatch(fn () => fn () => throw new StockHubTiktokProductRejected('invalid'), $verify);
        $this->assertSame('rejected', $result['outcome']);
        $this->assertSame($result, app(MobileVariantAttemptService::class)->reconcile(...[...$this->key, $verify]));
        $this->assertSame(0, $reads);
    }

    public function test_expired_sender_lease_allows_only_readback_after_a_crash(): void
    {
        DB::table('mobile_variant_attempts')->insert([
            'id' => Str::uuid(), 'run_id' => $this->key[0], 'account_key' => $this->key[1],
            'mutation_kind' => 'edit', 'sequence' => 1, 'attempted_at' => now()->subMinutes(5),
            'owner_token' => Str::uuid(), 'lease_until' => now()->subMinute(), 'outcome' => 'attempted',
        ]);
        $prepares = 0;
        $prepare = function () use (&$prepares) {
            $prepares++;
            return fn () => [];
        };
        $result = $this->dispatch($prepare, fn () => ['verified' => true]);
        $this->assertSame(0, $prepares);
        $this->assertSame('verified', $result['outcome']);
        $this->assertDatabaseCount('mobile_variant_attempts', 1);
    }
    public function test_timeout_recovers_by_readback_only(): void
    {
        $prepares = 0;
        $prepare = function () use (&$prepares) { $prepares++; return fn () => throw new \RuntimeException('timeout'); };
        $result = $this->dispatch($prepare, fn () => ['status' => 'under_review']);
        $this->assertSame('submitted_unverified', $result['outcome']);
        $this->assertSame('under_review', $result['result']['status']);
        $result = $this->dispatch($prepare, fn () => ['status' => 'verified']);
        $this->assertSame('verified', $result['outcome']);
        $this->assertSame(1, $prepares);
    }
}
