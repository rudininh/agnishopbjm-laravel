<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MobileVariantConcurrentStartTest extends TestCase
{
    public function test_two_workers_replay_the_same_request_and_refuse_a_different_request(): void
    {
        $dir = sys_get_temp_dir().'/variant-admission-'.Str::uuid();
        File::makeDirectory($dir);
        $db = $dir.'/test.sqlite';
        touch($db);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $db]);
        DB::purge('sqlite');
        $workers = [];
        try {
            (require database_path('migrations/2026_11_30_000001_create_mobile_variant_tables.php'))->up();
            $key = (string) Str::uuid();
            foreach (['first' => $key, 'repeat' => $key, 'other' => (string) Str::uuid()] as $name => $requestKey) {
                $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/mobile_variant_start_worker.php'), $dir, $name, $requestKey], base_path());
                $workers[$name] = $worker;
                $worker->start();
                $deadline = microtime(true) + 25;
                while (!is_file($dir.'/'.$name.'.ready') && $worker->isRunning() && microtime(true) < $deadline) {
                    usleep(10000);
                }
                $this->assertFileExists($dir.'/'.$name.'.ready', $worker->getOutput().$worker->getErrorOutput());
            }
            // Both contenders missed the request on their first lookup while the first transaction was open.
            touch($dir.'/release');
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            }
            $first = trim($workers['first']->getOutput());
            $this->assertTrue(Str::isUuid($first));
            $this->assertSame($first, trim($workers['repeat']->getOutput()));
            $this->assertSame('409', trim($workers['other']->getOutput()));
            $this->assertDatabaseCount('mobile_variant_runs', 1);
        } finally {
            touch($dir.'/release');
            foreach ($workers as $worker) {
                $worker->stop();
            }
            DB::purge('sqlite');
            File::deleteDirectory($dir);
        }
    }
}
