<?php
namespace Bufferpunk\Logmachine\Transports;

use Monolog\Formatter\NormalizerFormatter;
use Monolog\Level;
use Monolog\LogRecord;

/** Shared wire format, independent of the terminal layout. */
final class Payload
{
    public static function fromRecord(LogRecord $record, array $parsed = []): array
    {
        $context = (new NormalizerFormatter())->format($record)['context'];
        $success = $record->level === Level::Info && !empty($context['_success']);
        unset($context['_success']);
        $message = $parsed['message'] ?? $record->message;

        return [
            'user' => $parsed['user'] ?? $record->extra['user'] ?? 'unknown',
            'module' => $parsed['module'] ?? $record->extra['module'] ?? 'app',
            'level' => $success ? 'SUCCESS' : $record->level->getName(),
            'timestamp' => $record->datetime->format(\DateTimeInterface::RFC3339_EXTENDED),
            'message' => preg_replace('/\x1b\[[0-9;]*m/', '', $message),
            'context' => $context,
        ];
    }
}
