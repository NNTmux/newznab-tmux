<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\NntmuxCheckIndex;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Utils;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

final class NntmuxCheckIndexTest extends TestCase
{
    public function test_manticore_request_failure_without_a_response_reports_only_the_error(): void
    {
        $output = $this->runWithFailure(new RequestException('Request failed', new Request('POST', '/sql')));

        $this->assertStringContainsString('Error checking ManticoreSearch table: Request failed', $output);
        $this->assertStringNotContainsString('Response body:', $output);
    }

    public function test_manticore_response_failure_includes_the_response_body(): void
    {
        $output = $this->runWithFailure(new ResponseException(
            'Response failed',
            new Request('POST', '/sql'),
            new Response(502, [], 'Upstream unavailable'),
        ));

        $this->assertStringContainsString('Error checking ManticoreSearch table: Response failed', $output);
        $this->assertStringContainsString('Response body: Upstream unavailable', $output);
    }

    private function runWithFailure(RequestException $failure): string
    {
        Utils::setDefaultHandlerFactory(static fn () => new MockHandler([$failure]));

        try {
            $command = new NntmuxCheckIndex;
            $command->setLaravel($this->app);
            $output = new BufferedOutput;
            $command->run(new ArrayInput(['--manticore' => true, '--releases' => true]), $output);

            return $output->fetch();
        } finally {
            Utils::setDefaultHandlerFactory(null);
        }
    }
}
