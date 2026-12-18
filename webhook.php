<?php

declare(strict_types=1);

@ini_set('display_errors', '0');

$vendorAutoload = __DIR__ . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
} else {
    require_once __DIR__ . '/src/Config.php';
    require_once __DIR__ . '/src/Response.php';
    require_once __DIR__ . '/src/Client.php';
    require_once __DIR__ . '/src/TextlinkClient.php';
    require_once __DIR__ . '/src/Renderer.php';
    require_once __DIR__ . '/src/Router.php';
}

use Seopul\PhpSdk\Config;
use Seopul\PhpSdk\Response;
use Seopul\PhpSdk\Router;

try {
    $configPath = getenv('SEOPUL_CONFIG_PATH');
    if ($configPath === false || trim($configPath) === '') {
        $configPath = __DIR__ . '/config.php';
    }

    $data = [];
    if (is_file($configPath) && is_readable($configPath)) {

        $loaded = require $configPath;
        if (is_array($loaded)) {
            $data = $loaded;
        } else {
            foreach ([
                'DOMAIN_KEY' => 'SEOPUL_DOMAIN_KEY',
                'PREFIX_PATH' => 'SEOPUL_PREFIX_PATH',
                'API_BASE_URL' => 'SEOPUL_API_BASE_URL',
                'CACHE_TTL' => 'SEOPUL_CACHE_TTL',
                'TEXTLINK_BASE_URL' => 'SEOPUL_TEXTLINK_BASE_URL',
                'TEXTLINK_CACHE_TTL' => 'SEOPUL_TEXTLINK_CACHE_TTL',
                'TEXTLINK_CONNECT_TIMEOUT' => 'SEOPUL_TEXTLINK_CONNECT_TIMEOUT',
                'TEXTLINK_TIMEOUT' => 'SEOPUL_TEXTLINK_TIMEOUT',
                'WEBHOOK_TOKEN' => 'SEOPUL_WEBHOOK_TOKEN',
            ] as $key => $constName) {
                if (defined($constName)) {
                    $data[$key] = constant($constName);
                }
            }
        }
    }

    $hasPrefix = false;
    foreach (['PREFIX_PATH', 'prefix_path', 'prefixPath'] as $prefixKey) {
        if (isset($data[$prefixKey]) && is_string($data[$prefixKey]) && trim($data[$prefixKey]) !== '') {
            $hasPrefix = true;
            break;
        }
    }
    if (!$hasPrefix) {
        $envPrefix = getenv('SEOPUL_PREFIX_PATH');
        if ($envPrefix === false || trim($envPrefix) === '') {
            $data['PREFIX_PATH'] = '/gposts';
        }
    }

    $config = Config::fromArray($data);
    (new Router($config))->handleWebhook($_SERVER)->send();
} catch (\Throwable $e) {

    (new Response(500, '{"ok":false,"success":false,"error":"Internal Server Error"}', [
        'Content-Type' => 'application/json; charset=utf-8',
        'Cache-Control' => 'no-store',
    ]))->send();
}
