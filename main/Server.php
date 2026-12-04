<?php

declare(strict_types=1);

namespace nova\plugin\websocket\main;

use nova\framework\core\Logger;
use nova\framework\event\EventManager;
use nova\plugin\websocket\protocol\Frame;
use nova\plugin\websocket\protocol\HandshakeRequest;
use nova\plugin\websocket\RuntimeStore;
use nova\plugin\websocket\SocketInfo;
use nova\plugin\websocket\WebsocketConfig;
use nova\plugin\websocket\WebsocketException;
use nova\plugin\websocket\WSEvent;
use RuntimeException;
use Throwable;

final class Server
{
    public const OPCODE_TEXT_FRAME = 1;
    public const OPCODE_BINARY_FRAME = 2;
    private const MAX_BUFFERED_BYTES = 33554432;

    /** @var array<int, SocketInfo> */
    private array $clients = [];
    /** @var resource|null */
    private $listener = null;
    private int $startedAt;
    private string $instance;
    private string $lastError = '';
    private bool $running = false;
    private bool $ready = false;
    private int $sequence = 0;
    private int $outgoingBytes = 0;

    public function __construct(private WebsocketConfig $config, private ?WSEvent $handler = null)
    {
        $this->startedAt = time();
        $this->instance = bin2hex(random_bytes(8));
    }

