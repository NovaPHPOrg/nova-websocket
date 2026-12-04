<?php

declare(strict_types=1);

namespace nova\plugin\websocket\protocol;

use nova\plugin\websocket\main\DataFrame;
use nova\plugin\websocket\WebsocketException;

final class MessageBuffer
{
    private ?int $opcode = null;
    private string $payload = '';

    public function __construct(private int $limit)
    {
    }

    public function accept(DataFrame $frame): ?DataFrame
    {
        if ($frame->opcode >= 8) {
            return $frame;
        }
        if (($frame->opcode === 0) !== ($this->opcode !== null)) {
            throw new WebsocketException('无效的 WebSocket 分片顺序', 1002);
        }
        if (strlen($this->payload) + strlen($frame->payload) > $this->limit) {
            throw new WebsocketException('WebSocket 消息过大', 1009);
        }
        $this->opcode ??= $frame->opcode;
        $this->payload .= $frame->payload;
        if (!$frame->fin) {
            return null;
        }
        $message = new DataFrame($this->opcode, $this->payload);
        $this->opcode = null;
        $this->payload = '';
        if ($message->opcode === 1 && preg_match('//u', $message->payload) !== 1) {
            throw new WebsocketException('无效的 UTF-8 WebSocket 文本', 1007);
        }
        return $message;
    }

    public function size(): int
    {
        return strlen($this->payload);
    }
}
