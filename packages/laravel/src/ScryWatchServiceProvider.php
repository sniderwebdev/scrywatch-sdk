<?php
declare(strict_types=1);

namespace ScryWatch\Laravel;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\ServiceProvider;
use ScryWatch\ScryWatchClient;

class ScryWatchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/scrywatch.php',
            'scrywatch'
        );

        $this->app->singleton(ScryWatchClient::class, function ($app) {
            $config = $app['config']['scrywatch'];

            return new ScryWatchClient(
                endpoint:    $config['endpoint'],
                apiKey:      $config['api_key'] ?? '',
                service:     $config['service'] ?? null,
                environment: $config['environment'] ?? null,
                maxRetries:  (int) ($config['max_retries'] ?? 1),
            );
        });
    }

    public function boot(): void
    {
        // Send queued events after the response has gone out, and after each queued job, since a
        // queue worker may otherwise hold them until it is next used.
        $flush = function (): void {
            if ($this->app->resolved(ScryWatchClient::class)) {
                $this->app->make(ScryWatchClient::class)->flush();
            }
        };
        $this->app->terminating($flush);
        $this->app['events']->listen([JobProcessed::class, JobExceptionOccurred::class], $flush);

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/scrywatch.php' => config_path('scrywatch.php'),
            ], 'scrywatch-config');
        }
    }
}
