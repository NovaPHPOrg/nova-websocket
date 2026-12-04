<?php

declare(strict_types=1);

namespace nova\plugin\websocket;

use nova\framework\core\Logger;
use nova\plugin\corn\schedule\TaskerAbstract;
use Throwable;

final class WatchdogTasker extends TaskerAbstract
{
    public const NAME = 'WebSocket 服务保活';

    public function getTimeOut(): int
    {
        return 15;
    }

    public function onStart(): void
    {
        $config = WebsocketConfig::read();
        if ($config->enabled && $config->auto_restart) {
            WebSocket::start();
        }
    }

    public function onStop(): void
    {
    }

    public function onAbort(Throwable $e): void
    {
        Logger::error('WebSocket 保活失败', ['error' => $e->getMessage()]);
    }
}
