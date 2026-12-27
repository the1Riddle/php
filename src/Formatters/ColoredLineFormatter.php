<?php
namespace Bufferpunk\Logmachine\Formatters;

use Monolog\Formatter\LineFormatter;
use Monolog\LogRecord;

class ColoredLineFormatter extends LineFormatter
{
    private const STYLES = [
        'DEBUG' => [30, '🐞'], 'INFO' => [34, 'ℹ️'], 'NOTICE' => [36, '🔰'],
        'WARNING' => [33, '⚠️'], 'ERROR' => [31, '‼️'], 'CRITICAL' => [35, '🔥'],
        'ALERT' => [41, '🚨'], 'EMERGENCY' => [41, '🛑'], 'SUCCESS' => [32, '✨'],
    ];

    private bool $color = true;
    private bool $emoji = true;

    public function setDecorations(bool $color, bool $emoji): void
    {
        $this->color = $color;
        $this->emoji = $emoji;
    }

    public function format(LogRecord $record): string
    {
        $context = $record->context;
        $level = $record->level->getName();
        if ($level === 'INFO' && !empty($context['_success'])) {
            $level = 'SUCCESS';
        }
        unset($context['_success']);
        [$code, $icon] = self::STYLES[$level];
        $prefix = $this->color ? "\033[1;{$code}m" : '';
        $reset = $this->color ? "\033[0m" : '';
        $label = " [ $level ]" . ($this->emoji ? " $icon" : '');
        $date = \DateTimeImmutable::createFromInterface($record->datetime)
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s T');

        return parent::format($record->with(
            context: $context,
            message: $prefix . $record->message . $reset,
            extra: array_merge($record->extra, [
                'level_colored' => $prefix . $label . $reset,
                'datetime_colored' => $prefix . "[$date]" . $reset,
            ])
        ));
    }
}
