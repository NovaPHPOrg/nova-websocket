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
if (count($argv) > 2 || !in_array($command, ['start', 'stop', 'status', '--daemon', '--help'], true)) {
    fwrite(STDERR, "Usage: php server.php {start|stop|status}\n");
    exit(1);
}
if ($command === '--help') {
    echo "Usage: php server.php {start|stop|status}\nstart: foreground, requires websocket.enabled=true\nstop: disable server and request shutdown\n";
    exit(0);
}
if ($command === '--daemon') {
    if (!function_exists('pcntl_fork') || !function_exists('posix_setsid')) {
        fwrite(STDERR, "Background launch requires PHP CLI pcntl and posix extensions (Linux/Unix).\n");
        exit(1);
    }
    $pid = pcntl_fork();
    if ($pid === -1) {
        exit(1);
    }
    if ($pid > 0) {
        exit(0);
    }
    if (posix_setsid() === -1) {
        fwrite(STDERR, "Unable to detach WebSocket process.\n");
        exit(1);
    }
    $pid = pcntl_fork();
    if ($pid === -1) {
        exit(1);
    }
    if ($pid > 0) {
        exit(0);
    }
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
    if ($command === 'status') {
        echo json_encode(RuntimeStore::status(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    } elseif ($command === 'stop') {
        WebSocket::stop();
        echo "Server disabled; shutdown requested.\n";
    } else {
        set_time_limit(0);
        CornManager::bootApplication();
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
