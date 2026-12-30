<?php
declare(strict_types=1);

namespace ScryWatch\Laravel;

use Monolog\Formatter\NormalizerFormatter;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use ScryWatch\ScryWatchClient;

/**
 * Monolog handler that forwards log records to ScryWatch.
 *
 * Level mapping:
 *   DEBUG                              → debug
 *   INFO, NOTICE                       → info
 *   WARNING                            → warn
 *   ERROR, CRITICAL, ALERT, EMERGENCY  → error
 */
class ScryWatchMonologHandler extends AbstractProcessingHandler
{
    private readonly NormalizerFormatter $normalizer;

    public function __construct(private readonly ScryWatchClient $client, Level $level = Level::Debug)
    {
        parent::__construct($level, bubble: true);
        $this->normalizer = new NormalizerFormatter();
    }

    protected function write(LogRecord $record): void
    {
        $level = match ($record->level) {
            Level::Debug                            => 'debug',
            Level::Info, Level::Notice              => 'info',
            Level::Warning                          => 'warn',
            default                                 => 'error', // Error, Critical, Alert, Emergency
        };

        // Turns exceptions, dates and models in the context into plain values.
        $context = $this->normalizer->normalizeValue($record->context);

        $this->client->log($level, 'custom', $record->message, is_array($context) ? $context : []);
    }
}
