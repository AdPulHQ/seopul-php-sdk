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

    $config = is_file($configPath)
        ? Config::fromFile($configPath)
        : Config::fromArray([]);

    $router = new Router($config);
    $response = $router->handle($_SERVER, $_GET);

    if ($response instanceof Response) {
        $response->send();
        exit;
    }

    (new Response(404, '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>', [
        'Content-Type' => 'text/html; charset=utf-8',
    ]))->send();
} catch (\Throwable $e) {

    (new Response(503, '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Service Unavailable</title></head><body><h1>503 - Service Temporarily Unavailable</h1></body></html>', [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-store',
    ]))->send();
}
