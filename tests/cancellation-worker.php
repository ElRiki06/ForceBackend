<?php

declare(strict_types=1);
use App\Enums\PaymentStatus;
use App\Services\CustomerCancellationService;
use App\Services\DemoOrderService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

require __DIR__.'/bootstrap.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.connections.pgsql.host') !== '127.0.0.1'
    || (string) config('database.connections.pgsql.port') !== '55439' || config('database.connections.pgsql.database') !== 'force_backend_test') {
    throw new RuntimeException('Isolated worker required.');
}
[$script, $mode, $owner, $id, $gate] = $argv;
config(['force.customer_cancellation_enabled' => true]);
DB::select("SELECT set_config('application_name', ?, false)", [basename($gate)]);
file_put_contents($gate, 'ready');
try {
    if ($mode === 'cancel') {
        app(CustomerCancellationService::class)->cancel($owner, $id, ['reason' => 'no_longer_needed']);
    } else {
        app(DemoOrderService::class)->transition($id, PaymentStatus::Verified);
    }
    echo json_encode(['conflict' => false]);
} catch (ConflictHttpException) {
    echo json_encode(['conflict' => true]);
}
