<?php

declare(strict_types=1);

namespace nova\plugin\websocket\protocol;

use nova\plugin\websocket\WebsocketException;

final class HandshakeRequest
{
    private array $headers = [];
    private string $target;

    public function __construct(string $header)
    {
        $lines = explode("\r\n", $header);
        $first = array_shift($lines);
        if (!preg_match('~^GET (/[^\\x00-\\x20\\x7f#]*) HTTP/1\\.1$~D', $first, $match)) {
            throw new WebsocketException('无效的 WebSocket 握手请求', 1002);
        }
        $this->target = $match[1];
        foreach ($lines as $line) {
            if (!preg_match("/^([!#$%&'*+.^_`|~0-9A-Za-z-]+):[ \\t]*([^\\x00-\\x08\\x0a-\\x1f\\x7f]*)$/D", $line, $match)) {
                throw new WebsocketException('无效的 WebSocket 握手请求头', 1002);
            }
            $name = strtolower($match[1]);
            if (isset($this->headers[$name])) {
                throw new WebsocketException('重复的 WebSocket 握手请求头', 1002);
            }
            $this->headers[$name] = trim($match[2]);
        }
    }

    public function path(): string
    {
        return explode('?', $this->target, 2)[0];
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function query(string $name, mixed $default = null): mixed
    {
        parse_str(explode('?', $this->target, 2)[1] ?? '', $query);
        return $query[$name] ?? $default;
    }
}
