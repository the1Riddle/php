<?php
namespace Bufferpunk\Logmachine\Tests;

use Bufferpunk\Logmachine\LogMachine;
use Bufferpunk\Logmachine\Transports\HttpTransport;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class OutputTest extends TestCase
{
    public function testLocalOutputsPreserveContextAndMessageContent(): void
    {
        $file = tmpfile();
        $logger = LogMachine::create([
            'log_file' => stream_get_meta_data($file)['uri'],
            'central' => ['default_format' => true],
            'local' => ['color' => false, 'emoji' => false],
        ]);
        [$general, $console] = $logger->getHandlers();
        $logger->setHandlers([$general]);
        $context = ['id' => 42, 'exception' => new \RuntimeException('declined')];
        $logger->error('Payment  {id} 🧾', $context);
        $record = new LogRecord(new \DateTimeImmutable(), 'test', Level::Error, 'Payment  {id} 🧾', $context);
        foreach ($logger->getProcessors() as $processor) {
            $record = $processor($record);
        }
        foreach ([$console->getFormatter()->format($record), stream_get_contents($file)] as $output) {
            self::assertStringContainsString('Payment  42 🧾', $output);
            self::assertStringContainsString('"id":42', $output);
            self::assertStringContainsString('RuntimeException', $output);
            self::assertStringContainsString('declined', $output);
            self::assertStringNotContainsString("\033", $output);
            self::assertStringNotContainsString('🤌', $output);
            self::assertStringNotContainsString('‼', $output);
            self::assertStringNotContainsString('🏁', $output);
        }
        $logger->close();
        fclose($file);
    }

    public function testColorAndEmojiCanBeDisabledIndependently(): void
    {
        foreach ([[true, false], [false, true]] as [$color, $emoji]) {
            $logger = LogMachine::create(['local' => compact('color', 'emoji')]);
            $record = new LogRecord(new \DateTimeImmutable(), 'test', Level::Info, 'done', ['_success' => true]);
            $out = $logger->getHandlers()[0]->getFormatter()->format($record);
            self::assertSame($color, str_contains($out, "\033"));
            self::assertSame($emoji, str_contains($out, '✨'));
            self::assertStringNotContainsString('_success', $out);
        }
    }

    public function testLevelAppliesToEveryHandlerAndErrorFileHasFloor(): void
    {
        foreach ([300, Level::Warning, 'critical'] as $level) {
            $logger = LogMachine::create([
                'level' => $level,
                'log_file' => 'php://memory',
                'error_file' => 'php://memory',
                'central' => ['http_enabled' => true, 'url' => 'http://127.0.0.1'],
            ]);
            [$http, $errors, $general, $console] = $logger->getHandlers();
            $expected = $level === 'critical' ? Level::Critical : Level::Warning;
            foreach ([$http, $general, $console] as $handler) {
                self::assertSame($expected, $handler->getLevel());
            }
            self::assertSame($level === 'critical' ? Level::Critical : Level::Error, $errors->getLevel());
        }
    }

    public function testInspectionRedactsSecretsCaseInsensitively(): void
    {
        $http = new HttpTransport(null, [
            'http_enabled' => true, 'room' => 'demo', 'url' => 'http://127.0.0.1',
            'auth' => 'dummy-token', 'headers' => ['aUtHoRiZaTiOn' => 'Bearer dummy-header'],
        ], Level::Warning);
        self::assertStringNotContainsString('dummy', json_encode($http->getConfig()));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testEnvironmentPrecedenceAndOneTimeLoading(): void
    {
        $dir = sys_get_temp_dir() . '/lm-' . bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $cwd = getcwd();
        try {
            chdir($dir);
            putenv('LM_ENV_LOADED');
            putenv('LM_AUTH_TOKEN=process');
            file_put_contents('.env', "LM_AUTH_TOKEN=file\nLM_TEST_VALUE=first\n");
            LogMachine::create();
            self::assertSame('process', getenv('LM_AUTH_TOKEN'));
            self::assertSame('process', $_ENV['LM_AUTH_TOKEN']);
            self::assertSame('process', $_SERVER['LM_AUTH_TOKEN']);
            file_put_contents('.env', "LM_TEST_VALUE=second\n");
            LogMachine::create();
            self::assertSame('first', getenv('LM_TEST_VALUE'));
        } finally {
            chdir($cwd);
            unlink($dir . '/.env');
            rmdir($dir);
        }
    }
}
