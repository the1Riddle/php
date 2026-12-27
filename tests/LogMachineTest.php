<?php

declare(strict_types=1);

namespace Bufferpunk\Logmachine\Tests;

use Bufferpunk\Logmachine\LogMachine;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use PHPUnit\Framework\TestCase;

final class LogMachineTest extends TestCase
{
    public function testDefaultLoggerOnlyWritesToStdout(): void
    {
        $handlers = LogMachine::create()->getHandlers();
        self::assertCount(1, $handlers);
        self::assertInstanceOf(StreamHandler::class, $handlers[0]);
        self::assertSame('php://stdout', $handlers[0]->getUrl());
    }

    public function testEnrichmentPreservesCallerContext(): void
    {
        $logger = LogMachine::create([
            'central' => ['user' => 'alice', 'module' => 'checkout'],
        ]);
        $handler = new TestHandler();
        $logger->setHandlers([$handler]);
        $logger->error('Payment failed', ['order_id' => 1234]);

        $record = $handler->getRecords()[0];
        self::assertSame(Level::Error, $record->level);
        self::assertSame(1234, $record->context['order_id']);
        self::assertSame('alice', $record->extra['user']);
        self::assertSame('checkout', $record->extra['module']);
    }
}
