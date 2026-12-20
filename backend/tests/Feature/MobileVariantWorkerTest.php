<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class MobileVariantWorkerTest extends TestCase
{
    private const URL = '/api/mobile/variant-worker';

    public function test_only_server_can_change_the_fixed_windows_task(): void
    {
        Process::fake();
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.33'])
            ->postJson(self::URL, ['enabled' => false])->assertForbidden();
        Process::assertNothingRan();
    }

    public function test_status_and_pause_are_confirmed_from_scheduler(): void
    {
        $xml = '<Task><Settings></Settings><Actions><Exec><Arguments>mobile-variants:process-queue</Arguments></Exec></Actions></Task>';
        Process::fake(['*' => Process::sequence()->push($xml)->push($xml)->push('OK')
            ->push(str_replace('<Settings>', '<Settings><Enabled>false</Enabled>', $xml))]);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.enabled', true);
        $this->postJson(self::URL, ['enabled' => 'no'])->assertUnprocessable();
        $this->postJson(self::URL, ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
    }
}
