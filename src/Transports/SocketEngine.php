<?php
namespace Bufferpunk\Logmachine\Transports;

use ElephantIO\Engine\SocketIO\Version4X;

/** ElephantIO resets the timeout before the handshake and after negotiation. */
final class SocketEngine extends Version4X
{
    protected function initialize(&$options)
    {
        parent::initialize($options);
        $this->setDefaults(['timeout' => $options['timeout']]);
    }

    protected function setTimeout($timeout)
    {
        $limit = $this->defaults['timeout'];
        parent::setTimeout($limit > 0 ? min($timeout, $limit) : $timeout);
    }
}
