<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

/**
 * Privacy-sanitized Monolog handler that publishes operational logs to a configured Discord channel.
 */
final class DiscordLogSink extends AbstractProcessingHandler
{
    public const int MAX_CONTENT_LENGTH = 1900;

    public function __construct(
        private readonly MessagePublisherInterface $publisher,
        private readonly string $channelId,
        int|string|Level $level = Level::Info,
        bool $bubble = true,
    ) {
        parent::__construct($level, $bubble);
    }

    protected function write(LogRecord $record): void
    {
        $sanitizedMsg = PrivacySanitizer::sanitizeString($record->message);
        $sanitizedCtx = $record->context !== [] ? PrivacySanitizer::sanitizeArray($record->context) : [];

        $line = sprintf('[%s] %s: %s', $record->level->getName(), $record->channel, $sanitizedMsg);
        if ($sanitizedCtx !== []) {
            $encoded = json_encode($sanitizedCtx, JSON_UNESCAPED_SLASHES);
            if (is_string($encoded)) {
                $line .= ' ' . $encoded;
            }
        }

        if (strlen($line) > self::MAX_CONTENT_LENGTH) {
            $line = substr($line, 0, self::MAX_CONTENT_LENGTH - 3) . '...';
        }

        $this->publisher->publish($this->channelId, $line);
    }
}
