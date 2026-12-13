<?php

namespace Tests\Feature;

use App\Services\MobileVariantAttemptService;
use App\Services\StockHubTiktokProductRejected;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileVariantAttemptTest extends TestCase
{
    private array $key;
    private string $databaseFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->databaseFile = tempnam(sys_get_temp_dir(), 'variant-attempt-');
        foreach (['worker_a', 'worker_b'] as $worker) {
            config(["database.connections.$worker" => [
                'driver' => 'sqlite', 'database' => $this->databaseFile, 'foreign_key_constraints' => true,
            ]]);
        }
        DB::setDefaultConnection('worker_a');
        (require database_path('migrations/2026_11_30_000001_create_mobile_variant_tables.php'))->up();
        (require database_path('migrations/2026_11_30_000002_add_mobile_variant_attempt_claim.php'))->up();
        $id = (string) Str::uuid();
        DB::table('mobile_variant_runs')->insert(['id' => $id, 'request_key' => Str::uuid(), 'request_hash' => 'hash',
            'source_product_id' => '123', 'operation' => 'add', 'status' => 'draft', 'phase' => 'prepare', 'state' => '{}']);
        $this->key = [$id, 'tiktok-agnishopbjm', 'edit', 1];
    }

    private function dispatch(callable $prepare, callable $verify): array
    {
        return app(MobileVariantAttemptService::class)->dispatch(...[...$this->key, $prepare, $verify]);
    }

    protected function tearDown(): void
    {
        DB::purge('worker_a');
        DB::purge('worker_b');
        parent::tearDown();
        unlink($this->databaseFile);
    }

    public function test_dispatch_in_outer_transaction_never_prepares_or_posts(): void
    {
        $prepares = 0;
        $posts = 0;
        DB::beginTransaction();
        try {
            $result = $this->dispatch(function () use (&$prepares, &$posts) {
                $prepares++;
                return function () use (&$posts) { $posts++; };
            }, fn () => ['verified' => true]);
        } finally {
            DB::rollBack();
        }
        $this->assertSame(0, $posts);
        $this->assertSame(0, $prepares);
        $this->assertSame('not_sent', $result['outcome']);
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
    }

    public function test_two_connections_prepare_before_claim_and_share_one_durable_send(): void
    {
        $posts = 0;
        $visibleDuringSend = null;
        $prepare = function () use (&$posts, &$visibleDuringSend) {
            $send = function () use (&$posts, &$visibleDuringSend) {
                $posts++;
                $visibleDuringSend = DB::connection('worker_b')->table('mobile_variant_attempts')->value('outcome');
            };
            \Fiber::suspend('prepared');
            return $send;
        };
        $dispatch = fn () => $this->dispatch($prepare, fn () => ['verified' => true]);
        $first = new \Fiber($dispatch);
        $second = new \Fiber($dispatch);
        $this->assertSame('prepared', $first->start());
        DB::setDefaultConnection('worker_b');
        $this->assertSame('prepared', $second->start());
        $this->assertDatabaseCount('mobile_variant_attempts', 0);
        DB::setDefaultConnection('worker_a');
        $first->resume();
        DB::setDefaultConnection('worker_b');
        $second->resume();
        $this->assertSame('attempted', $visibleDuringSend);
        $this->assertSame(1, $posts);
        $this->assertSame('verified', $first->getReturn()['outcome']);
        $this->assertSame($first->getReturn(), $second->getReturn());
        $this->assertDatabaseCount('mobile_variant_attempts', 1);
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
