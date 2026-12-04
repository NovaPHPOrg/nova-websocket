<?php

declare(strict_types=1);

return [
    'require' => ['login', 'tpl', 'corn'],
    'config' => [
        'framework_start' => ['nova\\plugin\\websocket\\WebsocketPluginManager'],
        'websocket' => [],
    ],
];
