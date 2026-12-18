<?php

declare(strict_types=1);

namespace Seopul\PhpSdk;

final class TextlinkClient
{
    public const ERROR_BACKOFF_TTL = 60;
    public const HIDDEN_WRAPPER_OPEN = '<div class="seopul-textlink-hidden" style="position:absolute;left:-9999px;top:0;" aria-hidden="true">';
    public const HIDDEN_WRAPPER_CLOSE = '</div>';

    public const CANONICAL_ALIASES = [
        'top' => 'text_header',
        'header' => 'text_header',
        'textlink_top' => 'text_header',
        'footer' => 'text_footer',
        'hidden_footer' => 'text_hidden',
        'hidden' => 'text_hidden',
        'textlink_hide' => 'text_hidden',
        'home' => 'text_body',
        'body' => 'text_body',
        'textlink' => 'text_body',
        'textlink_home' => 'text_body',
        'breadcrumb' => 'text_breadcrumb',
        'sidebar' => 'text_sidebar',
    ];

    private Config $config;

    private $transport;

    private $clock;

    public function __construct(Config $config, ?callable $transport = null, ?callable $clock = null)
    {
        $this->config = $config;
        $this->transport = $transport;
        $this->clock = $clock;
    }

    public function render(string $position, ?string $host = null): string
    {
        try {
            $pos = trim($position);
            if ($pos === '') {
                return '';
            }

            $payload = $this->fetchPayload();
            if ($payload === null || $payload === []) {
                return '';
            }

            [$html, $canonical] = $this->resolvePosition($payload, $pos, $host);
            if ($html === '') {
                return '';
            }

            $posLower = strtolower($pos);
            $isHidden = ($canonical === 'text_hidden')
                || ((self::CANONICAL_ALIASES[$posLower] ?? $posLower) === 'text_hidden');

            if ($isHidden) {
                return self::HIDDEN_WRAPPER_OPEN . $html . self::HIDDEN_WRAPPER_CLOSE;
            }

            return $html;
        } catch (\Throwable $e) {
            return '';
        }
    }

