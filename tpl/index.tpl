<title id="title">WebSocket - {$title}</title>
<style id="style">
    #websocket-clients-wrap { overflow-x: auto; }
    #websocket-clients-table { width: 100%; min-width: 720px; border-collapse: collapse; }
    #websocket-clients-table th, #websocket-clients-table td {
        padding: 12px; text-align: left; overflow-wrap: anywhere;
        border-bottom: 1px solid rgb(var(--mdui-color-outline-variant));
    }
    .websocket-command { white-space: pre-wrap; overflow-wrap: anywhere; }
</style>
<div id="container" class="container p-4">
    <div class="d-flex justify-between items-center flex-wrap gap-3 mb-4">
        <div class="title-large">WebSocket</div>
        <div class="d-flex flex-wrap gap-2">
            <mdui-button id="websocket-refresh" icon="refresh" variant="outlined">刷新状态</mdui-button>
            <mdui-button id="websocket-start" icon="play_arrow" disabled>启动服务</mdui-button>
            <mdui-button id="websocket-stop" icon="stop" variant="outlined" disabled>停止并禁用</mdui-button>
        </div>
    </div>
    <p id="websocket-status" role="status" aria-live="polite">正在读取服务状态…</p>
    <p id="websocket-error" class="text-error" role="alert"></p>
    <p class="body-medium mb-4">默认关闭服务端。FPM 仅负责后台管理，WebSocket 在独立 PHP CLI 进程中运行，不占用 FPM worker。每 3 秒刷新在线状态。</p>
    <div class="title-medium mb-3">服务配置</div>
    <form id="websocket-form" class="row col-space16">
        <div class="col-xs12 d-flex flex-wrap gap-3">
            <mdui-checkbox name="enabled" disabled>启用服务端</mdui-checkbox>
            <mdui-checkbox name="auto_restart" disabled>corn 每分钟保活</mdui-checkbox>
        </div>
        <div class="col-xs12 col-md6"><mdui-text-field name="ip" label="监听 IP" required disabled></mdui-text-field></div>
        <div class="col-xs12 col-md6"><mdui-text-field name="port" label="监听端口" type="number" min="1" max="65535" required disabled></mdui-text-field></div>
        <div class="col-xs12 col-md6"><mdui-text-field name="path" label="连接路径" required disabled></mdui-text-field></div>
        <div class="col-xs12 col-md6"><mdui-text-field name="php_binary" label="PHP CLI 可执行文件绝对路径" required disabled></mdui-text-field></div>
        <div class="col-xs12 col-md4"><mdui-text-field name="max_connections" label="最大连接数" type="number" min="1" max="512" required disabled></mdui-text-field></div>
        <div class="col-xs12 col-md4"><mdui-text-field name="max_package_size" label="最大消息大小（字节）" type="number" min="125" max="16777216" required disabled></mdui-text-field></div>
        <div class="col-xs12 col-md4"><mdui-text-field name="idle_timeout" label="空闲超时（秒）" type="number" min="10" max="86400" required disabled></mdui-text-field></div>
        <div class="col-xs12"><mdui-text-field name="allowed_origins" label="允许的 Origin（每行一个，留空不限制）" rows="3" disabled></mdui-text-field></div>
        <div class="col-xs12"><mdui-text-field name="event_handler" label="WSEvent 处理器完整类名（可选，无参构造）" disabled></mdui-text-field></div>
        <div class="col-xs12">
            <p class="body-small">默认只监听本机。对外服务请配置 WSS 反向代理、Origin 白名单，并通过 websocket.handshake 事件验证业务身份。Origin 限制不等于登录认证。</p>
            <p class="body-small">监听配置变更会断开现有客户端；启用保活时由下一次调度拉起，也可等待停止后手动启动。</p>
            <mdui-button id="websocket-save" type="submit" icon="save" disabled>保存配置</mdui-button>
            <span id="websocket-config-status" role="status"></span>
        </div>
    </form>
    <div class="title-medium mt-4 mb-3">CLI 与保活部署</div>
    <p class="body-medium">先保存启用配置，再使用后台启动或以下前台命令。corn 需选择 CLI 调度方式，并配置系统 Cron；仅访问页面不能保证保活。</p>
    <pre id="websocket-cli-command" class="websocket-command"></pre>
    <pre id="websocket-cron-command" class="websocket-command"></pre>
    <p class="body-small">后台启动要求 PHP CLI 安装 pcntl/posix，Web 允许 proc_open；CLI、FPM 与 Cron 应使用相同应用用户和配置目录。日志：runtime/websocket/server.log。</p>
    <div class="title-medium mt-4 mb-3">在线客户端</div>
    <p id="websocket-clients-empty" role="status">正在加载…</p>
    <div id="websocket-clients-wrap">
        <table id="websocket-clients-table" hidden>
            <thead><tr><th>客户端 ID</th><th>来源 IP / 端口</th><th>Origin</th><th>连接时间</th><th>最近消息</th></tr></thead>
            <tbody id="websocket-clients"></tbody>
        </table>
    </div>
</div>
<script id="script" src="/websocket/static/js/index.js?v={$__v}"></script>
