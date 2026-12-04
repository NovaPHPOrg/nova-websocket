<?php

declare(strict_types=1);

namespace nova\plugin\websocket;

use InvalidArgumentException;
use nova\framework\core\ConfigObject;
use nova\framework\core\Context;
use ReflectionClass;

final class WebsocketConfig extends ConfigObject
{
    public bool $enabled = false;
    public bool $auto_restart = true;
    public string $ip = '127.0.0.1';
    public int $port = 4405;
    public string $path = '/';
    public array $allowed_origins = [];
    public int $max_connections = 128;
    public int $max_package_size = 1048576;
    public int $idle_timeout = 300;
    public string $php_binary = PHP_BINDIR . '/php';
    public string $event_handler = '';

    public static function read(): self
    {
        Context::instance()->config()->reloadFromDisk();
        return new self();
    }

    public function validate(): void
    {
        self::validateValues(get_object_vars($this));
    }

    private static function validateValues(array $data): void
    {
        if (filter_var($data['ip'], FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('监听地址必须是有效 IP 地址');
        }
        foreach ([
            'port' => [1, 65535],
            'max_connections' => [1, 512],
            'max_package_size' => [125, 16777216],
            'idle_timeout' => [10, 86400],
        ] as $key => [$min, $max]) {
            if ($data[$key] < $min || $data[$key] > $max) {
                throw new InvalidArgumentException("$key 必须在 $min 至 $max 之间");
            }
        }
        if (!preg_match('~^/[^\\s?#]*$~D', $data['path'])) {
            throw new InvalidArgumentException('连接路径必须以 / 开头，且不能包含空白、查询串或 fragment');
        }
        foreach ($data['allowed_origins'] as $origin) {
            if (!is_string($origin) || !preg_match('~^https?://[^/\\s?#]+$~D', $origin)) {
                throw new InvalidArgumentException('Origin 必须是完整的 http(s)://域名[:端口]，每行一个');
            }
        }
        if (!str_starts_with($data['php_binary'], '/') || !is_file($data['php_binary']) || !is_executable($data['php_binary'])) {
            throw new InvalidArgumentException('PHP CLI 路径必须是可执行文件的绝对路径');
        }
        if ($data['event_handler'] !== '' && !is_subclass_of($data['event_handler'], WSEvent::class)) {
            throw new InvalidArgumentException('事件处理器必须实现 ' . WSEvent::class);
        }
        if ($data['event_handler'] !== '') {
            $handler = new ReflectionClass($data['event_handler']);
            if (!$handler->isInstantiable() || ($handler->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
                throw new InvalidArgumentException('事件处理器必须可以无参实例化');
            }
        }
    }

    public function saveInput(array $input): void
    {
        $data = get_object_vars($this);
        foreach ($data as $key => $default) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            if (is_bool($default)) {
                $value = is_scalar($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
                if ($value === null) {
                    throw new InvalidArgumentException("$key 必须是布尔值");
                }
            } elseif (is_int($default)) {
                $value = is_scalar($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
                if ($value === false) {
                    throw new InvalidArgumentException("$key 必须是整数");
                }
            } elseif (is_array($default)) {
                if (!is_string($value) && !is_array($value)) {
                    throw new InvalidArgumentException("$key 格式错误");
                }
                $value = is_string($value) ? preg_split('/\\R/', trim($value), -1, PREG_SPLIT_NO_EMPTY) : $value;
                foreach ($value as &$origin) {
                    if (!is_string($origin)) {
                        throw new InvalidArgumentException('Origin 必须是字符串');
                    }
                    $origin = trim($origin);
                }
                unset($origin);
                $value = array_values(array_unique($value));
            } else {
                if (!is_string($value)) {
                    throw new InvalidArgumentException("$key 必须是字符串");
                }
                $value = trim($value);
            }
            $data[$key] = $value;
        }
        self::validateValues($data);
        Context::instance()->config()->set('websocket', $data);
    }

    public function fingerprint(): string
    {
        $data = get_object_vars($this);
        unset($data['enabled'], $data['auto_restart']);
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }
}
