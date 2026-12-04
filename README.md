# nova-websocket

Nova WebSocket 插件，将 Clean-PHP/websocket 的客户端、事件及推送接口迁移到 `nova\plugin\websocket`。客户端与服务端共用原生 PHP 帧解析器，服务端使用 `stream_socket_server` / `stream_select` 非阻塞事件循环，不依赖 Workerman、Swoole 或 CleanPHP。

## 默认与依赖

- **默认关闭服务端**，不会监听端口、启动进程或注册保活任务；客户端不受此开关影响。
- 仅依赖 Nova 的 `login`、`tpl`、`corn` 插件。按 Nova 插件结构安装到 `nova/plugin/websocket`，由 `package.php` 注册 `WebsocketPluginManager`。
- 当前项目通过 `Application::onFrameworkStart()` 显式注册，兼容已有配置文件；框架的 `StaticRegister` 会避免重复注册。
- PHP 8.3+。服务运行于独立 CLI 进程；FPM 和 CLI 可使用同一配置及运行目录。不是让 FPM 请求长时间运行 WebSocket，也不要求 ext-sockets。
- Linux/Unix 后台拉起需要 Web 允许 `proc_open`，所选 PHP **CLI** 安装 `pcntl`、`posix`。受限主机可由进程管理器以前台命令运行，无需在 Web 中 fork。

## 后台

系统菜单 → WebSocket（`/websocket`）。权限 `websocket_read` 只读配置和在线列表，`websocket_manage` 包含查看及配置、启停权限。

配置保存在原生 `websocket` 节点；只监听 `127.0.0.1:4405/`，启用开关默认 `false`。支持监听 IP、端口、路径、Origin 白名单、连接数、消息大小、空闲超时、CLI 路径和业务事件处理器。配置校验失败不会写入。

先勾选启用并保存，再点击启动。**停止并禁用**会持久化关闭开关，活动进程每秒检查后退出，保活不会重新启动它。监听配置变化会退出旧进程并断开连接；开启保活后下一分钟拉起，也可等待退出后手动启动。状态区分锁定进程与健康心跳；过期状态不会继续显示在线客户端。客户端 IP 为实际 TCP 对端，不信任转发头；反向代理部署时显示代理地址。

## CLI 与 corn 保活

以应用用户执行（以下路径相对于项目 `src/`）：

```sh
php nova/plugin/websocket/server.php start
php nova/plugin/websocket/server.php status
php nova/plugin/websocket/server.php stop
```

`start` 在前台运行，适用于 systemd / Supervisor / 容器主进程。手动前台运行不要求 pcntl/posix，未安装时通过后台停止开关退出。不要和其他服务共享同一个前台进程。

勾选 corn 保活后登记每分钟任务，只负责检查和拉起独立进程，不占用长期任务槽位。必须按 corn 插件配置实际触发源；推荐 `corn.mode=cli`，系统 Crontab：

```cron
* * * * * /usr/bin/php /absolute/path/to/src/nova/plugin/corn/corn.php --once
```

FPM 后台启动使用配置的 CLI 路径（默认 `PHP_BINDIR/php`），不是 `php-fpm` 可执行文件。CLI/FPM/Cron 必须共享同一 `config.php`、`config/` 和 `runtime/`，并有适当读写权限；默认运行目录权限为 0700。双重启动由进程持有的 `flock` 排他锁防护，不通过尝试绑定端口来判断服务身份，也不向缓存中的 PID 发送停止信号。日志位于 `runtime/websocket/server.log`。保活依赖实际调度，进程崩溃后恢复不是即时的。

## 客户端（FPM / CLI 均可）

```php
use nova\plugin\websocket\main\Client;

$client = new Client('wss://example.test/ws', timeout: 5, headers: [
    'Origin' => 'https://example.test',
    'Authorization' => 'Bearer your-business-token',
]);
try {
    $client->push('hello');
    $frame = $client->recv(); // DataFrame: opcode / payload / fin / status
} finally {
    $client->abnormalClose();
}
```

支持 `ws` / `wss`（验证 TLS 证书）、文本/二进制、分片接收、ping/pong、关闭握手、读写超时和消息大小上限。`recv()` 对 ping/pong 也返回控制帧，调用方按 opcode 判断；ping 自动回复携带原 payload 的 pong。`close()` 执行关闭握手；析构或 `abnormalClose()` 仅释放资源。

## 服务端事件与推送

实现 `WSEvent` 的 `onConnect(Server $ws, SocketInfo &$socket)`、`onMsg(Server $ws, ?string $msg, SocketInfo &$socket)`、`onClose(Server $ws, SocketInfo &$socket)`，方法返回类型为 `mixed`。将无参处理器完整类名保存到后台配置 `event_handler`，CLI 可自动加载；也可在应用启动钩子中调用 `WebSocket::setDefaultEventHandler()`，不要只在一次 FPM 请求里设置。

事件内使用 `$ws->push($socket->resource, $message)`、`pushWithId($socket->id, $message)`、`pushAll($message)`、`pushAllWithoutSelf($message, $socket->resource)`。第三个可选参数 opcode 为 1（文本）或 2（二进制）。

同时触发原生事件 `websocket.connect`、`websocket.message`、`websocket.close`，数据包含 `server`、`socket`、`message`。连接前触发 `websocket.handshake`，包含 `HandshakeRequest` 类型的 `request`、`socket`、`server` 和 `allowed`。请求提供 `path()`、`header($name)`、`query($name)`，仅在握手回调中使用，不会持久化认证头或查询串：

```php
EventManager::addListener('websocket.handshake', static function ($event, array &$data): void {
    $data['allowed'] = YourBusinessAuth::verify($data['request']);
});
```

从 FPM 或其他 CLI 进程推送：

```php
WebSocket::pushAll('notice');
WebSocket::pushWithId($clientId, $binary, 2);
```

跨进程推送是**入队**，不代表客户端已收到；每秒处理，队列上限 100 条且编码后总 payload 不超过 32 MiB，服务未就绪、队列满或消息过大会明确抛错。重启后丢弃旧进程的待处理指令，不提供可靠消息投递或业务确认；需要可靠投递时使用业务队列与 ACK。

迁移差异：`SocketInfo::resource` 是原生 PHP stream 资源，`id` 是服务实例隔离的字符串，不再将 PHP 8 Socket 对象强转整数。`Server` 构造参数改为 `WebsocketConfig` 与可选 `WSEvent`，建议通过 `WebSocket::run()` 启动。不保留有问题的 `isLock(port)` 端口猜测与手动掩码参数；客户端发送始终随机掩码，服务端不掩码。事件处理器应快速返回，不在事件循环中执行长时间阻塞操作。

## 对外部署

默认没有业务广播/echo，也不会因客户端消息自动广播。后台登录保护的是管理 API，不会自动认证独立 WebSocket 连接。Origin 白名单仅限制浏览器来源，不代替业务认证；公开监听前必须实现握手鉴权。不要把 URL Token、Cookie 或消息正文写入在线列表。

推荐保持本机监听，在 HTTPS 反代上提供 WSS，转发 `Upgrade` / `Connection` 并设置足够长的代理超时；此插件不直接管理证书。客户端应实现断线重连，并定期发送 ping，超时连接会被清理。
