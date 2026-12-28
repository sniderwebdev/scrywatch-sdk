<?php
declare(strict_types=1);

namespace ScryWatch\Laravel;

use Monolog\Level;
use Monolog\Logger;
use ScryWatch\ScryWatchClient;

/**
 * Laravel logging channel driver for ScryWatch.
 *
 * Add to config/logging.php channels:
 *
 *   'scrywatch' => [
 *       'driver' => 'custom',
 *       'via'    => \ScryWatch\Laravel\ScryWatchChannel::class,
 *       'level'  => 'info', // optional, default 'debug'
 *   ],
 *
 * Then use: Log::channel('scrywatch')->info('Something happened');
 */
class ScryWatchChannel
{
    /**
     * @param  array<string,mixed>  $config  Laravel logging channel config array
     *
     * Resolves the ScryWatchClient singleton registered by ScryWatchServiceProvider
     * from the IoC container. Do NOT instantiate ScryWatchClient directly here — that
     * would bypass the endpoint/apiKey/service/environment config.
     */
    public function __invoke(array $config): Logger
    {
        $client  = app(ScryWatchClient::class);
        $handler = new ScryWatchMonologHandler(
            $client,
            Logger::toMonologLevel($config['level'] ?? Level::Debug),
        );

        return new Logger('scrywatch', [$handler]);
    }
}
