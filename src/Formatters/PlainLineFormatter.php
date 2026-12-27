<?php
namespace Bufferpunk\Logmachine\Formatters;

use Monolog\Formatter\LineFormatter;
use Monolog\LogRecord;

class PlainLineFormatter extends LineFormatter
{
    public function format(LogRecord $record): string
    {
        $context = $record->context;
        $level = $record->level->getName();
        if ($level === 'INFO' && !empty($context['_success'])) {
            $level = 'SUCCESS';
        }
        unset($context['_success']);

        return parent::format($record->with(
            context: $context,
            extra: array_merge($record->extra, [
                'level_colored' => "[ $level ]",
                'datetime_colored' => '[' . $record->datetime->format('Y-m-d H:i:s T') . ']',
            ])
        ));
    }
}
