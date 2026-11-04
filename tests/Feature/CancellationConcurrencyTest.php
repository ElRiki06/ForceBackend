<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Services\CustomerCancellationService;
use App\Services\DemoOrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class CancellationConcurrencyTest extends TestCase
{
    public static function winners(): array
    {
        return [['cancel'], ['verify']];
    }

    #[DataProvider('winners')]
    public function test_first_committed_operation_wins(string $winner): void
    {
        config(['force.customer_cancellation_enabled' => true]);
        $owner = (string) Str::uuid();
        $id = (string) Str::uuid();
        $gate = storage_path('framework/cancel-test-'.Str::uuid());
        $worker = null;
        try {
            DB::table('auth.users')->insert(['id' => $owner]);
            DB::table('customer_profiles')->insert(['user_id' => $owner, 'full_name' => 'Concurrent Fixture', 'phone' => '+50370000000']);
            DB::table('demo_orders')->insert(['id' => $id, 'reference' => 'DEMO-'.Str::uuid(), 'customer_id' => $owner, 'customer_phone' => '+50370000000', 'customer_name' => 'Fixture', 'customer_email' => 'fixture@example.test', 'department' => 'Test', 'municipality' => 'Test', 'delivery_address' => 'Fixture address', 'subtotal' => '1.00', 'status' => 'confirmed', 'payment_status' => 'pending']);
            DB::beginTransaction();
            if ($winner === 'cancel') {
                app(CustomerCancellationService::class)->cancel($owner, $id, ['reason' => 'no_longer_needed']);
            } else {
                app(DemoOrderService::class)->transition($id, PaymentStatus::Verified);
            }
            $worker = new Process([PHP_BINARY, '-c', base_path('.runtime/php.ini'), base_path('tests/cancellation-worker.php'), $winner === 'cancel' ? 'verify' : 'cancel', $owner, $id, $gate], base_path(), null, null, 20);
            $worker->start();
            $deadline = microtime(true) + 10;
            do {
                DB::select('SELECT pg_stat_clear_snapshot()');
                $blocked = DB::selectOne("SELECT count(*) AS total FROM pg_stat_activity WHERE application_name=? AND wait_event_type='Lock'", [basename($gate)])->total;
                if ($blocked) {
                    break;
                }
                if (microtime(true) > $deadline) {
                    throw new \RuntimeException('Concurrent worker did not acquire a conflicting lock. '.$worker->getErrorOutput());
                }
                usleep(10000);
            } while (true);
            $this->assertTrue(is_file($gate));
            DB::commit();
            $worker->wait();
            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
            $this->assertTrue(json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR)['conflict']);
            $order = DB::table('demo_orders')->where('id', $id)->first();
            $this->assertSame($winner === 'cancel' ? 'cancelled' : 'confirmed', $order->status);
            $this->assertSame($winner === 'cancel' ? 'pending' : 'verified', $order->payment_status);
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($worker?->isRunning()) {
                $worker->stop();
            }
            DB::table('demo_orders')->where('id', $id)->delete();
            DB::table('customer_profiles')->where('user_id', $owner)->delete();
            DB::table('auth.users')->where('id', $owner)->delete();
            if (is_file($gate)) {
                unlink($gate);
            }
        }
    }
}
