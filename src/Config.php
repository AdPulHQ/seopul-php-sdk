<?php

declare(strict_types=1);

namespace Seopul\PhpSdk;

use InvalidArgumentException;

final class Config
{
    public const VERSION = '0.3.0';
    public const PLATFORM = 'php';
    public const DEFAULT_API_BASE_URL = 'https://api.seopul.com';
    public const DEFAULT_CACHE_TTL = 300;
    public const DEFAULT_TEXTLINK_CACHE_TTL = 900;
    public const DEFAULT_TEXTLINK_CONNECT_TIMEOUT = 1.5;
    public const DEFAULT_TEXTLINK_TIMEOUT = 3.0;

    private string $domainKey;
    private string $prefixPath;
    private string $apiBaseUrl;
    private int $cacheTtl;
    private string $cacheDir;
    private string $textlinkBaseUrl;
    private int $textlinkCacheTtl;
    private float $textlinkConnectTimeout;
    private float $textlinkTimeout;
    private string $webhookToken = '';

    private $onWebhook = null;

    public function __construct(
        string $domainKey,
        string $prefixPath,
        string $apiBaseUrl = self::DEFAULT_API_BASE_URL,
        int $cacheTtl = self::DEFAULT_CACHE_TTL,
        ?string $cacheDir = null,
        ?string $textlinkBaseUrl = null,
        int $textlinkCacheTtl = self::DEFAULT_TEXTLINK_CACHE_TTL,
        float $textlinkConnectTimeout = self::DEFAULT_TEXTLINK_CONNECT_TIMEOUT,
        float $textlinkTimeout = self::DEFAULT_TEXTLINK_TIMEOUT,
        string $webhookToken = '',
        ?callable $onWebhook = null
    ) {
        $domainKey = trim($domainKey);
        if ($domainKey === '') {
            throw new InvalidArgumentException('SEOPul DOMAIN_KEY must not be empty.');
        }

        $this->domainKey = $domainKey;
        $this->prefixPath = self::normalizePrefixPath($prefixPath);
        $this->apiBaseUrl = self::normalizeApiBaseUrl($apiBaseUrl);
        $this->cacheTtl = max(0, $cacheTtl);
        $this->cacheDir = ($cacheDir !== null && trim($cacheDir) !== '')
            ? rtrim($cacheDir, '/\\')
            : rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'seopul-cache';
        $this->textlinkBaseUrl = ($textlinkBaseUrl !== null && trim($textlinkBaseUrl) !== '')
            ? self::normalizeApiBaseUrl($textlinkBaseUrl)
            : $this->apiBaseUrl;
        $this->textlinkCacheTtl = max(0, $textlinkCacheTtl);
        $this->textlinkConnectTimeout = $textlinkConnectTimeout > 0.0
            ? $textlinkConnectTimeout
            : self::DEFAULT_TEXTLINK_CONNECT_TIMEOUT;
        $this->textlinkTimeout = $textlinkTimeout > 0.0
            ? $textlinkTimeout
            : self::DEFAULT_TEXTLINK_TIMEOUT;
        $this->webhookToken = trim($webhookToken);
        $this->onWebhook = $onWebhook;
    }

