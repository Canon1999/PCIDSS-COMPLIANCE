<?php
// Disposable CI only: creating this empty test table successfully is a failure.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('PCI_LITE_DISPOSABLE_COMPOSE') !== 'yes' || config('database.default') !== 'mysql'
    || config('database.connections.mysql.username') !== 'pci_app') {
    fwrite(STDERR, "Refusing non-disposable runtime grant test.\n");
    exit(1);
}
try {
    DB::statement('CREATE TABLE pci_lite_grant_probe (id INT)');
    fwrite(STDERR, "Runtime account unexpectedly has DDL privileges.\n");
    exit(1);
} catch (\Illuminate\Database\QueryException $e) {
    // MySQL command denied, not an unrelated connection/query failure.
    if ((int) ($e->errorInfo[1] ?? 0) !== 1142) {
        fwrite(STDERR, "Runtime grant check inconclusive.\n");
        exit(1);
    }
}
echo "Runtime DDL denied.\n";
