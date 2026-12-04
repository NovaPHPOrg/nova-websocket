<?php

declare(strict_types=1);

namespace nova\plugin\websocket\main;

use nova\plugin\websocket\WebsocketException;
use nova\plugin\websocket\protocol\Frame;
use nova\plugin\websocket\protocol\MessageBuffer;
use Throwable;

final class Client
{
    public const OPCODE_TEXT_FRAME = 1;
    public const OPCODE_BINARY_FRAME = 2;
    public const OPCODE_CLOSE = 8;
    public const OPCODE_PING = 9;
    public const OPCODE_PONG = 10;

    /** @var resource|null */
    private $stream = null;
    private string $buffer = '';
    private MessageBuffer $messages;
    private bool $closeSent = false;

    public function __construct(string $uri, private float $timeout = 5, private int $maxMessageSize = 1048576, array $headers = [])
    {
        $parts = parse_url($uri);
        if ($parts === false || !in_array($parts['scheme'] ?? '', ['ws', 'wss'], true) ||
            empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) ||
            preg_match('/[\x00-\x20\x7f]/', $uri) || $timeout <= 0 || $maxMessageSize < 125) {
            throw new WebsocketException('无效的 WebSocket URI、超时或消息限制');
        }
        $secure = $parts['scheme'] === 'wss';
        $this->messages = new MessageBuffer($maxMessageSize);
        $host = $parts['host'];
        $port = $parts['port'] ?? ($secure ? 443 : 80);
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $stream = stream_socket_client(
            ($secure ? 'tls' : 'tcp') . "://$host:$port",
            $errno,
            $error,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($stream === false) {
            throw new WebsocketException("连接失败 ($errno): $error");
        }
        $this->stream = $stream;
        stream_set_timeout($stream, (int)$timeout, (int)(($timeout - (int)$timeout) * 1000000));
        try {
            $key = base64_encode(random_bytes(16));
            $request = "GET $path HTTP/1.1\r\nHost: $host:$port\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                . "Sec-WebSocket-Version: 13\r\nSec-WebSocket-Key: $key\r\n";
            foreach ($headers as $name => $value) {
                if (!is_string($name) || !is_string($value) || !preg_match('/^[A-Za-z0-9-]+$/D', $name) ||
                    preg_match('/[\r\n]/', $value) ||
                    in_array(strtolower($name), ['host', 'upgrade', 'connection', 'sec-websocket-key', 'sec-websocket-version'], true)) {
                    throw new WebsocketException('无效或保留的 WebSocket 请求头');
                }
                $request .= "$name: $value\r\n";
            }
            $this->write($request . "\r\n");
            $deadline = microtime(true) + $timeout;
            while (($end = strpos($this->buffer, "\r\n\r\n")) === false) {
                if (strlen($this->buffer) > 16384 || microtime(true) >= $deadline) {
                    throw new WebsocketException('握手超时或响应头过大');
                }
                $this->buffer .= $this->readChunk($deadline);
            }
            $response = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + 4);
            $expected = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            if (!preg_match('~^HTTP/1\.[01] 101(?: |$)~', $response) ||
                !preg_match('/^Sec-WebSocket-Accept:\s*(\S+)\s*$/mi', $response, $accept) ||
                !hash_equals($expected, $accept[1]) ||
                !preg_match('/^Upgrade:\s*websocket\s*$/mi', $response) ||
                !preg_match('/^Connection:.*\bupgrade\b/mi', $response)) {
                throw new WebsocketException('WebSocket 握手校验失败');
            }
        } catch (Throwable $exception) {
            $this->abnormalClose();
            throw $exception;
        }
    }

    private function readChunk(float $deadline): string
    {
        if (!is_resource($this->stream)) {
            throw new WebsocketException('WebSocket 连接已关闭');
        }
        $this->setDeadline($deadline);
        $chunk = fread($this->stream, 8192);
        if ($chunk === false || $chunk === '') {
            $meta = stream_get_meta_data($this->stream);
            throw new WebsocketException($meta['timed_out'] ? 'WebSocket 读取超时' : 'WebSocket 连接已断开');
        }
        return $chunk;
    }

    private function setDeadline(float $deadline): void
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new WebsocketException('WebSocket 操作超时');
        }
        stream_set_timeout($this->stream, (int)$remaining, max(1, (int)(($remaining - (int)$remaining) * 1000000)));
    }

    private function write(string $data): void
    {
        if (!is_resource($this->stream)) {
            throw new WebsocketException('WebSocket 连接已关闭');
        }
        $deadline = microtime(true) + $this->timeout;
        for ($offset = 0, $length = strlen($data); $offset < $length; $offset += $written) {
            $this->setDeadline($deadline);
            $written = fwrite($this->stream, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new WebsocketException('WebSocket 写入失败');
            }
        }
    }

    private function sendFrame(int $opcode, string $payload): void
    {
        $length = strlen($payload);
        if ($length > $this->maxMessageSize || ($opcode >= 8 && $length > 125)) {
            throw new WebsocketException('WebSocket 消息过大');
        }
        if ($opcode === self::OPCODE_CLOSE) {
            Frame::validateClose($payload);
            $this->closeSent = true;
        }
        $this->write(Frame::encode($payload, $opcode, true));
    }

    public function push(string $data, int $opCode = self::OPCODE_TEXT_FRAME): void
    {
        if (!in_array($opCode, [1, 2], true) || ($opCode === 1 && preg_match('//u', $data) !== 1)) {
            throw new WebsocketException('无效的 WebSocket 文本或消息类型');
        }
        $this->sendFrame($opCode, $data);
    }

    public function ping(string $payload = ''): void
    {
        $this->sendFrame(self::OPCODE_PING, $payload);
    }

    public function pong(string $payload = ''): void
    {
        $this->sendFrame(self::OPCODE_PONG, $payload);
    }

    public function recv(): DataFrame
    {
        $deadline = microtime(true) + $this->timeout;
        try {
            do {
                $frame = Frame::decode($this->buffer, false, $this->maxMessageSize);
                if ($frame === null) {
                    $this->buffer .= $this->readChunk($deadline);
                    continue;
                }
                $message = $this->messages->accept($frame);
                if ($message === null) {
                    continue;
                }
                if ($message->opcode === self::OPCODE_PING) {
                    $this->pong($message->payload);
                } elseif ($message->opcode === self::OPCODE_CLOSE) {
                    if (!$this->closeSent) {
                        $this->sendFrame(self::OPCODE_CLOSE, $message->payload);
                    }
                    $this->abnormalClose();
                    $message->status = $message->payload === '' ? 1005 : unpack('ncode', substr($message->payload, 0, 2))['code'];
                    $message->payload = substr($message->payload, 2);
                }
                return $message;
            } while (true);
        } catch (Throwable $exception) {
            $this->abnormalClose();
            throw $exception;
        }
    }

    public function close(): bool
    {
        if (!is_resource($this->stream)) {
            return true;
        }
        try {
            $this->sendFrame(self::OPCODE_CLOSE, pack('n', 1000));
            do {
                $frame = $this->recv();
            } while (in_array($frame->opcode, [self::OPCODE_PING, self::OPCODE_PONG], true));
            return $frame->opcode === self::OPCODE_CLOSE;
        } finally {
            $this->abnormalClose();
        }
    }

    public function abnormalClose(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
            $this->stream = null;
        }
    }

    public function __destruct()
    {
        $this->abnormalClose();
    }
}
