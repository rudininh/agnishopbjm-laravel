<?php

namespace Tests\Feature;

use App\Services\MarketplaceTokenRefreshService;
use App\Services\MobileVariantAutoAdvanceService;
use App\Services\MobileVariantRunService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileVariantAutoAdvanceTest extends TestCase
{
    private string $runId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('mobile_variant_queue', function (Blueprint $table) {
            $table->uuid('run_id')->primary();
        });
        Schema::create('mobile_variant_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('source_product_id');
            $table->string('status');
            $table->string('phase');
            $table->timestamps();
        });
        Schema::create('mobile_variant_guards', function (Blueprint $table) {
            $table->string('source_product_id')->primary();
            $table->uuid('run_id')->nullable();
        });
        $this->runId = (string) Str::uuid();
        DB::table('mobile_variant_runs')->insert(['id' => $this->runId, 'source_product_id' => '100',
            'status' => 'submitted_unverified', 'phase' => 'agni_mutating', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('mobile_variant_guards')->insert(['source_product_id' => '100', 'run_id' => $this->runId]);
    }

    private function snapshot(string $status, string $phase, array $extra = []): array
    {
        return ['run_id' => $this->runId, 'status' => $status, 'phase' => $phase,
            'required_fields' => [], 'progress' => [], ...$extra];
    }

    private function tokens(string $status = 'ok'): void
    {
        $items = array_map(fn ($key) => ['account_key' => $key, 'status' => $status],
            MobileVariantRunService::ACCOUNT_KEYS);
        $this->mock(MarketplaceTokenRefreshService::class)->shouldReceive('refreshDueTokens')
            ->once()->andReturn(['items' => $items]);
    }

    public function test_uncertain_agni_attempt_is_checked_once_then_next_account_advances_without_operator(): void
    {
        $this->tokens();
        $service = $this->mock(MobileVariantRunService::class);
        $service->shouldReceive('show')->once()->with($this->runId)
            ->andReturn($this->snapshot('submitted_unverified', 'agni_mutating'));
        $service->shouldReceive('step')->twice()->with($this->runId)
            ->andReturn($this->snapshot('running', 'gita_preparing'), $this->snapshot('completed', 'completed'));

        $result = app(MobileVariantAutoAdvanceService::class)->run();

        $this->assertSame(1, $result['advanced']);
        $this->assertSame(0, $result['waiting']);
    }

    public function test_uncertain_attempt_that_stays_unverified_is_not_rapidly_retried(): void
    {
        $this->tokens();
        $service = $this->mock(MobileVariantRunService::class);
        $service->shouldReceive('show')->once()->andReturn($this->snapshot('submitted_unverified', 'agni_mutating'));
        $service->shouldReceive('step')->once()->andReturn($this->snapshot('submitted_unverified', 'agni_mutating'));

        $result = app(MobileVariantAutoAdvanceService::class)->run();

        $this->assertSame(1, $result['waiting']);
    }

    public function test_required_correction_prevents_marketplace_step(): void
    {
        $this->mock(MobileVariantRunService::class)->shouldReceive('show')->once()
            ->andReturn($this->snapshot('running', 'agni_mutating', ['required_fields' => ['images.agni']]));
        $this->mock(MarketplaceTokenRefreshService::class)->shouldNotReceive('refreshDueTokens');

        $result = app(MobileVariantAutoAdvanceService::class)->run();

        $this->assertSame(1, $result['waiting']);
    }

    public function test_unavailable_token_prevents_marketplace_step(): void
    {
        $this->tokens('failed');
        $service = $this->mock(MobileVariantRunService::class);
        $service->shouldReceive('show')->once()->andReturn($this->snapshot('running', 'prepare'));
        $service->shouldNotReceive('step');

        $result = app(MobileVariantAutoAdvanceService::class)->run();

        $this->assertSame(1, $result['waiting']);
    }

    public function test_saved_agni_amendment_can_continue_after_editor_closes(): void
    {
        $this->tokens();
        $service = $this->mock(MobileVariantRunService::class);
        $service->shouldReceive('show')->once()->andReturn($this->snapshot('running', 'agni_mutating', [
            'can_amend_agni' => true, 'agni_amendment_submitted' => true,
        ]));
        $service->shouldReceive('step')->once()->andReturn($this->snapshot('completed', 'completed'));

        $result = app(MobileVariantAutoAdvanceService::class)->run();

        $this->assertSame(1, $result['advanced']);
    }

    public function test_unsaved_agni_amendment_waits_for_operator(): void
    {
        $this->mock(MobileVariantRunService::class)->shouldReceive('show')->once()->andReturn(
            $this->snapshot('running', 'agni_mutating', ['can_amend_agni' => true])
        );
        $this->mock(MarketplaceTokenRefreshService::class)->shouldNotReceive('refreshDueTokens');

        $result = app(MobileVariantAutoAdvanceService::class)->run();

        $this->assertSame(1, $result['waiting']);
    }

    public function test_inactive_guard_does_not_restart_an_old_run(): void
    {
        DB::table('mobile_variant_guards')->where('source_product_id', '100')->update(['run_id' => null]);
        $this->mock(MobileVariantRunService::class)->shouldNotReceive('show');
        $this->mock(MarketplaceTokenRefreshService::class)->shouldNotReceive('refreshDueTokens');

        $result = app(MobileVariantAutoAdvanceService::class)->run();

        $this->assertSame(0, $result['checked']);
    }
}
