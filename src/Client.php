<?php

declare(strict_types=1);

namespace Seopul\PhpSdk;

final class Client
{
    public const CONNECT_TIMEOUT = 3;
    public const REQUEST_TIMEOUT = 8;
    private const ENDPOINT_PATH = '/api/v1/public/guest-post/json';

    private Config $config;

    private $transport;

    public function __construct(Config $config, ?callable $transport = null)
    {
        $this->config = $config;
        $this->transport = $transport;
    }

    public static function sanitizeSlug(string $slug): string
    {

        if (strpos($slug, "\0") !== false || strpos($slug, '..') !== false) {
            return '';
        }

        $cleaned = preg_replace('/[\x00-\x1F\x7F]/', '', $slug);
        $cleaned = trim((string) $cleaned);

        if ($cleaned === '' || strpos($cleaned, '/') !== false || strpos($cleaned, '\\') !== false) {
            return '';
        }

        if ($cleaned === '.' || $cleaned === '..') {
            return '';
        }

        return $cleaned;
    }

    public function fetchList(int $page = 1, ?string $orderType = null, ?string $keyword = null): array
    {
        $params = [
            'domain_key' => $this->config->getDomainKey(),
            'page' => (string) max(1, $page),
        ];

        if ($orderType !== null && in_array(strtolower($orderType), ['asc', 'desc'], true)) {
            $params['order_type'] = strtolower($orderType);
        }

        if ($keyword !== null) {
            $cleanKeyword = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $keyword));
            if ($cleanKeyword !== '') {
                $params['keyword'] = substr($cleanKeyword, 0, 200);
            }
        }

        return $this->requestJson($params);
    }

    public function fetchDetail(string $slug): array
    {
        $sanitizedSlug = self::sanitizeSlug($slug);
        if ($sanitizedSlug === '') {
            return [
                'status' => 404,
                'data' => null,
                'error' => 'Not found',
            ];
        }

        $params = [
            'domain_key' => $this->config->getDomainKey(),
            'slug' => $sanitizedSlug,
        ];

        return $this->requestJson($params);
    }

    public function generationFilePath(): string
    {
        $scope = hash('sha256', $this->config->getApiBaseUrl() . '|' . $this->config->getDomainKey());
        return $this->config->getCacheDir() . DIRECTORY_SEPARATOR . 'gp-gen-' . $scope . '.txt';
    }

    public function getCacheGeneration(): int
    {
        $path = $this->generationFilePath();
        if (!is_file($path) || !is_readable($path)) {
            return 1;
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw)) {
            return 1;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || !ctype_digit($trimmed)) {
            return 1;
        }

        $generation = (int) $trimmed;
        return $generation >= 1 ? $generation : 1;
    }

    public function invalidateCache(): void
    {
        try {
            $dir = $this->config->getCacheDir();
            if (!is_dir($dir)) {
                if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
                    return;
                }
            }

            if (!is_writable($dir)) {
                return;
            }

            $nextGeneration = (string) ($this->getCacheGeneration() + 1);
            $tmpFile = @tempnam($dir, 'seopul_gen_');
            if ($tmpFile === false) {
                return;
            }

            $written = @file_put_contents($tmpFile, $nextGeneration, LOCK_EX);
            if ($written === false) {
                @unlink($tmpFile);
                return;
            }

            $target = $this->generationFilePath();
            if (!@rename($tmpFile, $target)) {
                @unlink($tmpFile);
            }
        } catch (\Throwable $e) {

        }
    }

    public function buildCacheKey(array $params): string
    {
        ksort($params);
        $canonical = $this->getCacheGeneration()
            . '|'
            . $this->config->getApiBaseUrl()
            . self::ENDPOINT_PATH
            . '?'
            . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return hash('sha256', $canonical);
    }

    private function requestJson(array $params): array
    {
        $cacheKey = $this->buildCacheKey($params);
        $cached = $this->readCache($cacheKey);
        if ($cached !== null) {
            return [
                'status' => 200,
                'data' => $cached,
                'error' => null,
            ];
        }

        $url = $this->config->getApiBaseUrl() . self::ENDPOINT_PATH . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        $curlOptions = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::REQUEST_TIMEOUT,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'User-Agent: SeopulPhpPlugin/' . Config::VERSION,
            ],
        ];

        $response = $this->executeHttp($url, $curlOptions);
        $status = (int) ($response['status'] ?? 0);
        $body = (string) ($response['body'] ?? '');
        $errno = (int) ($response['curl_errno'] ?? 0);

        if ($errno !== 0 || $status === 0) {
            $isTimeout = ($errno === CURLE_OPERATION_TIMEDOUT || $errno === 28);
            return [
                'status' => $isTimeout ? 503 : 502,
                'data' => null,
                'error' => 'Service temporarily unavailable',
            ];
        }

        if ($status === 404) {
            return [
                'status' => 404,
                'data' => null,
                'error' => 'Not found',
            ];
        }

        if ($status !== 200) {
            return [
                'status' => $status === 503 ? 503 : 502,
                'data' => null,
                'error' => 'Upstream service unavailable',
            ];
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return [
                'status' => 502,
                'data' => null,
                'error' => 'Invalid upstream response',
            ];
        }

        $this->writeCache($cacheKey, $decoded);

        return [
            'status' => 200,
            'data' => $decoded,
            'error' => null,
        ];
    }

    private function executeHttp(string $url, array $curlOptions): array
    {
        if ($this->transport !== null) {
            $result = ($this->transport)($url, $curlOptions);
            return [
                'status' => (int) ($result['status'] ?? 0),
                'body' => (string) ($result['body'] ?? ''),
                'curl_errno' => (int) ($result['curl_errno'] ?? 0),
            ];
        }

        if (!function_exists('curl_init')) {
            return [
                'status' => 0,
                'body' => '',
                'curl_errno' => 1,
            ];
        }

        $ch = curl_init();
        if ($ch === false) {
            return [
                'status' => 0,
                'body' => '',
                'curl_errno' => 1,
            ];
        }

        try {
            curl_setopt_array($ch, $curlOptions);
            $raw = curl_exec($ch);
            $errno = curl_errno($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            return [
                'status' => $httpCode,
                'body' => is_string($raw) ? $raw : '',
                'curl_errno' => $errno,
            ];
        } finally {
            curl_close($ch);
        }
    }

    private function readCache(string $cacheKey): ?array
    {
        $ttl = $this->config->getCacheTtl();
        if ($ttl <= 0) {
            return null;
        }

        $path = $this->cacheFilePath($cacheKey);
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $envelope = json_decode($raw, true);
        if (!is_array($envelope) || !isset($envelope['expires_at'], $envelope['data']) || !is_array($envelope['data'])) {
            return null;
        }

        if ((int) $envelope['expires_at'] < time()) {
            @unlink($path);
            return null;
        }

        return $envelope['data'];
    }

    private function writeCache(string $cacheKey, array $data): void
    {
        $ttl = $this->config->getCacheTtl();
        if ($ttl <= 0) {
            return;
        }

        $dir = $this->config->getCacheDir();
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
                return;
            }
        }

        if (!is_writable($dir)) {
            return;
        }

        $payload = json_encode([
            'expires_at' => time() + $ttl,
            'data' => $data,
        ]);
        if (!is_string($payload)) {
            return;
        }

        $tmpFile = @tempnam($dir, 'seopul_');
        if ($tmpFile === false) {
            return;
        }

        $written = @file_put_contents($tmpFile, $payload, LOCK_EX);
        if ($written === false) {
            @unlink($tmpFile);
            return;
        }

        $target = $this->cacheFilePath($cacheKey);
        if (!@rename($tmpFile, $target)) {
            @unlink($tmpFile);
        }
    }

    private function cacheFilePath(string $cacheKey): string
    {
        return $this->config->getCacheDir() . DIRECTORY_SEPARATOR . $cacheKey . '.json';
    }
}
