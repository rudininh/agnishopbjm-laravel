<?php

namespace Tests\Feature;

use App\Services\MobileVariantInterlock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class MobileVariantConcurrentStartTest extends TestCase
{
    public static function sqliteAliases(): array
    {
        return [['relative'], ['symlink']];
    }

    #[DataProvider('sqliteAliases')]
    public function test_sqlite_aliases_share_admission_across_working_directories(string $alias): void
    {
        $relative = 'storage/framework/testing/variant-path-'.Str::uuid();
        $dir = base_path($relative);
        File::makeDirectory($dir, 0755, true);
        $database = $dir.'/fixture.sqlite';
        touch($database);
        $originalDir = getcwd();
        $originalConnection = DB::getDefaultConnection();
        $release = null;
        try {
            chdir($dir);
            $aliasPath = $relative.'/fixture.sqlite';
            if ($alias === 'symlink') {
                $aliasPath = $dir.'/alias.sqlite';
                $linked = @symlink($database, $aliasPath);
                if (! $linked && PHP_OS_FAMILY === 'Windows') {
                    $linked = (new Process(['cmd', '/d', '/c', 'mklink', 'alias.sqlite', 'fixture.sqlite'], $dir))->run() === 0;
                }
                if (! $linked) $this->markTestSkipped('The filesystem does not permit file symlinks.');
            }
            config(['database.connections.variant_relative' => ['driver' => 'sqlite', 'database' => $aliasPath],
                'database.connections.variant_absolute' => ['driver' => 'sqlite', 'database' => $database]]);
            DB::setDefaultConnection('variant_relative');
            DB::statement('CREATE TABLE fixture (id INTEGER)');
            $release = MobileVariantInterlock::claimSources(['10']);
            DB::setDefaultConnection('variant_absolute');
            $this->assertSame(0, DB::table('fixture')->count());
            try {
                $participant = MobileVariantInterlock::claimSources(['00010'], shared: true);
                $participant();
                $this->fail('Both paths opened the same database and admitted conflicting operations.');
            } catch (HttpExceptionInterface $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        } finally {
            if ($release !== null) $release();
            DB::purge('variant_relative');
            DB::purge('variant_absolute');
            DB::setDefaultConnection($originalConnection);
            chdir($originalDir);
            File::deleteDirectory($dir);
        }
    }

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
            (require database_path('migrations/2026_12_13_000001_create_mobile_variant_deletion_tables.php'))->up();
            (require database_path('migrations/2026_12_24_000001_create_mobile_variant_queue.php'))->up();
            (require database_path('migrations/2026_12_25_000001_queue_mobile_variant_deletions.php'))->up();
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
