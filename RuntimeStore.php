<?php

declare(strict_types=1);

namespace nova\plugin\websocket;

use RuntimeException;

final class RuntimeStore
{
    public static function path(string $name): string
    {
        $dir = RUNTIME_PATH . DIRECTORY_SEPARATOR . 'websocket';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('无法创建 WebSocket 运行目录');
        }
        return $dir . DIRECTORY_SEPARATOR . $name;
    }

    public static function synchronized(string $name, callable $callback): mixed
    {
        $lock = fopen(self::path($name . '.lock'), 'c');
        if ($lock === false) {
            throw new RuntimeException('无法打开 WebSocket 控制锁');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('无法获取 WebSocket 控制锁');
            }
            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function write(string $name, array $data): void
    {
        $path = self::path($name);
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            if (file_put_contents($tmp, json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)) === false ||
                !rename($tmp, $path)) {
                throw new RuntimeException('无法保存 WebSocket 运行状态');
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    public static function read(string $name): array
    {
        $path = self::path($name);
        if (!is_file($path)) {
            return [];
        }
        $data = file_get_contents($path);
        if ($data === false) {
            throw new RuntimeException('无法读取 WebSocket 运行状态');
        }
        return json_decode($data, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function status(): array
    {
        $lock = fopen(self::path('server.lock'), 'c');
        if ($lock === false) {
            throw new RuntimeException('无法读取 WebSocket 服务锁');
        }
        try {
            $unlocked = flock($lock, LOCK_EX | LOCK_NB, $wouldBlock);
            if (!$unlocked && !$wouldBlock) {
                throw new RuntimeException('无法检查 WebSocket 服务锁');
            }
            $state = self::read('status.json');
            $running = !$unlocked;
            $healthy = $running && ($state['ready'] ?? false) && ($state['heartbeat'] ?? 0) >= time() - 5;
            return [
                'running' => $running,
                'healthy' => $healthy,
                'pid' => $running ? ($state['pid'] ?? null) : null,
                'started_at' => $state['started_at'] ?? null,
                'heartbeat' => $state['heartbeat'] ?? null,
                'listen' => $state['listen'] ?? '',
                'clients' => $healthy ? ($state['clients'] ?? []) : [],
                'last_error' => $state['last_error'] ?? '',
                'pending_restart' => $running && ($state['fingerprint'] ?? '') !== WebsocketConfig::read()->fingerprint(),
            ];
        } finally {
            if ($unlocked ?? false) {
                flock($lock, LOCK_UN);
            }
            fclose($lock);
        }
    }

    public static function enqueue(array $command): void
    {
        self::synchronized('commands', static function () use ($command): void {
            $state = self::status();
            if (!$state['healthy']) {
                throw new RuntimeException('WebSocket 服务未就绪');
            }
            $commands = self::read('commands.json');
            if (count($commands) >= 100) {
                throw new RuntimeException('WebSocket 指令队列已满');
            }
            $bytes = strlen($command['payload']) + array_sum(array_map(
                static fn (array $item): int => strlen($item['payload']),
                $commands
            ));
            if ($bytes > 33554432) {
                throw new RuntimeException('WebSocket 指令队列超过 32 MiB');
            }
            $command['pid'] = $state['pid'];
            $command['started_at'] = $state['started_at'];
            $commands[] = $command;
            self::write('commands.json', $commands);
        });
    }

    public static function drain(): array
    {
        return self::synchronized('commands', static function (): array {
            $commands = self::read('commands.json');
            if ($commands !== []) {
                self::write('commands.json', []);
            }
            return $commands;
        });
    }
}
