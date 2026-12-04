<?php

declare(strict_types=1);

namespace nova\plugin\websocket\protocol;

use nova\plugin\websocket\main\DataFrame;
use nova\plugin\websocket\WebsocketException;

final class Frame
{
    public static function encode(string $payload, int $opcode, bool $masked, bool $fin = true): string
    {
        if (!in_array($opcode, [0, 1, 2, 8, 9, 10], true) ||
            ($opcode >= 8 && (!$fin || strlen($payload) > 125))) {
            throw new WebsocketException('无效的 WebSocket 帧', 1002);
        }
        $length = strlen($payload);
        $maskBit = $masked ? 128 : 0;
        $header = chr(($fin ? 128 : 0) | $opcode) . match (true) {
            $length < 126 => chr($maskBit | $length),
            $length <= 65535 => chr($maskBit | 126) . pack('n', $length),
            default => chr($maskBit | 127) . pack('NN', 0, $length),
        };
        if (!$masked) {
            return $header . $payload;
        }
        $mask = random_bytes(4);
        return $header . $mask . ($payload ^ substr(str_repeat($mask, (int)ceil($length / 4)), 0, $length));
    }

    public static function decode(string &$buffer, bool $expectMasked, int $limit): ?DataFrame
    {
        if (strlen($buffer) < 2) {
            return null;
        }
        $first = ord($buffer[0]);
        $second = ord($buffer[1]);
        $opcode = $first & 15;
        $fin = ($first & 128) !== 0;
        $masked = ($second & 128) !== 0;
        $marker = $second & 127;
        if (($first & 112) !== 0 || $masked !== $expectMasked ||
            !in_array($opcode, [0, 1, 2, 8, 9, 10], true) ||
            ($opcode >= 8 && (!$fin || $marker > 125))) {
            throw new WebsocketException('无效的 WebSocket 帧头', 1002);
        }
        $offset = 2;
        $length = $marker;
        if ($marker === 126) {
            if (strlen($buffer) < 4) {
                return null;
            }
            $length = unpack('nlength', substr($buffer, 2, 2))['length'];
            $offset = 4;
            if ($length < 126) {
                throw new WebsocketException('非最短的 WebSocket 长度编码', 1002);
            }
        } elseif ($marker === 127) {
            if (strlen($buffer) < 10) {
                return null;
            }
            $size = unpack('Nhigh/Nlow', substr($buffer, 2, 8));
            if ($size['high'] !== 0) {
                throw new WebsocketException('WebSocket 消息过大', 1009);
            }
            $length = $size['low'];
            $offset = 10;
            if ($length <= 65535) {
                throw new WebsocketException('非最短的 WebSocket 长度编码', 1002);
            }
        }
        if ($length > $limit) {
            throw new WebsocketException('WebSocket 消息过大', 1009);
        }
        $headerLength = $offset + ($masked ? 4 : 0);
        if (strlen($buffer) < $headerLength + $length) {
            return null;
        }
        $payload = substr($buffer, $headerLength, $length);
        if ($masked) {
            $mask = substr($buffer, $offset, 4);
            $payload ^= substr(str_repeat($mask, (int)ceil($length / 4)), 0, $length);
        }
        $buffer = substr($buffer, $headerLength + $length);
        if ($opcode === 8) {
            self::validateClose($payload);
        }
        return new DataFrame($opcode, $payload, (int)$fin);
    }

    public static function validateClose(string $payload): void
    {
        if ($payload === '') {
            return;
        }
        if (strlen($payload) < 2) {
            throw new WebsocketException('无效的 WebSocket 关闭帧', 1002);
        }
        $code = unpack('ncode', substr($payload, 0, 2))['code'];
        if (!(($code >= 1000 && $code <= 1014 && !in_array($code, [1004, 1005, 1006], true)) ||
            ($code >= 3000 && $code <= 4999))) {
            throw new WebsocketException('无效的 WebSocket 关闭状态码', 1002);
        }
        if (preg_match('//u', substr($payload, 2)) !== 1) {
            throw new WebsocketException('无效的 UTF-8 关闭原因', 1007);
        }
    }
}
