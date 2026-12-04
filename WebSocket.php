<?php

declare(strict_types=1);

namespace nova\plugin\websocket;

use nova\framework\core\Context;
use nova\plugin\websocket\main\Server;
use RuntimeException;

final class WebSocket
{
    private static ?WSEvent $eventHandler = null;

    public static function setDefaultEventHandler(WSEvent $handler): void
    {
        self::$eventHandler = $handler;
    }

    public static function eventHandler(WebsocketConfig $config): ?WSEvent
    {
        return self::$eventHandler ?? ($config->event_handler !== '' ? new ($config->event_handler)() : null);
    }

    public static function start(): array
    {
        return RuntimeStore::synchronized('launch', static function (): array {
            $config = WebsocketConfig::read();
            if (!$config->enabled) {
                throw new RuntimeException('WebSocket 服务端已关闭，请先保存启用配置');
            }
            $config->validate();
            $status = RuntimeStore::status();
            if ($status['running']) {
                return $status;
            }
            if (!function_exists('proc_open')) {
                throw new RuntimeException('后台启动需要 proc_open；请通过 CLI 手动启动服务');
            }
            $process = proc_open(
                [$config->php_binary, __DIR__ . '/server.php', '--daemon'],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', RuntimeStore::path('server.log'), 'a'],
                    2 => ['file', RuntimeStore::path('server.log'), 'a'],
                ],
                $pipes,
                ROOT_PATH
            );
            if (!is_resource($process) || proc_close($process) !== 0) {
                throw new RuntimeException('CLI 启动失败，请检查 runtime/websocket/server.log 及 PHP CLI 的 pcntl/posix 扩展');
            }
            for ($i = 0; $i < 20; $i++) {
                usleep(100000);
                $status = RuntimeStore::status();
                if ($status['healthy']) {
                    return $status;
                }
            }
            throw new RuntimeException('服务未就绪，请检查 runtime/websocket/server.log：' . $status['last_error']);
        });
    }

    public static function stop(): void
    {
        RuntimeStore::synchronized('launch', static function (): void {
            Context::instance()->config()->reloadFromDisk();
            Context::instance()->config()->set('websocket.enabled', false);
        });
    }

    public static function run(): void
    {
        $config = WebsocketConfig::read();
        if (!$config->enabled) {
            throw new RuntimeException('WebSocket 服务端已关闭');
        }
        $config->validate();
        (new Server($config, self::eventHandler($config)))->run();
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
        if (!in_array($opcode, [1, 2], true)) {
            throw new RuntimeException('只支持文本或二进制消息');
        }
        if ($opcode === 1 && preg_match('//u', $message) !== 1) {
            throw new RuntimeException('无效的 UTF-8 WebSocket 文本');
        }
        if (strlen($message) > WebsocketConfig::read()->max_package_size) {
            throw new RuntimeException('消息超过 WebSocket 大小限制');
        }
        RuntimeStore::enqueue(['action' => $action, 'id' => $id, 'payload' => base64_encode($message), 'opcode' => $opcode]);
    }
}
