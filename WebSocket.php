<?php

declare(strict_types=1);

namespace nova\plugin\websocket;

use nova\framework\core\Logger;
use nova\plugin\corn\schedule\TaskerManager;
use nova\plugin\websocket\main\Server;
use RuntimeException;

use function nova\plugin\task\go;

final class WebSocket
{
    private static ?WebsocketConfig $config = null;
    private static ?WSEvent $handler = null;

    public static function listen(WebsocketConfig $config, ?WSEvent $handler = null): void
    {
        if (!class_exists(TaskerManager::class)) {
            throw new RuntimeException('WebSocket 服务端需要安装 corn 插件');
        }
        self::$config = $config;
        self::$handler = $handler;
        if (!TaskerManager::synchronize(static function (): void {
            TaskerManager::add('* * * * *', new ServerTasker(), ServerTasker::NAME, -1);
        })) {
            Logger::warning('WebSocket 服务任务登记暂缓，将在下次应用启动时重试');
        }
    }

    public static function isListening(): bool
    {
        return self::$config !== null;
    }

    private static function configuration(): WebsocketConfig
    {
        return self::$config ?? throw new RuntimeException('请先在应用启动代码中调用 WebSocket::listen() 注册服务端');
    }

    public static function start(): array
    {
        self::configuration();
        return RuntimeStore::synchronized('launch', static function (): array {
            $status = RuntimeStore::status();
            if ($status['running']) {
                return $status;
            }
            if (!function_exists('nova\\plugin\\task\\go')) {
                throw new RuntimeException('WebSocket 后台启动需要先初始化 Nova task 插件');
            }
            RuntimeStore::write('control.json', ['stopped' => false]);
            $task = go('WebSocket 服务', static function (): void {
                WebSocket::run();
            }, 0);
            if ($task === null) {
                throw new RuntimeException('WebSocket 后台任务启动失败');
            }
            for ($i = 0; $i < 30; $i++) {
                usleep(100000);
                $status = RuntimeStore::status();
                if ($status['healthy']) {
                    return $status;
                }
            }
            throw new RuntimeException('WebSocket 服务未就绪，请查看 Nova 后台任务日志：' . $status['last_error']);
        });
    }

    public static function stop(): void
    {
        self::configuration();
        RuntimeStore::synchronized('launch', static function (): void {
            RuntimeStore::write('control.json', ['stopped' => true]);
        });
    }

    public static function run(): void
    {
        $config = self::configuration();
        (new Server($config, self::$handler))->run();
    }

    public static function pushAll(string $message, int $opcode = 1): void
    {
        self::queueMessage('broadcast', $message, $opcode);
    }

    public static function pushWithId(string $id, string $message, int $opcode = 1): void
    {
        self::queueMessage('send', $message, $opcode, $id);
    }

    private static function queueMessage(string $action, string $message, int $opcode, string $id = ''): void
    {
        $config = self::configuration();
        if (!in_array($opcode, [1, 2], true)) {
            throw new RuntimeException('只支持文本或二进制消息');
        }
        if ($opcode === 1 && preg_match('//u', $message) !== 1) {
            throw new RuntimeException('无效的 UTF-8 WebSocket 文本');
        }
        if (strlen($message) > $config->max_package_size) {
            throw new RuntimeException('消息超过 WebSocket 大小限制');
        }
        RuntimeStore::enqueue(['action' => $action, 'id' => $id, 'payload' => base64_encode($message), 'opcode' => $opcode]);
    }
}
