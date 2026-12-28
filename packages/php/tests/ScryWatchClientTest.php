<?php
declare(strict_types=1);

namespace ScryWatch\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use ScryWatch\LogEvent;
use ScryWatch\ScryWatchClient;
use ScryWatch\ScryWatchException;

class ScryWatchClientTest extends TestCase
{
    private Psr17Factory $factory;

    protected function setUp(): void
    {
        $this->factory = new Psr17Factory();
    }

    /** @var list<RequestInterface> */
    private array $requests = [];

    /** @param list<int> $statuses responses in order; the last one repeats */
    private function makeClient(array $statuses = [202], int $maxRetries = 0): ScryWatchClient
    {
        $httpClient = $this->createStub(ClientInterface::class);
        $httpClient->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use (&$statuses): Response {
                $this->requests[] = $request;
                return new Response(count($statuses) > 1 ? array_shift($statuses) : $statuses[0]);
            }
        );

        return new ScryWatchClient(
            endpoint:       'https://api.example.com',
            apiKey:         'test-key',
            service:        'api',
            maxRetries:     $maxRetries,
            httpClient:     $httpClient,
            requestFactory: $this->factory,
            streamFactory:  $this->factory,
        );
    }

    /** @return list<array<string,mixed>> */
    private function events(int $request = 0): array
    {
        return json_decode((string) $this->requests[$request]->getBody(), true)['events'];
    }

    private function event(string $message = 'm'): LogEvent
    {
        return new LogEvent('info', 'custom', $message, 1741200000000);
    }

    public function test_request_uses_correct_endpoint_and_auth(): void
    {
        $this->makeClient()->send([$this->event()]);

        $req = $this->requests[0];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('https://api.example.com/api/ingest', (string) $req->getUri());
        $this->assertSame('Bearer test-key', $req->getHeaderLine('Authorization'));
        $this->assertSame('application/json', $req->getHeaderLine('Content-Type'));
    }

    public function test_log_methods_queue_events_until_flush(): void
    {
        $client = $this->makeClient();
        $client->setUserId('user-42');
        foreach (['info', 'warn', 'error', 'debug'] as $level) {
            $client->$level("{$level} message", ['k' => 1]);
        }
        $this->assertCount(0, $this->requests);

        $client->flush();
        $client->flush();

        $this->assertCount(1, $this->requests);
        $this->assertSame(['info', 'warn', 'error', 'debug'], array_column($this->events(), 'level'));
        $this->assertSame('user-42', $this->events()[0]['user_id']);
        $this->assertSame('api', $this->events()[0]['service']);
        $this->assertSame(['k' => 1], $this->events()[0]['metadata']);
    }

    public function test_queue_is_sent_when_full_and_when_the_client_is_freed(): void
    {
        $client = $this->makeClient();
        for ($i = 0; $i < 60; $i++) {
            $client->info((string) $i);
        }
        $this->assertCount(50, $this->events(0));

        unset($client);
        $this->assertCount(10, $this->events(1));
    }

    public function test_logging_never_throws(): void
    {
        $log      = tempnam(sys_get_temp_dir(), 'scrywatch');
        $previous = ini_set('error_log', $log);
        try {
            $client = $this->makeClient([400]);
            $client->error('rejected');
            $client->flush();
            $this->assertStringContainsString('HTTP 400', (string) file_get_contents($log));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }

    public function test_metadata_that_cannot_be_encoded_does_not_lose_the_event(): void
    {
        $client = $this->makeClient();
        $client->info("bad \xB1 bytes", ['nan' => NAN, 'ok' => 'yes']);
        $client->flush();

        $this->assertStringStartsWith('bad ', $this->events()[0]['message']);
        $this->assertSame('yes', $this->events()[0]['metadata']['ok']);
    }

    public function test_log_links_an_event_to_a_trace(): void
    {
        $client = $this->makeClient();
        $client->log('info', 'api_call', 'm', traceId: 't1', spanId: 's1');
        $client->flush();
        $this->assertSame('t1', $this->events()[0]['trace_id']);
        $this->assertSame('s1', $this->events()[0]['span_id']);
    }

    public function test_send_splits_large_batches(): void
    {
        $this->makeClient()->send(array_fill(0, 120, $this->event()));
        $this->assertCount(3, $this->requests);
        $this->assertCount(20, $this->events(2));
    }

    public function test_send_4xx_throws_immediately_without_retry(): void
    {
        $client = $this->makeClient([400], maxRetries: 3);
        try {
            $client->send([$this->event()]);
            $this->fail('expected an exception');
        } catch (ScryWatchException) {
            $this->assertCount(1, $this->requests);
        }
    }

    public function test_send_5xx_retries_up_to_max_retries(): void
    {
        $client = $this->makeClient([503], maxRetries: 2);
        try {
            $client->send([$this->event()]);
            $this->fail('expected an exception');
        } catch (ScryWatchException) {
            $this->assertCount(3, $this->requests); // initial + 2 retries
        }
    }

    public function test_send_retries_429(): void
    {
        $this->makeClient([429, 202], maxRetries: 1)->send([$this->event()]);
        $this->assertCount(2, $this->requests);
    }
}
