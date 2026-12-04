# nova-websocket

原生 PHP WebSocket 客户端与服务端，不依赖 Workerman、Swoole 或 ext-sockets。PHP 8.3+。

插件只提供开发接口，不注册后台菜单、管理表单、权限或用户配置。连接地址、监听参数和消息处理逻辑全部写在业务代码中。仅使用客户端时，不需要初始化服务端，也不会生成服务端配置、运行目录或定时任务。

## 仅使用客户端

直接创建客户端，FPM / CLI 均可，无需 corn、task、login 或 tpl：

```php
use nova\plugin\websocket\main\Client;

$client = new Client('wss://example.test/ws', timeout: 5, headers: [
    'Origin' => 'https://example.test',
    'Authorization' => 'Bearer your-business-token',
]);
try {
    $client->push('hello');
    while (true) {
        $frame = $client->recv();
        if ($frame->opcode === Client::OPCODE_CLOSE) {
            break;
        }
        if ($frame->opcode === Client::OPCODE_TEXT_FRAME) {
            YourBusiness::onMessage($frame->payload);
        }
    }
} finally {
    $client->abnormalClose();
}
```

支持 ws / wss（校验 TLS 证书）、文本/二进制、分片接收、ping/pong、关闭握手、读写超时和消息大小上限。`recv()` 对 ping/pong 也返回控制帧，ping 会自动回复同 payload 的 pong。`push($payload, Client::OPCODE_BINARY_FRAME)` 发送二进制；`close()` 执行关闭握手。连接和读取失败会抛异常，重连由业务代码决定。

## 在代码中注册服务端

服务端需要项目安装并初始化 Nova 的 corn / task 插件。在 `Application::onFrameworkStart()` 中注册，让 FPM 请求、后台任务和 CLI 都加载同一份业务代码：

```php
use app\websocket\ChatHandler;
use nova\plugin\websocket\WebSocket;
use nova\plugin\websocket\WebsocketConfig;

public function onFrameworkStart(): void
{
    WebSocket::listen(new WebsocketConfig(
        ip: '127.0.0.1',
        port: 4405,
        path: '/chat',
        allowed_origins: ['https://example.test'],
        max_connections: 128,
        max_package_size: 1048576,
        idle_timeout: 300,
    ), new ChatHandler());
}
```

处理器是开发者直接传入的对象，不是后台填写的类名，可以按业务需要构造：

```php
namespace app\websocket;

use nova\plugin\websocket\main\Server;
use nova\plugin\websocket\SocketInfo;
use nova\plugin\websocket\WSEvent;

final class ChatHandler implements WSEvent
{
    public function onConnect(Server $server, SocketInfo &$socket): mixed
    {
        return null;
    }

    public function onMsg(Server $server, ?string $message, SocketInfo &$socket): mixed
    {
        $server->push($socket->resource, $message);
        return null;
    }

    public function onClose(Server $server, SocketInfo &$socket): mixed
    {
        return null;
    }
}
```

`listen()` 只登记服务定义和 corn 定时任务，不阻塞当前请求。没有调用 `listen()` 就没有服务端功能。参数为只读代码配置，不读取或写入 `config/websocket.config.php`，不存在启用开关、处理器类名、PHP 路径或保活设置。

### FPM 启动方案

上述启动钩子只需调用 `listen()`，corn 会按已登记的任务启动服务。如需立即启动，可在业务初始化入口中调用（不要放入每次请求都会执行的应用启动钩子，以免后台任务自调用）：

```php
WebSocket::start();
```

`start()` 复用 Nova 的 `go()` 后台任务，当前业务请求不会进入监听循环；重复调用不会重复监听。不需要配置 PHP CLI 路径，也不要求 `proc_open`。

FPM 方案会由一个后台 FPM worker 持续运行监听循环，部署时须预留 worker，并确保 FPM 的进程回收策略允许长任务；不适合的环境使用 CLI 方案。后台任务加载应用启动钩子，因此处理器始终来自业务代码，而非序列化用户填写的类名。

### CLI 启动方案

同样在应用启动钩子中调用 `listen()`，然后以前台方式运行（相对于项目根目录）：

```sh
php src/nova/plugin/websocket/server.php start
```

也可以在已初始化应用的 CLI 入口调用 `WebSocket::run()`。CLI 前台运行不要求 pcntl/posix；安装 pcntl 时支持 SIGINT / SIGTERM。监听配置或业务处理代码变更后重启服务。

停止和查看状态：

```sh
php src/nova/plugin/websocket/server.php stop
php src/nova/plugin/websocket/server.php status
```

`stop` 暂停服务，已有连接会断开；corn 不会重新启动显式暂停的服务。再次 `start` 或由业务代码调用 `WebSocket::start()` 恢复。

### 调度职责

`listen()` 直接向 corn 幂等注册每分钟一次的服务检查任务。启动、异常后的重试由 corn 现有调度流程触发，插件不维护自己的调度器，也没有保活表单。corn 的触发方式属于 corn 的部署配置，不在这里另配 Cron 或调度模式。仅客户端使用时不要求安装 corn。

## 事件与推送

处理器内使用 `$server->push($socket->resource, $message)`、`pushWithId($socket->id, $message)`、`pushAll($message)` 或 `pushAllWithoutSelf($message, $socket->resource)`；第三个可选参数 opcode 为 1（文本）或 2（二进制）。

同时触发 `websocket.connect`、`websocket.message`、`websocket.close` 事件，数据包含 `server`、`socket`、`message`。握手前的 `websocket.handshake` 提供 `HandshakeRequest` 类型的 `request`、`socket`、`server` 和 `allowed`：

```php
EventManager::addListener('websocket.handshake', static function ($event, array &$data): void {
    $data['allowed'] = YourBusinessAuth::verify($data['request']);
});
```

`request->path()`、`header($name)`、`query($name)` 可供业务鉴权；认证头和查询串不会写入运行状态。Origin 白名单不是业务身份认证。

从同一应用的其他 FPM / CLI 进程推送：

```php
WebSocket::pushAll('notice');
WebSocket::pushWithId($connectionId, $binary, 2);
```

跨进程推送是入队，不代表对端已经收到；每秒处理，最多 100 条且编码后的总 payload 不超过 32 MiB。服务未就绪、队列满或消息过大会明确抛错；重启丢弃旧进程指令。需要可靠投递时使用业务队列与 ACK。

服务端使用 `stream_socket_server` / `stream_select`，事件处理器应快速返回。直接监听 ws，公开部署的 wss 由 TLS 反向代理提供。运行状态保存在 `runtime/websocket/`，CLI / FPM 应使用同一应用配置和运行目录。
