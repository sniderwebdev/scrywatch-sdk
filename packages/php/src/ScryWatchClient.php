<?php
declare(strict_types=1);

namespace ScryWatch;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use ScryWatch\Http\CurlHttpClient;

/**
 * info(), warn(), error(), debug() and log() queue the event and never throw. The queue is sent
 * when it holds 50 events, when an event is logged and the oldest has waited 5 seconds, on
 * flush(), and when the script ends. Long-running workers should call flush() after each job.
 *
 * send() posts immediately and throws ScryWatchException on failure.
 */
final class ScryWatchClient
{
    /** The ingest API rejects requests with more events than this. */
    private const MAX_BATCH = 50;
    private const MAX_QUEUE_AGE_SECONDS = 5.0;

    private const JSON_FLAGS = JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    private ?string $userId = null;

    /** @var list<LogEvent> */
    private array $queue = [];
    private float $queuedSince = 0.0;

    public function __construct(
        private readonly string                    $endpoint,
        private readonly string                    $apiKey,
        private readonly ?string                   $service        = null,
        private readonly ?string                   $environment    = null,
        /** @param int $maxRetries Number of retry attempts after the initial request. Total network calls = maxRetries + 1. Default is 1 (2 total calls). */
        private readonly int                       $maxRetries     = 1,
        private readonly ?ClientInterface          $httpClient     = null,
        private readonly ?RequestFactoryInterface  $requestFactory = null,
        private readonly ?StreamFactoryInterface   $streamFactory  = null,
    ) {
        // Destructors don't run after a fatal error, but shutdown functions do. The weak reference
        // lets the client be freed before then.
        $self = \WeakReference::create($this);
        register_shutdown_function(static function () use ($self): void {
            $self->get()?->flush();
        });
    }

    public function __destruct()
    {
        $this->flush();
    }

    public function setUserId(string $id): void
    {
        $this->userId = $id;
    }

    public function info(string $message, array $metadata = []): void
    {
        $this->log('info', 'custom', $message, $metadata);
    }

    public function warn(string $message, array $metadata = []): void
    {
        $this->log('warn', 'custom', $message, $metadata);
    }

    public function error(string $message, array $metadata = []): void
    {
        $this->log('error', 'custom', $message, $metadata);
    }

    public function debug(string $message, array $metadata = []): void
    {
        $this->log('debug', 'custom', $message, $metadata);
    }

    public function log(
        string  $level,
        string  $type,
        string  $message,
        array   $metadata = [],
        ?string $traceId  = null,
        ?string $spanId   = null,
    ): void
    {
        $event = new LogEvent(
            level:       $level,
            type:        $type,
            message:     $message,
            timestamp:   (int) (microtime(true) * 1000),
            userId:      $this->userId,
            environment: $this->environment,
            service:     $this->service,
            traceId:     $traceId,
            spanId:      $spanId,
            metadata:    $metadata ?: null,
        );

        if ($this->queue === []) {
            $this->queuedSince = microtime(true);
        }
        $this->queue[] = $event;

        if (count($this->queue) >= self::MAX_BATCH
            || microtime(true) - $this->queuedSince >= self::MAX_QUEUE_AGE_SECONDS
        ) {
            $this->flush();
        }
    }

    /**
     * Sends the queued events. A failure is written to the PHP error log, never thrown, because
     * logging must not break the application.
     */
    public function flush(): void
    {
        if ($this->queue === []) {
            return;
        }
        $events      = $this->queue;
        $this->queue = [];

        try {
            $this->send($events);
        } catch (ScryWatchException $e) {
            error_log(sprintf('%s %d event(s) were not delivered.', $e->getMessage(), count($events)));
        }
    }

    /**
     * Sends events now, in requests of at most 50.
     *
     * @param array<LogEvent|array<string,mixed>> $events
     * @throws ScryWatchException if the server can't be reached or rejects the events
     */
    public function send(array $events): void
    {
        foreach (array_chunk($events, self::MAX_BATCH) as $batch) {
            $this->sendBatch($batch);
        }
    }

    /** @param list<LogEvent|array<string,mixed>> $events */
    private function sendBatch(array $events): void
    {
        // Metadata that can't be encoded is replaced with null instead of losing the event.
        $payload = json_encode([
            'events' => array_map(
                static fn($e) => $e instanceof LogEvent ? $e->toArray() : $e,
                $events
            ),
        ], self::JSON_FLAGS);
        if ($payload === false) {
            throw new ScryWatchException('ScryWatch could not encode the events: ' . json_last_error_msg());
        }

        $url     = rtrim($this->endpoint, '/') . '/api/ingest';
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->apiKey,
        ];

        $this->sendWithRetry($url, $headers, $payload);
    }

    private function sendWithRetry(string $url, array $headers, string $body): void
    {
        $lastException = null;

        for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
            if ($attempt > 0) {
                usleep($attempt * 200_000);
            }

            try {
                $status = $this->doRequest($url, $headers, $body);
            } catch (\Throwable $e) {
                // PSR-18 ClientException or similar transport error — retriable.
                $lastException = new ScryWatchException(
                    "ScryWatch ingest request failed: {$e->getMessage()}",
                    0,
                    $e
                );
                continue;
            }

            if ($status >= 200 && $status < 300) {
                return;
            }

            // A bad key or payload fails the same way every time. 429 can recover.
            if ($status >= 400 && $status < 500 && $status !== 429) {
                throw new ScryWatchException(
                    "ScryWatch ingest rejected the request with HTTP {$status}."
                );
            }

            // 0 = transport failure from CurlHttpClient (curl_exec returned false).
            // 429 and 5xx come from the server. All are retriable.
            $errorMsg = $status === 0
                ? 'ScryWatch ingest transport failure (curl error).'
                : "ScryWatch ingest returned HTTP {$status}.";

            $lastException = new ScryWatchException($errorMsg);
        }

        throw $lastException ?? new ScryWatchException('ScryWatch ingest failed after retries.');
    }

    private function doRequest(string $url, array $headers, string $body): int
    {
        if ($this->httpClient !== null
            && $this->requestFactory !== null
            && $this->streamFactory !== null
        ) {
            $stream  = $this->streamFactory->createStream($body);
            $request = $this->requestFactory->createRequest('POST', $url)
                ->withBody($stream)
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('Authorization', 'Bearer ' . $this->apiKey);

            $response = $this->httpClient->sendRequest($request);
            return $response->getStatusCode();
        }

        return (new CurlHttpClient())->post($url, $headers, $body);
    }
}
