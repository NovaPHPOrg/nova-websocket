window.pageLoadFiles = ['Layer', 'Toaster'];

window.pageOnLoad = function () {
    const form = document.getElementById('websocket-form');
    const fields = [...form.querySelectorAll('[name]')];
    const save = document.getElementById('websocket-save');
    const start = document.getElementById('websocket-start');
    const stop = document.getElementById('websocket-stop');
    const refresh = document.getElementById('websocket-refresh');
    const status = document.getElementById('websocket-status');
    const error = document.getElementById('websocket-error');
    const configStatus = document.getElementById('websocket-config-status');
    const rows = document.getElementById('websocket-clients');
    const table = document.getElementById('websocket-clients-table');
    const empty = document.getElementById('websocket-clients-empty');
    const requests = new Set();
    let disposed = false;
    let loaded = false;
    let canManage = false;
    let busy = false;
    let polling = false;
    let loadingConfig = false;
    let server = null;
    let enabled = false;

    function updateControls() {
        fields.forEach(field => { field.disabled = !loaded || !canManage || busy; });
        save.disabled = !loaded || !canManage || busy;
        start.disabled = !loaded || !canManage || busy || !server || server.running || !enabled;
        stop.disabled = !loaded || !canManage || busy || !server || (!server.running && !enabled);
    }

    function failure(xhr, reason) {
        if (xhr.status === 401) return '登录已失效，请重新登录';
        if (xhr.status === 403) return '没有访问权限';
        try {
            const response = JSON.parse(xhr.responseText);
            if (response.msg) return response.msg;
        } catch (exception) {
            if (!(exception instanceof SyntaxError)) throw exception;
        }
        if (!xhr.status) return '网络连接失败，请检查网络后重试';
        if (reason === 'parsererror') return '接口返回非 JSON 响应，请检查登录与服务状态';
        return '请求失败（HTTP ' + xhr.status + '）';
    }

    function request(method, url, data, success, failed, complete) {
        const xhr = $.ajax({
            method, url, data, dataType: 'json',
            success(response) {
                if (disposed) return;
                if (!response || response.code !== 200) {
                    failed(response?.msg || '接口响应格式错误');
                    return;
                }
                success(response);
            },
            error(xhr, reason) {
                if (!disposed && reason !== 'abort') failed(failure(xhr, reason));
            },
            complete() {
                requests.delete(xhr);
                if (!disposed) complete?.();
            },
        });
        requests.add(xhr);
    }

    function loadConfig() {
        if (loadingConfig) return;
        loadingConfig = true;
        loaded = false;
        updateControls();
        request('GET', '/websocket/api/config', {}, response => {
            fields.forEach(field => {
                const value = response.data[field.name];
                if (field.tagName === 'MDUI-CHECKBOX') field.checked = value;
                else field.value = Array.isArray(value) ? value.join('\n') : String(value);
            });
            canManage = response.can_manage;
            enabled = response.data.enabled;
            loaded = true;
            configStatus.textContent = canManage ? '配置已加载' : '当前为只读权限';
            document.getElementById('websocket-cli-command').textContent = response.cli_command;
            document.getElementById('websocket-cron-command').textContent = response.cron_command;
            updateControls();
        }, message => {
            configStatus.textContent = '配置加载失败；点击刷新状态重试';
            $.toaster.error(message);
        }, () => {
            loadingConfig = false;
        });
    }

    function renderClients(clients) {
        rows.replaceChildren();
        table.hidden = clients.length === 0;
        empty.hidden = clients.length !== 0;
        empty.textContent = '暂无在线客户端';
        clients.forEach(client => {
            const row = document.createElement('tr');
            [client.id, client.ip + ' / ' + client.port, client.origin || '—',
                new Date(client.connected_at * 1000).toLocaleString(),
                new Date(client.last_seen * 1000).toLocaleString()].forEach(value => {
                const cell = document.createElement('td');
                cell.textContent = value;
                row.appendChild(cell);
            });
            rows.appendChild(row);
        });
    }

    function loadStatus() {
        if (polling) return;
        polling = true;
        refresh.loading = true;
        request('GET', '/websocket/api/status', {}, response => {
            server = response.data;
            status.textContent = server.running
                ? (server.healthy ? '运行中' : '进程存在，但心跳异常') + ' · PID ' + server.pid + ' · ' + server.listen
                    + ' · 在线 ' + server.clients.length + (server.pending_restart ? ' · 配置已变更，等待重启' : '')
                : '服务未运行';
            error.textContent = server.last_error;
            renderClients(server.clients);
            updateControls();
        }, message => {
            server = null;
            status.textContent = '状态加载失败，在线列表不可用';
            error.textContent = message;
            renderClients([]);
            empty.textContent = '无法获取在线客户端';
            updateControls();
        }, () => {
            polling = false;
            refresh.loading = false;
        });
    }

    function mutate(button, url, data, reloadConfig) {
        busy = true;
        button.loading = true;
        updateControls();
        request('POST', url, data, response => {
            $.toaster.success(response.msg);
            if (reloadConfig) loadConfig();
            loadStatus();
        }, message => { $.toaster.error(message); }, () => {
            busy = false;
            button.loading = false;
            updateControls();
        });
    }

    function submit(event) {
        event.preventDefault();
        if (!loaded || !canManage || busy || fields.some(field => field.reportValidity && !field.reportValidity())) return;
        const data = Object.fromEntries(fields.map(field => [
            field.name, field.tagName === 'MDUI-CHECKBOX' ? String(field.checked) : field.value,
        ]));
        mutate(save, '/websocket/api/config', data, true);
    }

    function startServer() {
        if (!start.disabled) mutate(start, '/websocket/api/start', {}, false);
    }

    function stopServer() {
        if (stop.disabled) return;
        $.layer.confirm({
            msg: '停止并禁用 WebSocket 服务端？现有客户端将断开，corn 不会重新拉起。',
            yes() {
                if (!disposed && !busy) mutate(stop, '/websocket/api/stop', {}, true);
            },
        });
    }

    function refreshAll() {
        if (!loaded && !busy) loadConfig();
        loadStatus();
    }

    form.addEventListener('submit', submit);
    start.addEventListener('click', startServer);
    stop.addEventListener('click', stopServer);
    refresh.addEventListener('click', refreshAll);
    loadConfig();
    loadStatus();
    const timer = setInterval(loadStatus, 3000);
    window.pageOnUnLoad = function () {
        disposed = true;
        clearInterval(timer);
        requests.forEach(xhr => xhr.abort());
        requests.clear();
        form.removeEventListener('submit', submit);
        start.removeEventListener('click', startServer);
        stop.removeEventListener('click', stopServer);
        refresh.removeEventListener('click', refreshAll);
    };
    return false;
};