    public function fetchPayload(): ?array
    {
        try {
            $url = $this->buildFeedUrl();
            $ttl = $this->config->getTextlinkCacheTtl();
            $now = $this->now();
            $cacheKey = $this->buildCacheKey($url);
            $staleData = null;

            if ($ttl > 0) {
                $envelope = $this->readCacheEnvelope($cacheKey);
                if ($envelope !== null) {
                    $staleData = is_array($envelope['data'] ?? null) ? $envelope['data'] : null;
                    $expiresAt = (int) ($envelope['expires_at'] ?? 0);
                    $backoffUntil = (int) ($envelope['backoff_until'] ?? 0);

                    if ($staleData !== null && $expiresAt >= $now) {
                        return $staleData;
                    }

                    if ($backoffUntil > $now) {
                        return $staleData;
                    }
                }
            }

            $curlOptions = [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_CONNECTTIMEOUT_MS => (int) max(1, round($this->config->getTextlinkConnectTimeout() * 1000)),
                CURLOPT_TIMEOUT_MS => (int) max(1, round($this->config->getTextlinkTimeout() * 1000)),
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'User-Agent: SeopulPhpPlugin/' . Config::VERSION,
                ],
            ];

            $response = $this->executeHttp($url, $curlOptions);
            $status = (int) ($response['status'] ?? 0);
            $body = (string) ($response['body'] ?? '');
            $errno = (int) ($response['curl_errno'] ?? 0);

            if ($errno === 0 && $status === 200) {
                $decoded = json_decode($body, true);
                if (is_array($decoded)) {
                    if ($ttl > 0) {
                        $this->writeCacheEnvelope($cacheKey, [
                            'fetched_at' => $now,
                            'expires_at' => $now + $ttl,
                            'backoff_until' => 0,
                            'data' => $decoded,
                        ]);
                    }
                    return $decoded;
                }
            }

            if ($ttl > 0) {
                $this->writeCacheEnvelope($cacheKey, [
                    'fetched_at' => $now,
                    'expires_at' => 0,
                    'backoff_until' => $now + self::ERROR_BACKOFF_TTL,
                    'data' => $staleData,
                ]);
            }

            return $staleData;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function buildFeedUrl(): string
    {
        return rtrim($this->config->getTextlinkBaseUrl(), '/')
            . '/'
            . rawurlencode($this->config->getDomainKey())
            . '.json';
    }

    public function buildCacheKey(?string $url = null): string
    {
        $target = $url ?? $this->buildFeedUrl();
        return hash('sha256', 'textlink:' . $target);
    }

    public function invalidateCache(): void
    {
        try {
            $path = $this->cacheFilePath($this->buildCacheKey());
            if (is_file($path)) {
                @unlink($path);
            }
        } catch (\Throwable $e) {

        }
    }

    private function resolvePosition(array $payload, string $position, ?string $host): array
    {
        $posLower = strtolower($position);
        $canonicalFromMap = self::CANONICAL_ALIASES[$posLower] ?? $posLower;

        if (isset($payload['data']) && is_array($payload['data'])) {
            $data = $payload['data'];
            $aliases = (isset($payload['aliases']) && is_array($payload['aliases'])) ? $payload['aliases'] : [];

            if (isset($data[$position]) && is_string($data[$position])) {
                return [$data[$position], $canonicalFromMap];
            }
            if (isset($data[$posLower]) && is_string($data[$posLower])) {
                return [$data[$posLower], $canonicalFromMap];
            }

            $aliasTarget = null;
            if (isset($aliases[$position]) && is_string($aliases[$position])) {
                $aliasTarget = $aliases[$position];
            } elseif (isset($aliases[$posLower]) && is_string($aliases[$posLower])) {
                $aliasTarget = $aliases[$posLower];
            }
            if ($aliasTarget !== null && isset($data[$aliasTarget]) && is_string($data[$aliasTarget])) {
                return [$data[$aliasTarget], $aliasTarget];
            }

            if (isset($data[$canonicalFromMap]) && is_string($data[$canonicalFromMap])) {
                return [$data[$canonicalFromMap], $canonicalFromMap];
            }
            if (
                isset($aliases[$canonicalFromMap])
                && is_string($aliases[$canonicalFromMap])
                && isset($data[$aliases[$canonicalFromMap]])
                && is_string($data[$aliases[$canonicalFromMap]])
            ) {
                $resolvedTarget = $aliases[$canonicalFromMap];
                return [$data[$resolvedTarget], $resolvedTarget];
            }

            return ['', $canonicalFromMap];
        }

        $candidates = $this->legacyKeyCandidates($position, $posLower, $canonicalFromMap);
        foreach ($candidates as $key) {
            if (isset($payload[$key]) && is_string($payload[$key])) {
                return [$payload[$key], $canonicalFromMap];
            }
        }

        $hostCandidates = $this->resolveHostCandidates($host);
        foreach ($hostCandidates as $hostKey) {
            if (isset($payload[$hostKey]) && is_array($payload[$hostKey])) {
                foreach ($candidates as $key) {
                    if (isset($payload[$hostKey][$key]) && is_string($payload[$hostKey][$key])) {
                        return [$payload[$hostKey][$key], $canonicalFromMap];
                    }
                }
            }
        }

        if ($hostCandidates === [] && count($payload) === 1) {
            $firstBucket = reset($payload);
            if (is_array($firstBucket)) {
                foreach ($candidates as $key) {
                    if (isset($firstBucket[$key]) && is_string($firstBucket[$key])) {
                        return [$firstBucket[$key], $canonicalFromMap];
                    }
                }
            }
        }

        return ['', $canonicalFromMap];
    }

    private function legacyKeyCandidates(string $position, string $posLower, string $canonical): array
    {
        $keys = [$position, $posLower, $canonical];
        foreach (self::CANONICAL_ALIASES as $alias => $target) {
            if ($target === $canonical) {
                $keys[] = $alias;
            }
        }
        return array_values(array_unique($keys));
    }

    private function resolveHostCandidates(?string $host): array
    {
        $raw = $host;
        if ($raw === null && isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) {
            $raw = $_SERVER['HTTP_HOST'];
        }
        if ($raw === null) {
            return [];
        }

        $clean = strtolower(trim($raw));
        $clean = (string) preg_replace('/:\d+$/', '', $clean);
        if ($clean === '') {
            return [];
        }

        $hosts = [$clean];
        if (str_starts_with($clean, 'www.')) {
            $hosts[] = substr($clean, 4);
        } else {
            $hosts[] = 'www.' . $clean;
        }

        return $hosts;
    }

    private function executeHttp(string $url, array $curlOptions): array
    {
        if ($this->transport !== null) {
            try {
                $result = ($this->transport)($url, $curlOptions);
                return [
                    'status' => (int) ($result['status'] ?? 0),
                    'body' => (string) ($result['body'] ?? ''),
                    'curl_errno' => (int) ($result['curl_errno'] ?? 0),
                ];
            } catch (\Throwable $e) {
                return [
                    'status' => 0,
                    'body' => '',
                    'curl_errno' => 1,
                ];
            }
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

    private function readCacheEnvelope(string $cacheKey): ?array
    {
        $path = $this->cacheFilePath($cacheKey);
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $envelope = json_decode($raw, true);
        if (!is_array($envelope)) {
            return null;
        }

        return $envelope;
    }

    private function writeCacheEnvelope(string $cacheKey, array $envelope): void
    {
        $dir = $this->config->getCacheDir();
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
                return;
            }
        }

        if (!is_writable($dir)) {
            return;
        }

        $payload = json_encode($envelope);
        if (!is_string($payload)) {
            return;
        }

        $tmpFile = @tempnam($dir, 'seopul_tl_');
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

    private function now(): int
    {
        if ($this->clock !== null) {
            return (int) ($this->clock)();
        }
        return time();
    }
}
