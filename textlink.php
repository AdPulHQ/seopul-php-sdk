<?php

declare(strict_types=1);

$vendorAutoload = __DIR__ . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
} else {
    require_once __DIR__ . '/src/Config.php';
    require_once __DIR__ . '/src/TextlinkClient.php';
}

use Seopul\PhpSdk\Config;
use Seopul\PhpSdk\TextlinkClient;

if (!function_exists('seopul_textlink')) {

    function seopul_textlink(string $position, ?array $config = null): string
    {
        try {
            $baseData = [];
            $configPath = getenv('SEOPUL_CONFIG_PATH');
            if ($configPath === false || trim($configPath) === '') {
                $configPath = __DIR__ . '/config.php';
            }

            if (is_file($configPath) && is_readable($configPath)) {

                $loaded = require $configPath;
                if (is_array($loaded)) {
                    $baseData = $loaded;
                }
            }

            $merged = $config !== null ? array_merge($baseData, $config) : $baseData;

            $hasPrefix = false;
            foreach (['PREFIX_PATH', 'prefix_path', 'prefixPath'] as $prefixKey) {
                if (isset($merged[$prefixKey]) && is_string($merged[$prefixKey]) && trim($merged[$prefixKey]) !== '') {
                    $hasPrefix = true;
                    break;
                }
            }
            if (!$hasPrefix) {
                $envPrefix = getenv('SEOPUL_PREFIX_PATH');
                if ($envPrefix === false || trim($envPrefix) === '') {
                    $merged['PREFIX_PATH'] = '/gposts';
                }
            }

            $resolvedConfig = Config::fromArray($merged);
            $client = new TextlinkClient($resolvedConfig);

            return $client->render($position);
        } catch (\Throwable $e) {
            return '';
        }
    }
}
