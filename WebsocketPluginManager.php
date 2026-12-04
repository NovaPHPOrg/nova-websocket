<?php

declare(strict_types=1);

namespace nova\plugin\websocket;

use nova\framework\core\StaticRegister;
use nova\framework\route\RouteTrait;
use nova\plugin\corn\schedule\TaskerManager;
use nova\plugin\login\AdminPage;
use nova\plugin\login\route\Permission;

final class WebsocketPluginManager extends StaticRegister
{
    use RouteTrait;

    public function __construct()
    {
        $this->controllerNamespace = 'nova\\plugin\\websocket\\controller\\';
        $this->get('/websocket/api/config', $this->map('manage', 'config'));
        $this->post('/websocket/api/config', $this->map('manage', 'save'));
        $this->get('/websocket/api/status', $this->map('manage', 'status'));
        $this->post('/websocket/api/start', $this->map('manage', 'start'));
        $this->post('/websocket/api/stop', $this->map('manage', 'stop'));
    }

    public static function registerInfo(): void
    {
        $read = ['GET /websocket', 'GET /websocket/api/config', 'GET /websocket/api/status'];
        Permission::getInstance()->registerPermissions('WebSocket 查看', 'websocket_read', $read);
        Permission::getInstance()->registerPermissions('WebSocket 管理', 'websocket_manage', [
            ...$read, 'ANY /websocket/api/*',
        ]);
        self::getInstance()->bindPrefixDispatch('/websocket');
        AdminPage::bind(WebsocketTpl::getInstance());
        self::registerWatchdog();
    }

    public static function registerWatchdog(): void
    {
        $config = WebsocketConfig::read();
        $exists = TaskerManager::has(WatchdogTasker::NAME);
        if ((!$config->enabled || !$config->auto_restart) && !$exists) {
            return;
        }
        TaskerManager::synchronize(static function () use ($config): void {
            if ($config->enabled && $config->auto_restart) {
                TaskerManager::add('* * * * *', new WatchdogTasker(), WatchdogTasker::NAME, -1);
            } else {
                TaskerManager::del(WatchdogTasker::NAME);
            }
        });
    }
}
