<?php

declare(strict_types=1);

use nova\framework\core\Context;
use nova\framework\core\Loader;
use nova\plugin\corn\CornManager;
use nova\plugin\websocket\RuntimeStore;
use nova\plugin\websocket\WebSocket;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$command = $argv[1] ?? '--help';
if (count($argv) > 2 || !in_array($command, ['start', 'stop', 'status', '--help'], true)) {
    fwrite(STDERR, "Usage: php server.php {start|stop|status}\n");
    exit(1);
}
if ($command === '--help') {
    echo "Usage: php server.php {start|stop|status}\nstart: run the code-registered server in the foreground\nstop: pause the server until an explicit start\n";
    exit(0);
}

$root = dirname(__DIR__, 3);
if (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
}
require $root . '/nova/framework/core/Loader.php';
$loader = new Loader();
require $root . '/nova/framework/helper.php';
require $root . '/nova/plugin/task/helper.php';

$exitCode = 0;
try {
    $config = is_file($root . '/config.php') ? require $root . '/config.php' : require $root . '/example.config.php';
    $_SERVER['HTTP_HOST'] = $config['domain'][0] ?? 'localhost';
    $context = new Context($loader);
    $context->init();
    CornManager::bootApplication();
    if (!WebSocket::isListening()) {
        throw new RuntimeException('请先在应用启动代码中调用 WebSocket::listen() 注册服务端');
    }
    if ($command === 'status') {
        echo json_encode(RuntimeStore::status(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    } elseif ($command === 'stop') {
        WebSocket::stop();
        echo "Server paused; shutdown requested.\n";
    } else {
        set_time_limit(0);
        WebSocket::run();
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'WebSocket: ' . $exception->getMessage() . "\n");
    $exitCode = 1;
} finally {
    if (isset($context)) {
        $context->destroy();
    }
}
exit($exitCode);
