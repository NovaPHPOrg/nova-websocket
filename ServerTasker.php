<?php

declare(strict_types=1);

namespace nova\plugin\websocket;

use nova\framework\core\Logger;
use nova\plugin\corn\schedule\TaskerAbstract;
use nova\plugin\corn\schedule\TaskerManager;
use Throwable;

final class ServerTasker extends TaskerAbstract
{
    public const NAME = 'WebSocket 服务';

    public function getTimeOut(): int
    {
        return 15;
    }

    public function onStart(): void
    {
        if (!WebSocket::isListening()) {
            TaskerManager::del(self::NAME);
            return;
        }
        if (!(RuntimeStore::read('control.json')['stopped'] ?? false)) {
            WebSocket::start();
        }
    }

    public function onStop(): void
    {
    }

    public function onAbort(Throwable $e): void
    {
        Logger::error('WebSocket 服务启动失败', ['error' => $e->getMessage()]);
    }
}
