<?php

declare(strict_types=1);

namespace nova\plugin\websocket;

use nova\framework\core\Instance;
use nova\framework\http\Request;
use nova\framework\http\Response;

use function nova\framework\route;

use nova\framework\route\Route;
use nova\plugin\login\AdminPageInterface;

use nova\plugin\tpl\ViewResponse;

final class WebsocketTpl extends Instance implements AdminPageInterface
{
    public function registerRouter(string $model, string $controller): void
    {
        Route::getInstance()->get('/websocket', route($model, $controller, 'init'));
    }

    public function route(ViewResponse $view, Request $request): ?Response
    {
        return $request->getPath() === '/websocket'
            ? $view->asTpl(__DIR__ . '/tpl/index')
            : null;
    }

    public function menu(): array
    {
        return ['title' => 'WebSocket', 'icon' => 'sensors', 'url' => '/websocket', 'pjax' => true];
    }
}
