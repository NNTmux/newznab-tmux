<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\NNTP\NNTPService;
use App\Services\Tmux\Tmux;
use ErrorException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

use function Termwind\renderUsing;

final class NNTPConnectFailureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The application's error handler turns every warning into an exception.
        set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $level, $file, $line);
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        renderUsing(null);

        parent::tearDown();
    }

    public function test_refused_connection_is_returned_as_an_error(): void
    {
        $port = $this->closedPort();

        $result = $this->service($port)->connect('127.0.0.1', false, $port, 1);

        self::assertTrue(NNTPService::isError($result));
        self::assertStringContainsString("Connection to tcp://127.0.0.1:{$port} failed.", $result->getMessage());
    }

    public function test_connection_is_retried_and_then_reported_as_an_error(): void
    {
        $service = $this->service($this->closedPort(), retries: 3);

        $console = new BufferedOutput;
        renderUsing($console);

        $result = $service->doConnect();

        self::assertTrue(NNTPService::isError($result));
        self::assertStringContainsString('Cannot connect to server 127.0.0.1 (non-ssl)', $result->getMessage());
        self::assertStringContainsString('Cannot connect to server 127.0.0.1 (non-ssl)', $console->fetch());
        self::assertSame(3, $service->connectAttempts);
    }

    private function service(int $port, int $retries = 1): NNTPService
    {
        $tmux = new class extends Tmux
        {
            public function __construct() {}

            public function getUSPConnections(string $which, array $connections, ?string $socketSnapshot = null): array
            {
                return [$which => ['active' => 0, 'total' => 0]];
            }
        };

        return new class($tmux, $port, $retries) extends NNTPService
        {
            public int $connectAttempts = 0;

            public function __construct(Tmux $tmux, int $port, int $retries)
            {
                $this->_echo = false;
                $this->_tmux = $tmux;
                $this->_nntpRetries = $retries;
                $this->_primaryNntpConnections = 1;
                $this->_configServer = $this->_configAlternateServer = '127.0.0.1';
                $this->_configPort = $this->_configAlternatePort = $port;
                $this->_configSsl = $this->_configAlternateSsl = false;
                $this->_configUsername = $this->_configPassword = '';
                $this->_configSocketTimeout = 1;
            }

            public function connect(?string $host = null, mixed $encryption = null, ?int $port = null, ?int $timeout = 15, int $socketTimeout = 120): mixed
            {
                $this->connectAttempts++;

                return parent::connect($host, $encryption, $port, 1, $socketTimeout);
            }
        };
    }

    private function closedPort(): int
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $port = (int) substr(strrchr((string) stream_socket_get_name($listener, false), ':'), 1);
        fclose($listener);

        return $port;
    }
}