    public static function normalizePrefixPath(string $prefixPath): string
    {
        $trimmed = trim($prefixPath);
        if ($trimmed === '' || $trimmed === '/') {
            throw new InvalidArgumentException('SEOPul PREFIX_PATH must not be empty or "/".');
        }

        if (preg_match('/[\x00-\x20\x7F?#\\\\]/', $trimmed) === 1) {
            throw new InvalidArgumentException('SEOPul PREFIX_PATH contains invalid characters.');
        }

        $collapsed = preg_replace('#/+#', '/', $trimmed);
        $stripped = trim((string) $collapsed, '/');

        if ($stripped === '') {
            throw new InvalidArgumentException('SEOPul PREFIX_PATH must not be empty or "/".');
        }

        $segments = explode('/', $stripped);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('SEOPul PREFIX_PATH must not contain dot segments.');
            }
        }

        return '/' . implode('/', $segments);
    }

    public static function normalizeApiBaseUrl(string $apiBaseUrl): string
    {
        $trimmed = rtrim(trim($apiBaseUrl), '/');
        if ($trimmed === '') {
            return self::DEFAULT_API_BASE_URL;
        }

        if (!preg_match('#^https?://#i', $trimmed)) {
            throw new InvalidArgumentException('SEOPul API_BASE_URL must start with http:// or https://.');
        }

        return $trimmed;
    }

    public static function fromArray(array $data): self
    {
        $domainKey = self::pickString($data, ['DOMAIN_KEY', 'domain_key', 'domainKey'], 'SEOPUL_DOMAIN_KEY', '');
        $prefixPath = self::pickString($data, ['PREFIX_PATH', 'prefix_path', 'prefixPath'], 'SEOPUL_PREFIX_PATH', '');
        $apiBaseUrl = self::pickString(
            $data,
            ['API_BASE_URL', 'api_base_url', 'apiBaseUrl'],
            'SEOPUL_API_BASE_URL',
            self::DEFAULT_API_BASE_URL
        );

        $cacheTtl = self::pickInt(
            $data,
            ['CACHE_TTL', 'cache_ttl', 'cacheTtl'],
            'SEOPUL_CACHE_TTL',
            self::DEFAULT_CACHE_TTL
        );

        $cacheDir = null;
        foreach (['CACHE_DIR', 'cache_dir', 'cacheDir'] as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && trim($data[$key]) !== '') {
                $cacheDir = $data[$key];
                break;
            }
        }

        $textlinkBaseUrlRaw = self::pickString(
            $data,
            ['TEXTLINK_BASE_URL', 'textlink_base_url', 'textlinkBaseUrl'],
            'SEOPUL_TEXTLINK_BASE_URL',
            ''
        );
        $textlinkBaseUrl = $textlinkBaseUrlRaw !== '' ? $textlinkBaseUrlRaw : null;

        $textlinkCacheTtl = self::pickInt(
            $data,
            ['TEXTLINK_CACHE_TTL', 'textlink_cache_ttl', 'textlinkCacheTtl'],
            'SEOPUL_TEXTLINK_CACHE_TTL',
            self::DEFAULT_TEXTLINK_CACHE_TTL
        );

        $textlinkConnectTimeout = self::pickFloat(
            $data,
            ['TEXTLINK_CONNECT_TIMEOUT', 'textlink_connect_timeout', 'textlinkConnectTimeout'],
            'SEOPUL_TEXTLINK_CONNECT_TIMEOUT',
            self::DEFAULT_TEXTLINK_CONNECT_TIMEOUT
        );

        $textlinkTimeout = self::pickFloat(
            $data,
            ['TEXTLINK_TIMEOUT', 'textlink_timeout', 'textlinkTimeout'],
            'SEOPUL_TEXTLINK_TIMEOUT',
            self::DEFAULT_TEXTLINK_TIMEOUT
        );

        $webhookToken = self::pickString(
            $data,
            ['WEBHOOK_TOKEN', 'webhook_token', 'webhookToken'],
            'SEOPUL_WEBHOOK_TOKEN',
            ''
        );

        $onWebhook = null;
        foreach (['ON_WEBHOOK', 'on_webhook', 'onWebhook'] as $key) {
            if (array_key_exists($key, $data) && is_callable($data[$key])) {
                $onWebhook = $data[$key];
                break;
            }
        }

        return new self(
            $domainKey,
            $prefixPath,
            $apiBaseUrl,
            $cacheTtl,
            $cacheDir,
            $textlinkBaseUrl,
            $textlinkCacheTtl,
            $textlinkConnectTimeout,
            $textlinkTimeout,
            $webhookToken,
            $onWebhook
        );
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException('SEOPul configuration file is not readable.');
        }

        $loaded = require $path;

        if (is_array($loaded)) {
            return self::fromArray($loaded);
        }

        $fallback = [];
        if (defined('SEOPUL_DOMAIN_KEY')) {
            $fallback['DOMAIN_KEY'] = (string) constant('SEOPUL_DOMAIN_KEY');
        }
        if (defined('SEOPUL_PREFIX_PATH')) {
            $fallback['PREFIX_PATH'] = (string) constant('SEOPUL_PREFIX_PATH');
        }
        if (defined('SEOPUL_API_BASE_URL')) {
            $fallback['API_BASE_URL'] = (string) constant('SEOPUL_API_BASE_URL');
        }
        if (defined('SEOPUL_CACHE_TTL')) {
            $fallback['CACHE_TTL'] = (int) constant('SEOPUL_CACHE_TTL');
        }
        if (defined('SEOPUL_TEXTLINK_BASE_URL')) {
            $fallback['TEXTLINK_BASE_URL'] = (string) constant('SEOPUL_TEXTLINK_BASE_URL');
        }
        if (defined('SEOPUL_TEXTLINK_CACHE_TTL')) {
            $fallback['TEXTLINK_CACHE_TTL'] = (int) constant('SEOPUL_TEXTLINK_CACHE_TTL');
        }
        if (defined('SEOPUL_TEXTLINK_CONNECT_TIMEOUT')) {
            $fallback['TEXTLINK_CONNECT_TIMEOUT'] = (float) constant('SEOPUL_TEXTLINK_CONNECT_TIMEOUT');
        }
        if (defined('SEOPUL_TEXTLINK_TIMEOUT')) {
            $fallback['TEXTLINK_TIMEOUT'] = (float) constant('SEOPUL_TEXTLINK_TIMEOUT');
        }
        if (defined('SEOPUL_WEBHOOK_TOKEN')) {
            $fallback['WEBHOOK_TOKEN'] = (string) constant('SEOPUL_WEBHOOK_TOKEN');
        }

        return self::fromArray($fallback);
    }

    public function getDomainKey(): string
    {
        return $this->domainKey;
    }

    public function getPrefixPath(): string
    {
        return $this->prefixPath;
    }

    public function getApiBaseUrl(): string
    {
        return $this->apiBaseUrl;
    }

    public function getCacheTtl(): int
    {
        return $this->cacheTtl;
    }

    public function getCacheDir(): string
    {
        return $this->cacheDir;
    }

    public function getTextlinkBaseUrl(): string
    {
        return $this->textlinkBaseUrl;
    }

    public function getTextlinkCacheTtl(): int
    {
        return $this->textlinkCacheTtl;
    }

    public function getTextlinkConnectTimeout(): float
    {
        return $this->textlinkConnectTimeout;
    }

    public function getTextlinkTimeout(): float
    {
        return $this->textlinkTimeout;
    }

    public function getWebhookToken(): string
    {
        return $this->webhookToken;
    }

    public function getOnWebhook(): ?callable
    {
        return $this->onWebhook;
    }

    private static function pickString(array $data, array $keys, string $envKey, string $default): string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null) {
                $val = trim((string) $data[$key]);
                if ($val !== '') {
                    return $val;
                }
            }
        }

        $envVal = getenv($envKey);
        if ($envVal !== false && trim($envVal) !== '') {
            return trim($envVal);
        }

        return $default;
    }

    private static function pickInt(array $data, array $keys, string $envKey, int $default): int
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                return (int) $data[$key];
            }
        }

        $envVal = getenv($envKey);
        if ($envVal !== false && trim($envVal) !== '') {
            return (int) $envVal;
        }

        return $default;
    }

    private static function pickFloat(array $data, array $keys, string $envKey, float $default): float
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                return (float) $data[$key];
            }
        }

        $envVal = getenv($envKey);
        if ($envVal !== false && trim($envVal) !== '') {
            return (float) $envVal;
        }

        return $default;
    }
}
