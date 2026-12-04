<?php

declare(strict_types=1);

namespace nova\plugin\websocket\controller;

use InvalidArgumentException;
use nova\framework\core\Logger;
use nova\framework\http\Response;
use nova\plugin\login\controller\BaseAPIController;
use nova\plugin\websocket\RuntimeStore;
use nova\plugin\websocket\WebSocket;
use nova\plugin\websocket\WebsocketConfig;
use nova\plugin\websocket\WebsocketPluginManager;
use RuntimeException;

final class Manage extends BaseAPIController
{
    public function config(): Response
    {
        $config = WebsocketConfig::read();
        return $this->json([
            'code' => 200,
            'data' => $config,
            'can_manage' => array_intersect(['all', 'websocket_manage'], $this->userModel->role()->permissions) !== [],
            'cli_command' => escapeshellarg($config->php_binary) . ' ' . escapeshellarg(dirname(__DIR__) . '/server.php') . ' start',
            'cron_command' => '* * * * * php ' . escapeshellarg(dirname(__DIR__, 2) . '/corn/corn.php') . ' --once',
        ]);
    }

    public function status(): Response
    {
        return $this->json(['code' => 200, 'data' => RuntimeStore::status()]);
    }

    public function save(): Response
    {
        if (!$this->request->isPost()) {
            return $this->json(['code' => 405, 'msg' => '仅支持 POST'], 405);
        }
        try {
            RuntimeStore::synchronized('launch', function (): void {
                WebsocketConfig::read()->saveInput($this->request->post());
            });
        } catch (InvalidArgumentException $exception) {
            return $this->json(['code' => 400, 'msg' => $exception->getMessage()], 400);
        }
        WebsocketPluginManager::registerWatchdog();
        return $this->json(['code' => 200, 'msg' => '配置已保存；运行中的服务将退出，启用保活时由下一次调度按新配置拉起']);
    }

    public function start(): Response
    {
        if (!$this->request->isPost()) {
            return $this->json(['code' => 405, 'msg' => '仅支持 POST'], 405);
        }
        try {
            $status = WebSocket::start();
        } catch (InvalidArgumentException|RuntimeException $exception) {
            Logger::error('WebSocket 启动失败', ['error' => $exception->getMessage()]);
            return $this->json(['code' => 503, 'msg' => $exception->getMessage()], 503);
        }
        return $this->json(['code' => 200, 'msg' => '启动请求已处理，请以运行状态为准', 'data' => $status]);
    }

    public function stop(): Response
    {
        if (!$this->request->isPost()) {
            return $this->json(['code' => 405, 'msg' => '仅支持 POST'], 405);
        }
        WebSocket::stop();
        WebsocketPluginManager::registerWatchdog();
        return $this->json(['code' => 200, 'msg' => '服务端已禁用，已提交停止请求；保活不会重新启动']);
    }

    private function json(array $data, int $code = 200): Response
    {
        return Response::asJson($data, $code, ['Cache-Control' => 'no-store']);
    }
}
