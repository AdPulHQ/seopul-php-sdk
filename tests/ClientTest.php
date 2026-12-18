<?php

declare(strict_types=1);

namespace Seopul\PhpSdk\Tests;

use PHPUnit\Framework\TestCase;
use Seopul\PhpSdk\Client;
use Seopul\PhpSdk\Config;

final class ClientTest extends TestCase
{
    private string $tempCacheDir;

    protected function setUp(): void
    {
        $this->tempCacheDir = sys_get_temp_dir() . '/seopul-test-cache-' . bin2hex(random_bytes(6));
        mkdir($this->tempCacheDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempCacheDir);
    }

    public function testSetsRequiredCurlTimeoutsAndOptions(): void
    {
        $capturedOptions = [];
        $capturedUrl = '';

        $config = new Config('secret-domain-key', '/gposts', 'https://staging-api.seopul.test', 0);
        $client = new Client($config, function (string $url, array $options) use (&$capturedOptions, &$capturedUrl): array {
            $capturedUrl = $url;
            $capturedOptions = $options;
            return [
                'status' => 200,
                'body' => json_encode(['mode' => 'list', 'items' => []]) ?: '{}',
                'curl_errno' => 0,
            ];
        });

        $result = $client->fetchList(2, 'asc', 'seo tips');

        $this->assertSame(200, $result['status']);
        $this->assertSame(3, $capturedOptions[CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame(8, $capturedOptions[CURLOPT_TIMEOUT]);
        $this->assertFalse($capturedOptions[CURLOPT_FOLLOWLOCATION]);
        $this->assertStringContainsString('domain_key=secret-domain-key', $capturedUrl);
        $this->assertStringContainsString('page=2', $capturedUrl);
        $this->assertStringContainsString('order_type=asc', $capturedUrl);
        $this->assertStringContainsString('keyword=seo%20tips', $capturedUrl);
    }

    public function testAtomicCacheWriteCaches200OnlyWithSha256Key(): void
    {
        $calls = 0;
        $config = new Config('cache-key', '/gposts', 'https://api.seopul.test', 300, $this->tempCacheDir);
        $client = new Client($config, function () use (&$calls): array {
            $calls++;
            return [
                'status' => 200,
                'body' => json_encode(['mode' => 'detail', 'content' => ['title' => 'Cached Title', 'body' => '<p>Body</p>']]) ?: '{}',
                'curl_errno' => 0,
            ];
        });

        $first = $client->fetchDetail('hello-world');
        $second = $client->fetchDetail('hello-world');

        $this->assertSame(200, $first['status']);
        $this->assertSame(200, $second['status']);
        $this->assertSame(1, $calls, 'Second call should be served from filesystem cache.');

        $files = array_values(array_diff(scandir($this->tempCacheDir) ?: [], ['.', '..']));
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}\.json$/', $files[0]);
    }

    public function testNeverCaches404Or5xxResponses(): void
    {
        $calls = 0;
        $config = new Config('nocache-key', '/gposts', 'https://api.seopul.test', 300, $this->tempCacheDir);

        $client404 = new Client($config, function () use (&$calls): array {
            $calls++;
            return ['status' => 404, 'body' => '{"error_code":"GP-0404"}', 'curl_errno' => 0];
        });

        $this->assertSame(404, $client404->fetchDetail('missing')['status']);
        $this->assertSame(404, $client404->fetchDetail('missing')['status']);
        $this->assertSame(2, $calls, '404 responses must never be cached.');

        $calls500 = 0;
        $client500 = new Client($config, function () use (&$calls500): array {
            $calls500++;
            return ['status' => 500, 'body' => 'Internal server error with secret', 'curl_errno' => 0];
        });

        $this->assertSame(502, $client500->fetchDetail('broken')['status']);
        $this->assertSame(502, $client500->fetchDetail('broken')['status']);
        $this->assertSame(2, $calls500, '5xx responses must never be cached.');

        $files = array_values(array_diff(scandir($this->tempCacheDir) ?: [], ['.', '..']));
        $this->assertCount(0, $files);
    }

    public function testGracefullyDisablesCacheWhenDirIsNotWritable(): void
    {
        $nonWritableFile = $this->tempCacheDir . '/not-a-dir';
        file_put_contents($nonWritableFile, 'blocking file');

        $config = new Config('key', '/gposts', 'https://api.seopul.test', 300, $nonWritableFile . '/sub');
        $client = new Client($config, function (): array {
            return [
                'status' => 200,
                'body' => json_encode(['mode' => 'list', 'items' => []]) ?: '{}',
                'curl_errno' => 0,
            ];
        });

        $result = $client->fetchList();
        $this->assertSame(200, $result['status']);
    }

    public function testSanitizesSlugAndRejectsTraversal(): void
    {
        $this->assertSame('valid-post-123', Client::sanitizeSlug('valid-post-123'));
        $this->assertSame('', Client::sanitizeSlug('../etc/passwd'));
        $this->assertSame('', Client::sanitizeSlug("bad\0slug"));
        $this->assertSame('', Client::sanitizeSlug('nested/path'));
        $this->assertSame('', Client::sanitizeSlug('back\\slash'));
    }

    public function testErrorSanitizationNeverLeaksDomainKeyOrUpstreamUrl(): void
    {
        $secretKey = 'SUPER_SECRET_DOMAIN_KEY_999';
        $upstream = 'https://internal-staging-api.seopul.local';
        $config = new Config($secretKey, '/gposts', $upstream, 0);

        $timeoutClient = new Client($config, function (): array {
            return ['status' => 0, 'body' => '', 'curl_errno' => CURLE_OPERATION_TIMEDOUT];
        });

        $res = $timeoutClient->fetchDetail('some-slug');
        $this->assertSame(503, $res['status']);
        $this->assertStringNotContainsString($secretKey, (string) $res['error']);
        $this->assertStringNotContainsString($upstream, (string) $res['error']);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
