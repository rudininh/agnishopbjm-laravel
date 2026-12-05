<?php

use App\Services\MobileVariantRunService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[, $dir, $role, $key] = $argv;
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $dir.'/test.sqlite',
    'cache.default' => 'file', 'cache.stores.file.path' => $dir.'/cache', 'cache.stores.file.lock_path' => $dir.'/cache']);
Http::preventStrayRequests();
DB::listen(function ($query) use ($dir, $role) {
    static $ready = false;
    $barrier = $role === 'first' ? 'insert into "mobile_variant_runs"' : 'from "mobile_variant_runs" where "request_key"';
    if ($ready || !str_contains($query->sql, $barrier)) {
        return;
    }
    $ready = true;
    touch($dir.'/'.$role.'.ready');
    if ($role === 'first') {
        $deadline = microtime(true) + 50;
        while (!is_file($dir.'/release')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Concurrent test barrier timed out.');
            }
            usleep(10000);
        }
    }
});
try {
    $run = app(MobileVariantRunService::class)->start(['source_product_id' => '10', 'operation' => 'add',
        'request_key' => $key, 'variation_values' => [['name' => 'Color', 'value' => 'Blue']],
        'seller_sku' => 'BLUE', 'prices' => ['agni' => 1000], 'initial_stock' => 0]);
    echo $run['run_id'];
} catch (HttpExceptionInterface $exception) {
    echo $exception->getStatusCode();
}
