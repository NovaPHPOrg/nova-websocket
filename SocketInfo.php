<?php

declare(strict_types=1);

namespace nova\plugin\websocket;

use nova\plugin\websocket\protocol\MessageBuffer;

final class SocketInfo
{
    public bool $handshake = false;
    public mixed $data = null;
    public int $connected_at;
    public int $last_seen;
    public string $path = '';
    public string $origin = '';
    public string $read_buffer = '';
    public string $write_buffer = '';
    public bool $closing = false;
    public float $close_deadline = 0;
    public readonly MessageBuffer $messages;

    public function __construct(
        public readonly string $id,
        public readonly mixed $resource,
        public readonly string $ip,
        public readonly int $port,
        int $maxMessageSize = 1048576
    ) {
        $this->connected_at = $this->last_seen = time();
        $this->messages = new MessageBuffer($maxMessageSize);
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'ip' => $this->ip,
            'port' => $this->port,
            'connected_at' => $this->connected_at,
            'last_seen' => $this->last_seen,
            'path' => $this->path,
            'origin' => $this->origin,
        ];
    }
}
