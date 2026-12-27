<?php
namespace Bufferpunk\Logmachine\Traits;

trait ColorfulLoggerTrait
{
    public function success(string $message, array $context = []): void
    {
        $context['_success'] = true;
        $this->info($message, $context);
    }

    public function warn(string $message, array $context = []): void
    {
        $this->warning($message, $context);
    }

    public function danger(string $message, array $context = []): void
    {
        $this->error($message, $context);
    }

    public function infoColor(string $message, array $context = []): void
    {
        $this->info($message, $context);
    }
}
