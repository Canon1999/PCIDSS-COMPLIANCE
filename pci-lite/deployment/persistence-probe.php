<?php
// Disposable CI only. Assert DB and encrypted private file persist across app restart.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use App\Models\Institution;
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('PCI_LITE_DISPOSABLE_COMPOSE') !== 'yes' || config('database.default') !== 'mysql'
    || config('database.connections.mysql.username') !== 'pci_app') {
    exit(1);
}
$label = 'Synthetic deployment persistence probe';
$disk = Storage::disk('local');
$path = 'ci-persistence-probe.enc';
try {
    if (($argv[1] ?? '') === 'write' && ! Institution::exists() && ! $disk->exists($path)) {
        Institution::create(['name' => $label, 'institution_type' => 'Bank', 'status' => 'Active']);
        if (! $disk->put($path, Crypt::encryptString($label))) {
            exit(1);
        }
    } elseif (($argv[1] ?? '') === 'read') {
        if (Institution::where('name', $label)->count() !== 1
            || Crypt::decryptString($disk->get($path)) !== $label) {
            exit(1);
        }
    } else {
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Persistence probe failed.\n");
    exit(1);
}
echo "Persistence probe passed.\n";
