<?php

declare(strict_types=1);

namespace nova\plugin\websocket;

use InvalidArgumentException;

final readonly class WebsocketConfig
{
    public function __construct(
        public string $ip = '127.0.0.1',
        public int $port = 4405,
        public string $path = '/',
        public array $allowed_origins = [],
        public int $max_connections = 128,
        public int $max_package_size = 1048576,
        public int $idle_timeout = 300,
    ) {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('监听地址必须是有效 IP 地址');
        }
        foreach ([
            'port' => [$port, 1, 65535],
            'max_connections' => [$max_connections, 1, 512],
            'max_package_size' => [$max_package_size, 125, 16777216],
            'idle_timeout' => [$idle_timeout, 10, 86400],
        ] as $key => [$value, $min, $max]) {
            if ($value < $min || $value > $max) {
                throw new InvalidArgumentException("$key 必须在 $min 至 $max 之间");
            }
        }
        if (!preg_match('~^/[^\\s?#]*$~D', $path)) {
            throw new InvalidArgumentException('连接路径必须以 / 开头，且不能包含空白、查询串或 fragment');
        }
        foreach ($allowed_origins as $origin) {
            if (!is_string($origin) || !preg_match('~^https?://[^/\\s?#]+$~D', $origin)) {
                throw new InvalidArgumentException('Origin 必须是完整的 http(s)://域名[:端口]');
            }
        }
    }
}
