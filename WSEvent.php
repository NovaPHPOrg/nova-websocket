<?php

declare(strict_types=1);

namespace nova\plugin\websocket;

use nova\plugin\websocket\main\Server;

interface WSEvent
{
    public function onConnect(Server $ws, SocketInfo &$socket): mixed;

    public function onClose(Server $ws, SocketInfo &$socket): mixed;

    public function onMsg(Server $ws, ?string $msg, SocketInfo &$socket): mixed;
}
