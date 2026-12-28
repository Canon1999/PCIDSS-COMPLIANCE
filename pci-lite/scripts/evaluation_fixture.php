<?php
// Test-only fixture. Never run on a production database or publish its JSON.
use App\Compliance\PciLiteFrameworkV1;
use App\Models\Assessment;
use App\Models\Institution;
use App\Models\User;
use App\Services\Totp;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$directory = isset($argv[1]) ? realpath($argv[1]) : false;
$db = realpath((string) config('database.connections.sqlite.database'));
if (PHP_SAPI !== 'cli' || ! $app->environment('testing') || ! $directory
    || config('database.default') !== 'sqlite' || $db !== $directory.'/evaluation.sqlite'
    || ! is_file($db) || User::exists() || Institution::exists() || Assessment::exists()) {
    fwrite(STDERR, "Refusing non-disposable evaluation database.\n");
    exit(1);
}
umask(0077);
$count = filter_var(getenv('EVALUATION_ASSESSMENTS') ?: '1', FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1, 'max_range' => 100]]);
if ($count === false || file_exists($directory.'/fixture.json')) {
    exit(1);
}

$fixture = DB::transaction(function () use ($count) {
    $output = ['accounts' => [], 'assessments_per_tenant' => $count, 'session_cookie' => config('session.cookie')];
    foreach (['local' => 'administrator', 'foreign' => 'reviewer'] as $key => $role) {
        $bank = Institution::create(['name' => 'Synthetic evaluation '.$key, 'institution_type' => 'Bank']);
        $email = $key.'@example.test';
        $password = bin2hex(random_bytes(24));
        $seed = app(Totp::class)->generateSecret();
        $user = new User(['name' => 'Evaluation '.$key, 'email' => $email, 'password' => $password]);
        $user->forceFill(['role' => $role, 'mfa_secret' => $seed])->save();
        $user->institutions()->attach($bank->id);
        for ($i = 1; $i <= $count; $i++) {
            $assessment = new Assessment(['institution_id' => $bank->id, 'title' => "Synthetic {$key} assessment {$i}",
                'assessment_date' => now()->toDateString(), 'status' => 'Draft']);
            $assessment->forceFill(['framework_version' => PciLiteFrameworkV1::VERSION])->save();
            foreach ($assessment->catalog()->pluck('id') as $control) {
                $assessment->results()->create(['pci_control_id' => $control, 'status' => 'Not assessed']);
            }
            if ($i === 1) {
                $output['accounts'][$key] = ['email' => $email, 'password' => $password,
                    'seed' => $seed, 'assessment' => $assessment->id, 'institution' => $bank->id];
            }
        }
    }
    return $output;
});
if (file_put_contents($directory.'/fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
    exit(1);
}
