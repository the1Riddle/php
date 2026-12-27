<?php
namespace Bufferpunk\Logmachine\Tests;

use Bufferpunk\Logmachine\LogMachine;
use Bufferpunk\Logmachine\Transports\HttpTransport;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use PHPUnit\Framework\TestCase;

final class TransportTest extends TestCase
{
    private $server;
    private $output;
    private string $dir;
    private string $url;
    private array $env = [];

    protected function setUp(): void
    {
        if (!getenv('LM_INTEGRATION')) {
            self::markTestSkipped('Enable LM_INTEGRATION with Node and socket.io installed');
        }
        $this->dir = sys_get_temp_dir() . '/lm-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
        foreach (['LM_AUTH_TOKEN' => 'dummy', 'LM_ENV_LOADED' => 'true', 'NO_PROXY' => '127.0.0.1', 'no_proxy' => '127.0.0.1'] as $key => $value) {
            $this->env[$key] = getenv($key);
            putenv("$key=$value");
        }
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            fclose($this->output);
            proc_close($this->server);
        }
        foreach ($this->env as $key => $value) {
            putenv($value === false ? $key : "$key=$value");
        }
        if (isset($this->dir)) {
            foreach (glob($this->dir . '/*') as $file) {
                unlink($file);
            }
            rmdir($this->dir);
        }
    }

    private function start(string $mode, int $port = 0): void
    {
        $this->server = proc_open(
            ['node', __DIR__ . '/receiver.cjs', $mode, $port, $this->dir],
            [1 => ['pipe', 'w']], $pipes
        );
        $this->output = $pipes[1];
        $this->url = ($mode === 'tls' ? 'https' : 'http') . '://127.0.0.1:' . $this->read()['port'];
    }

    private function read(): array
    {
        $read = [$this->output];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, 3), 'Timed out waiting for receiver');
        $line = fgets($this->output);
        self::assertNotFalse($line, 'Receiver exited');
        return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    }

    private function logger(array $central, Level $level = Level::Warning, array $options = []): \Bufferpunk\Logmachine\ColorLogger
    {
        $logger = LogMachine::create($options + [
            'level' => $level,
            'log_file' => $this->dir . '/local',
            'transport_error_file' => $this->dir . '/errors',
            'central' => $central + [
                'url' => $this->url, 'user' => 'Alice', 'module' => 'Shop',
                'user_agent' => 'SDK-Test', 'timeout' => 2,
            ],
        ]);
        $logger->setHandlers(array_filter($logger->getHandlers(), static fn($handler) =>
            !($handler instanceof StreamHandler && $handler->getUrl() === 'php://stdout')));
        return $logger;
    }

    public function testBothTransportsSendSameStructuredEvent(): void
    {
        $this->start('both');
        $logger = $this->logger(['http_enabled' => true, 'websocket_enabled' => true], Level::Info);
        $logger->success('Order  {id} 🎉', ['id' => 7, 'exception' => new \RuntimeException('details')]);
        $events = $this->read() + $this->read() + $this->read();
        self::assertSame('alice_shop', $events['joined']);
        self::assertSame('SDK-Test', $events['agent']);
        self::assertSame($events['http'], $events['socket']);
        self::assertSame('SUCCESS', $events['http']['level']);
        self::assertSame('Order  7 🎉', $events['http']['message']);
        self::assertSame(7, $events['http']['context']['id']);
        self::assertSame('details', $events['http']['context']['exception']['message']);
        self::assertArrayNotHasKey('_success', $events['http']['context']);
        $logger->close();
    }

    public function testSocketRecoversAfterFailedStartup(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) explode(':', stream_socket_get_name($listener, false))[1];
        fclose($listener);
        $this->url = "http://127.0.0.1:$port";
        $logger = $this->logger(['websocket_enabled' => true, 'reconnect_delay' => 0]);
        $logger->warning('offline');
        self::assertStringContainsString('offline', file_get_contents($this->dir . '/local'));
        $this->start('recovery', $port);
        $logger->info('filtered');
        $logger->warning('online');
        self::assertSame('alice_shop', $this->read()['joined']);
        self::assertSame('online', $this->read()['socket']['message']);
        $logger->close();
    }

    public function testDelayedHandshakeIsBounded(): void
    {
        $this->start('delay');
        $start = microtime(true);
        $logger = $this->logger(['websocket_enabled' => true, 'timeout' => 0.25]);
        self::assertLessThan(0.65, microtime(true) - $start);
        self::assertStringContainsString('connect failed', file_get_contents($this->dir . '/errors'));
        $logger->close();
    }

    public function testTlsTrustAndDefaultRejection(): void
    {
        $cert = $this->dir . '/cert.pem';
        $process = proc_open(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
            '-subj', '/CN=127.0.0.1', '-addext', 'subjectAltName=IP:127.0.0.1',
            '-keyout', $this->dir . '/key.pem', '-out', $cert], [2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertSame(0, proc_close($process));
        $this->start('tls');
        $this->logger(['websocket_enabled' => true])->close();
        self::assertStringContainsString('connect failed', file_get_contents($this->dir . '/errors'));
        $logger = $this->logger(['websocket_enabled' => true, 'verify_ssl' => $cert]);
        $logger->error('trusted');
        self::assertSame('alice_shop', $this->read()['joined']);
        self::assertSame('trusted', $this->read()['socket']['message']);
        $logger->close();

        $logger = $this->logger(['websocket_enabled' => true, 'verify_ssl' => false]);
        $logger->error('test only');
        self::assertSame('alice_shop', $this->read()['joined']);
        self::assertSame('test only', $this->read()['socket']['message']);
        $logger->close();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retryModes')]
    public function testRetryHasStableKeyAndWarning(string $mode): void
    {
        $this->start($mode);
        $logger = $this->logger(['http_enabled' => true, 'timeout' => 0.25], options: ['http_retries' => 1]);
        $logger->warning('first');
        $logger->warning('second');
        $first = $this->read();
        self::assertNotEmpty($first['key']);
        self::assertSame($first, $this->read());
        self::assertNotSame($first['key'], $this->read()['key']);
        self::assertStringContainsString('Retrying', file_get_contents($this->dir . '/errors'));
    }

    public static function retryModes(): array
    {
        return [['retry'], ['slow']];
    }

    public function testDefaultProbeUsesApiRoot(): void
    {
        $this->start('default');
        $http = $this->logger(['http_enabled' => true])->getHandlers()[0];
        self::assertTrue($http->testConnection());
        $sample = require __DIR__ . '/../config/logmachine.php';
        self::assertSame('/api', $sample['central']['health_endpoint']);
        self::assertSame(0, $sample['http_retries']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retryModes')]
    public function testNoRetryByDefault(string $mode): void
    {
        $this->start($mode);
        $logger = $this->logger(['http_enabled' => true, 'timeout' => 0.25]);
        $logger->warning('first');
        $logger->warning('second');
        self::assertSame('first', $this->read()['http']['message']);
        self::assertSame('second', $this->read()['http']['message']);
        $errors = file_get_contents($this->dir . '/errors');
        self::assertStringContainsString('HTTP log transport failed', $errors);
        self::assertStringNotContainsString('Retrying', $errors);
    }

    public function testHealthPathAndPermanentFailure(): void
    {
        $this->start('denied');
        $logger = $this->logger(['http_enabled' => true, 'health_endpoint' => '/ready'], options: ['http_retries' => 1]);
        $http = $logger->getHandlers()[0];
        self::assertInstanceOf(HttpTransport::class, $http);
        self::assertTrue($http->testConnection());
        $logger->error('denied');
        $errors = file_get_contents($this->dir . '/errors');
        self::assertStringContainsString('401', $errors);
        self::assertStringNotContainsString('Retrying', $errors);
    }
}
