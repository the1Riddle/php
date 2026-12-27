<?php
namespace Bufferpunk\Logmachine\Transports;

/** Apply a separate connection timeout when ElephantIO opens the TCP/TLS stream. */
final class SocketStream extends \ElephantIO\Stream\SocketStream
{
    public function open()
    {
        $timeout = $this->getTimeout();
        $connect = $this->options['connect_timeout'] ?? 0;
        if ($connect > 0) {
            $this->options['timeout'] = $timeout > 0 ? min($timeout, $connect) : $connect;
        }
        try {
            parent::open();
        } finally {
            $this->setTimeout($timeout);
        }
    }
}