    public function run(): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('服务端必须运行于独立 PHP CLI 进程');
        }
        $lock = fopen(RuntimeStore::path('server.lock'), 'c');
        if ($lock === false) {
            throw new RuntimeException('无法打开 WebSocket 服务锁');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($lock);
            if ($wouldBlock) {
                return;
            }
            throw new RuntimeException('无法锁定 WebSocket 服务');
        }
        $signals = [];
        $asyncSignals = false;
        try {
            $this->snapshot();
            $host = str_contains($this->config->ip, ':') ? '[' . $this->config->ip . ']' : $this->config->ip;
            $listener = stream_socket_server("tcp://$host:{$this->config->port}", $errno, $error);
            if ($listener === false) {
                throw new RuntimeException("WebSocket 监听失败 ($errno): $error");
            }
            $this->listener = $listener;
            stream_set_blocking($listener, false);
            $this->running = $this->ready = true;
            if (function_exists('pcntl_async_signals')) {
                $asyncSignals = pcntl_async_signals(true);
                foreach ([SIGTERM, SIGINT] as $signal) {
                    $signals[$signal] = pcntl_signal_get_handler($signal);
                    pcntl_signal($signal, function (): void {
                        $this->running = false;
                    });
                }
            }
            $this->snapshot();
            $nextTick = microtime(true) + 1;
            while ($this->running) {
                $this->poll();
                if (microtime(true) >= $nextTick) {
                    $this->tick();
                    $nextTick = microtime(true) + 1;
                }
            }
        } catch (Throwable $exception) {
            $this->lastError = $exception->getMessage();
            Logger::error('WebSocket 服务异常', ['error' => $this->lastError]);
            throw $exception;
        } finally {
            foreach ($this->clients as $socket) {
                $this->disconnect($socket);
            }
            if (is_resource($this->listener)) {
                fclose($this->listener);
                $this->listener = null;
            }
            foreach ($signals as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
            if ($signals !== []) {
                pcntl_async_signals($asyncSignals);
            }
            $this->ready = $this->running = false;
            try {
                $this->snapshot();
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private function poll(): void
    {
        $read = [$this->listener];
        $write = [];
        foreach ($this->clients as $socket) {
            if (!$socket->closing) {
                $read[] = $socket->resource;
            }
            if ($socket->write_buffer !== '') {
                $write[] = $socket->resource;
            }
        }
        $except = [];
        $warning = '';
        set_error_handler(static function (int $code, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        });
        try {
            $selected = stream_select($read, $write, $except, 0, 200000);
        } finally {
            restore_error_handler();
        }
        if (!$this->running) {
            return;
        }
        if ($selected === false) {
            throw new RuntimeException('WebSocket select 失败：' . $warning);
        }
        foreach ($write as $stream) {
            $socket = $this->clients[(int)$stream] ?? null;
            if ($socket === null) {
                continue;
            }
            try {
                $this->flush($socket);
            } catch (Throwable $exception) {
                $this->clientError($socket, $exception);
            }
        }
        foreach ($read as $stream) {
            if ($stream === $this->listener) {
                $this->accept();
                continue;
            }
            $socket = $this->clients[(int)$stream] ?? null;
            if ($socket === null || $socket->closing) {
                continue;
            }
            try {
                $this->receive($socket);
            } catch (Throwable $exception) {
                $this->clientError($socket, $exception);
            }
        }
    }

    private function accept(): void
    {
        $stream = stream_socket_accept($this->listener, 0, $peer);
        if ($stream === false) {
            throw new RuntimeException('WebSocket 无法接受新连接');
        }
        if (count($this->clients) >= $this->config->max_connections) {
            fclose($stream);
            Logger::warning('WebSocket 连接数已达上限');
            return;
        }
        stream_set_blocking($stream, false);
        $separator = strrpos($peer, ':');
        $this->clients[(int)$stream] = new SocketInfo(
            $this->instance . '-' . ++$this->sequence,
            $stream,
            trim(substr($peer, 0, $separator), '[]'),
            (int)substr($peer, $separator + 1),
            $this->config->max_package_size
        );
    }

    private function receive(SocketInfo $socket): void
    {
        $chunk = fread($socket->resource, 8192);
        if ($chunk === false) {
            throw new RuntimeException('WebSocket 读取失败');
        }
        if ($chunk === '') {
            if (feof($socket->resource)) {
                $this->disconnect($socket);
            }
            return;
        }
        $socket->read_buffer .= $chunk;
        $buffered = array_sum(array_map(
            static fn (SocketInfo $client): int => strlen($client->read_buffer) + $client->messages->size(),
            $this->clients
        ));
        if ($buffered > self::MAX_BUFFERED_BYTES) {
            throw new WebsocketException('WebSocket 总接收缓冲区已满', 1009);
        }
        if (!$socket->handshake && !$this->handshake($socket)) {
            return;
        }
        while (!$socket->closing && isset($this->clients[(int)$socket->resource])) {
            $frame = Frame::decode($socket->read_buffer, true, $this->config->max_package_size);
            if ($frame === null) {
                break;
            }
            $socket->last_seen = time();
            $message = $socket->messages->accept($frame);
            if ($message === null) {
                continue;
            }
            switch ($message->opcode) {
                case 8:
                    $this->queue($socket, Frame::encode($message->payload, 8, false));
                    $socket->closing = true;
                    $socket->close_deadline = microtime(true) + 3;
                    break;
                case 9:
                    $this->queue($socket, Frame::encode($message->payload, 10, false));
                    break;
                case 10:
                    break;
                default:
                    $this->notify('message', $socket, $message->payload);
            }
        }
    }

    private function handshake(SocketInfo $socket): bool
    {
        $end = strpos($socket->read_buffer, "\r\n\r\n");
        if (($end === false && strlen($socket->read_buffer) > 16384) || ($end !== false && $end + 4 > 16384)) {
            throw new WebsocketException('WebSocket 握手请求头过大', 1009);
        }
        if ($end === false) {
            return false;
        }
        $request = new HandshakeRequest(substr($socket->read_buffer, 0, $end));
        $socket->read_buffer = substr($socket->read_buffer, $end + 4);
        $socket->path = $request->path();
        $socket->origin = $request->header('origin', '');
        $key = base64_decode($request->header('sec-websocket-key', ''), true);
        $allowed = $request->header('host', '') !== ''
            && strtolower($request->header('upgrade', '')) === 'websocket'
            && in_array('upgrade', array_map('trim', explode(',', strtolower($request->header('connection', '')))), true)
            && $request->header('sec-websocket-version') === '13'
            && $request->header('transfer-encoding') === null
            && $request->header('content-length', '0') === '0'
            && $key !== false && strlen($key) === 16
            && $socket->path === $this->config->path
            && ($this->config->allowed_origins === [] || in_array($socket->origin, $this->config->allowed_origins, true));
        if ($allowed) {
            $event = ['server' => $this, 'socket' => $socket, 'request' => $request, 'allowed' => true];
            EventManager::trigger('websocket.handshake', $event);
            $allowed = $event['allowed'] === true;
        }
        if (!$allowed) {
            $this->queue($socket, "HTTP/1.1 403 Forbidden\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
            $socket->closing = true;
            $socket->close_deadline = microtime(true) + 3;
            return false;
        }
        $accept = base64_encode(sha1($request->header('sec-websocket-key') . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        $this->queue($socket, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: $accept\r\n\r\n");
        $socket->handshake = true;
        $this->notify('connect', $socket);
        return true;
    }

    private function queue(SocketInfo $socket, string $data): void
    {
        if (strlen($socket->write_buffer) + strlen($data) > max(16384, $this->config->max_package_size + 14) * 2 ||
            $this->outgoingBytes + strlen($data) > self::MAX_BUFFERED_BYTES) {
            throw new RuntimeException('WebSocket 发送缓冲区已满');
        }
        $socket->write_buffer .= $data;
        $this->outgoingBytes += strlen($data);
    }

    private function flush(SocketInfo $socket): void
    {
        $written = fwrite($socket->resource, $socket->write_buffer);
        if ($written === false) {
            throw new RuntimeException('WebSocket 写入失败');
        }
        $socket->write_buffer = substr($socket->write_buffer, $written);
        $this->outgoingBytes -= $written;
        if ($socket->closing && $socket->write_buffer === '') {
            $this->disconnect($socket);
        }
    }

    private function disconnect(SocketInfo $socket): void
    {
        $key = (int)$socket->resource;
        if (!isset($this->clients[$key])) {
            return;
        }
        unset($this->clients[$key]);
        $this->outgoingBytes -= strlen($socket->write_buffer);
        try {
            if ($socket->handshake) {
                $this->notify('close', $socket);
            }
        } finally {
            fclose($socket->resource);
        }
    }

    private function notify(string $name, SocketInfo $socket, ?string $message = null): void
    {
        try {
            if ($this->handler !== null) {
                match ($name) {
                    'connect' => $this->handler->onConnect($this, $socket),
                    'message' => $this->handler->onMsg($this, $message, $socket),
                    'close' => $this->handler->onClose($this, $socket),
                };
            }
            $event = ['server' => $this, 'socket' => $socket, 'message' => $message];
            EventManager::trigger('websocket.' . $name, $event);
        } catch (Throwable $exception) {
            $this->clientError($socket, $exception);
        }
    }

    private function clientError(SocketInfo $socket, Throwable $exception): void
    {
        $this->lastError = $exception->getMessage();
        Logger::error('WebSocket 客户端异常', ['id' => $socket->id, 'error' => $this->lastError]);
        $this->disconnect($socket);
    }

    private function tick(): void
    {
        $current = WebsocketConfig::read();
        if (!$current->enabled || $current->fingerprint() !== $this->config->fingerprint()) {
            $this->running = false;
            return;
        }
        foreach (RuntimeStore::drain() as $command) {
            if ($command['pid'] !== getmypid() || $command['started_at'] !== $this->startedAt) {
                Logger::warning('WebSocket 丢弃旧服务进程的待处理指令');
                continue;
            }
            $payload = base64_decode($command['payload'], true);
            try {
                if ($command['action'] === 'broadcast') {
                    $this->pushAll($payload, $command['opcode']);
                } else {
                    $this->pushWithId($command['id'], $payload, $command['opcode']);
                }
            } catch (RuntimeException $exception) {
                Logger::warning('WebSocket 指令执行失败', ['error' => $exception->getMessage()]);
            }
        }
        foreach ($this->clients as $socket) {
            $timeout = $socket->handshake ? $this->config->idle_timeout : 10;
            if (time() - $socket->last_seen >= $timeout ||
                ($socket->closing && microtime(true) >= $socket->close_deadline)) {
                $this->disconnect($socket);
            }
        }
        $this->snapshot();
    }

    private function snapshot(): void
    {
        $clients = array_filter($this->clients, static fn (SocketInfo $socket): bool => $socket->handshake && !$socket->closing);
        RuntimeStore::write('status.json', [
            'pid' => getmypid(),
            'started_at' => $this->startedAt,
            'heartbeat' => time(),
            'ready' => $this->ready,
            'listen' => $this->config->ip . ':' . $this->config->port . $this->config->path,
            'fingerprint' => $this->config->fingerprint(),
            'clients' => array_values(array_map(static fn (SocketInfo $socket): array => $socket->toArray(), $clients)),
            'last_error' => $this->lastError,
        ]);
    }

    public function push(mixed $stream, string $message, int $opcode = self::OPCODE_TEXT_FRAME): void
    {
        $this->validateMessage($message, $opcode);
        $socket = is_resource($stream) ? ($this->clients[(int)$stream] ?? null) : null;
        if ($socket === null || !$socket->handshake || $socket->closing) {
            throw new RuntimeException('WebSocket 客户端已离线');
        }
        $this->queue($socket, Frame::encode($message, $opcode, false));
    }

    public function pushWithId(string $id, string $message, int $opcode = self::OPCODE_TEXT_FRAME): void
    {
        foreach ($this->clients as $socket) {
            if ($socket->id === $id) {
                $this->push($socket->resource, $message, $opcode);
                return;
            }
        }
        throw new RuntimeException('WebSocket 客户端已离线');
    }

    public function pushAll(string $message, int $opcode = self::OPCODE_TEXT_FRAME): void
    {
        $this->pushAllWithoutSelf($message, null, $opcode);
    }

    public function pushAllWithoutSelf(string $message, mixed $self, int $opcode = self::OPCODE_TEXT_FRAME): void
    {
        $this->validateMessage($message, $opcode);
        foreach ($this->clients as $socket) {
            if ($socket->handshake && !$socket->closing && $socket->resource !== $self) {
                try {
                    $this->push($socket->resource, $message, $opcode);
                } catch (RuntimeException $exception) {
                    $this->clientError($socket, $exception);
                }
            }
        }
    }

    private function validateMessage(string $message, int $opcode): void
    {
        if (!in_array($opcode, [1, 2], true) || strlen($message) > $this->config->max_package_size ||
            ($opcode === 1 && preg_match('//u', $message) !== 1)) {
            throw new WebsocketException('无效的消息类型、文本或消息过大');
        }
    }
}
