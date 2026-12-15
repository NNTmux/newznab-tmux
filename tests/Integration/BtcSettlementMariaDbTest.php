<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Http\Controllers\BtcPaymentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Throwable;

/** Run with DB_SOCKET pointing to a local MariaDB socket and an empty nntmux_security_test database. */
final class BtcSettlementMariaDbTest extends TestCase
{
    public function test_concurrent_callbacks_only_extend_the_subscription_once(): void
    {
        $socket = getenv('DB_SOCKET');
        if (! $socket || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires a local MariaDB socket and pcntl.');
        }

        $prefix = 'btcpay_'.bin2hex(random_bytes(6)).'_';
        config([
            'database.default' => 'mariadb',
            'database.connections.mariadb.url' => null,
            'database.connections.mariadb.unix_socket' => $socket,
            'database.connections.mariadb.database' => 'nntmux_security_test',
            'database.connections.mariadb.username' => getenv('DB_USERNAME') ?: get_current_user(),
            'database.connections.mariadb.password' => getenv('DB_PASSWORD') ?: '',
            'database.connections.mariadb.prefix' => $prefix,
            'nntmux.btcpay_webhook_secret' => 'test-secret',
        ]);
        DB::purge('mariadb');
        Event::fake();
        $controller = app(BtcPaymentController::class);
        try {
            DB::statement("CREATE TABLE {$prefix}payments (id INT PRIMARY KEY, invoice_id VARCHAR(255), payment_status VARCHAR(30), invoice_status VARCHAR(30), email VARCHAR(255), item_description VARCHAR(255), updated_at DATETIME) ENGINE=InnoDB");
            DB::statement("CREATE TABLE {$prefix}roles (id INT PRIMARY KEY, name VARCHAR(255), guard_name VARCHAR(64), addyears INT) ENGINE=InnoDB");
            DB::statement("CREATE TABLE {$prefix}users (id INT PRIMARY KEY, roles_id INT, email VARCHAR(255), rolechangedate DATETIME, updated_at DATETIME, deleted_at DATETIME) ENGINE=InnoDB");
            DB::statement("CREATE TABLE {$prefix}role_promotions (id INT PRIMARY KEY, is_active BOOLEAN, start_date DATETIME, end_date DATETIME, applicable_roles JSON) ENGINE=InnoDB");
            (require database_path('migrations/2026_12_15_082325_enforce_unique_payment_invoice_ids.php'))->up();
            $expiry = now()->addMonth()->startOfDay();
            DB::table('roles')->insert(['id' => 4, 'name' => 'Supporter', 'guard_name' => 'web', 'addyears' => 1]);
            DB::table('users')->insert(['id' => 1, 'roles_id' => 4, 'email' => 'test@example.test', 'rolechangedate' => $expiry]);
            DB::table('payments')->insert([
                'id' => 1, 'invoice_id' => 'test-invoice', 'payment_status' => 'Settled', 'invoice_status' => 'Pending',
                'email' => 'test@example.test', 'item_description' => 'Supporter 1',
            ]);

            // Fork without a shared PDO connection. Hold the first settlement open
            // until the second worker is ready to read the same invoice.
            DB::disconnect();
            [$reader, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                fclose($reader);
                try {
                    DB::transaction(function () use ($controller, $writer): void {
                        $this->settle($controller);
                        fwrite($writer, "ready\n");
                        usleep(300000);
                    });
                    exit(0);
                } catch (Throwable $exception) {
                    fwrite(STDERR, $exception->getMessage());
                    exit(1);
                }
            }

            fclose($writer);
            try {
                stream_set_timeout($reader, 10);
                $this->assertSame("ready\n", fgets($reader));
                $this->settle($controller);
            } finally {
                fclose($reader);
                pcntl_waitpid($pid, $status);
            }
            $this->assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
            $this->assertSame('Settled', DB::table('payments')->value('invoice_status'));
            $this->assertSame($expiry->addDays(365)->toDateTimeString(), DB::table('users')->value('rolechangedate'));
        } finally {
            foreach (['payments', 'roles', 'users', 'role_promotions'] as $table) {
                Schema::dropIfExists($table);
            }
        }
    }

    private function settle(BtcPaymentController $controller): void
    {
        $body = '{"type":"InvoiceSettled","invoiceId":"test-invoice"}';
        $request = Request::create('/btcpay/webhook', 'POST', server: [
            'HTTP_BTCPAY_SIG' => 'sha256='.hash_hmac('sha256', $body, 'test-secret'),
        ], content: $body);
        $this->assertSame(200, $controller->btcPayCallback($request)->getStatusCode());
    }
}
