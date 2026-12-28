<?php
declare(strict_types=1);

namespace ScryWatch\Laravel\Tests;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use ScryWatch\Laravel\ScryWatchChannel;
use ScryWatch\Laravel\ScryWatchServiceProvider;

class ScryWatchChannelTest extends TestCase
{
    private string $errorLog;
    private string|false $previousErrorLog;

    protected function setUp(): void
    {
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'scrywatch');
        $this->previousErrorLog = ini_set('error_log', $this->errorLog);
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ini_set('error_log', (string) $this->previousErrorLog);
        unlink($this->errorLog);
    }

    protected function getPackageProviders($app): array
    {
        return [ScryWatchServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('scrywatch.endpoint', 'http://127.0.0.1:1'); // nothing listens here
        $app['config']->set('scrywatch.max_retries', 0);
        $app['config']->set('logging.channels.scrywatch', [
            'driver' => 'custom',
            'via'    => ScryWatchChannel::class,
            'level'  => 'info',
        ]);
    }

    public function test_a_request_succeeds_when_scrywatch_is_down(): void
    {
        Route::get('/', function () {
            Log::channel('scrywatch')->debug('below the level');
            Log::channel('scrywatch')->error('failed', ['exception' => new \RuntimeException('boom')]);
            $this->assertSame('', file_get_contents($this->errorLog), 'nothing is sent during the request');
            return 'ok';
        });

        $this->get('/')->assertOk()->assertSee('ok');

        // The event was sent, and failed, once the response was done.
        $this->assertStringContainsString('1 event(s) were not delivered', (string) file_get_contents($this->errorLog));
    }
}
