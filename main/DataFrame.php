<?php

declare(strict_types=1);

namespace nova\plugin\websocket\main;

final class DataFrame
{
    public function __construct(
        public int $opcode,
        public string $payload,
        public int $fin = 1,
        public int $status = 0
    ) {
    }
}
