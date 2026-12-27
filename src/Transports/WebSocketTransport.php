<?php

namespace Bufferpunk\Logmachine\Transports;

use ElephantIO\Client as ElephantClient;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Psr\Log\LoggerInterface;

/**
 * Sends log records to a Socket.IO server via a persistent WebSocket connection.
 */
class WebSocketTransport extends AbstractProcessingHandler
{
    private ?ElephantClient $client = null;
    private array $config;
    private ?LoggerInterface $fallbackLogger;
    private bool $enabled;
    private float $retryAt = 0;

    /**
     * @param ?callable         $logParser      Retained for constructor compatibility.
     * @param array             $central        Transport configuration (see class docblock).
     * @param Level|int|string        $level          Minimum log level to handle.
     * @param bool              $bubble         Whether to bubble to other handlers.
     * @param LoggerInterface|null $fallbackLogger PSR-3 logger for transport errors.
     */
    public function __construct(
        ?callable $logParser,
        array $central,
        Level|int|string $level = Level::Debug,
        bool $bubble = true,
        ?LoggerInterface $fallbackLogger = null
    ) {
        parent::__construct($level, $bubble);

        $this->enabled       = !empty($central['websocket_enabled']);
        $this->config        = $this->normalizeConfig($central);
        $this->fallbackLogger = $fallbackLogger;

        if ($this->enabled) {
            $this->connect();
        }
    }

    private function normalizeConfig(array $central): array
    {
        return array_merge([
            'socketio_path' => 'api/socket.io',
            'headers'       => [],
            'timeout'       => 30,
            'connect_timeout' => 10,
            'verify_ssl'    => true,
            'user_agent'    => 'LogMachine-PHP/1.0',
            'reconnect_delay' => 1,
            'room'          => 'default-room',
        ], $central);
    }

    /**
     * Open the Socket.IO connection.
     * Errors are caught so that a connection failure does not crash the application.
     */
    private function connect(): void
    {
        try {
            if (empty($this->config['url'])) {
                throw new \InvalidArgumentException("WebSocket transport requires 'central.url'.");
            }
            if (empty($this->config['room'])) {
                throw new \InvalidArgumentException("WebSocket transport requires 'central.room'.");
            }

            $token = getenv('LM_AUTH_TOKEN') ?: getenv('lm_auth_token') ?: ($this->config['auth'] ?? null);
            $verify = $this->config['verify_ssl'];
            $ssl = ['verify_peer' => $verify !== false, 'verify_peer_name' => $verify !== false];
            if (is_string($verify)) {
                $ssl[is_dir($verify) ? 'capath' : 'cafile'] = $verify;
            }
            $options = [
                'ua' => $this->config['user_agent'],
                'context' => ['ssl' => $ssl],
                'timeout' => (float) $this->config['timeout'],
                'connect_timeout' => (float) $this->config['connect_timeout'],
                'stream_factory' => SocketStream::class,
                'sio_path' => $this->config['socketio_path'],
                'headers'  => $this->config['headers'],
            ];
            if ($token !== null && $token !== '') {
                $options['auth'] = ['token' => $token];
            }

            $this->client = new ElephantClient(new SocketEngine($this->config['url'], $options));

            $this->client->connect();
            $this->client->emit('join', ['room' => $this->config['room']]);
            $this->retryAt = 0;
        } catch (\Throwable $e) {
            $this->scheduleReconnect();
            $this->handleTransportError($e, 'WebSocket connect failed');
        }
    }

    protected function write(LogRecord $record): void
    {
        if (!$this->enabled || microtime(true) < $this->retryAt) {
            return;
        }
        if (!$this->client?->isConnected()) {
            $this->connect();
            if (!$this->client) {
                return;
            }
        }

        try {
            $logData = Payload::fromRecord($record);
            $token = getenv('LM_AUTH_TOKEN') ?: getenv('lm_auth_token') ?: ($this->config['auth'] ?? null);

            $this->client->emit('log', [
                'room'       => $this->config['room'],
                'data'       => $logData,
                'auth_token' => $token,
            ]);
        } catch (\Throwable $e) {
            $this->scheduleReconnect();
            $this->handleTransportError($e, 'WebSocket emit failed');
        }
    }

    private function handleTransportError(\Throwable $e, string $context): void
    {
        $message = "LogMachine WebSocketTransport – {$context}: {$e->getMessage()}";

        if ($this->fallbackLogger) {
            $this->fallbackLogger->error($message, ['exception' => $e->getMessage()]);
        } else {
            error_log($message);
        }
    }

    private function scheduleReconnect(): void
    {
        $this->close();
        $this->retryAt = microtime(true) + max(0, (float) $this->config['reconnect_delay']);
    }

    public function close(): void
    {
        try {
            $this->client?->disconnect();
        } catch (\Throwable) {
            // A failed connection can already be closed.
        } finally {
            $this->client = null;
            parent::close();
        }
    }
}
