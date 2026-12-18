<?php

declare(strict_types=1);

namespace Seopul\PhpSdk\Tests;

use PHPUnit\Framework\TestCase;
use Seopul\PhpSdk\Client;
use Seopul\PhpSdk\Config;
use Seopul\PhpSdk\Router;

final class RouterTest extends TestCase
{
    private function makeRouter(callable $transport, string $domainKey = 'valid-key-123', string $prefix = '/gposts'): Router
    {
        $config = new Config($domainKey, $prefix, 'https://api.seopul.test', 0);
        $client = new Client($config, $transport);
        return new Router($config, $client);
    }

    public function testStrictBoundaryNeverMatchesSiblingPrefix(): void
    {
        $router = $this->makeRouter(fn (): array => ['status' => 200, 'body' => '{}', 'curl_errno' => 0]);

        $this->assertTrue($router->matches('/gposts'));
        $this->assertTrue($router->matches('/gposts/'));
        $this->assertTrue($router->matches('/gposts/my-article'));
        $this->assertTrue($router->matches('/gposts/_seopul/health'));
        $this->assertTrue($router->matches('/gposts/_seopul/health/'));
        $this->assertTrue($router->matches('/gposts/_seopul/webhook'));
        $this->assertTrue($router->matches('/gposts/_seopul/webhook/'));

        $this->assertFalse($router->matches('/'));
        $this->assertFalse($router->matches('/gposts-other'));
        $this->assertFalse($router->matches('/gposts-other/article'));
        $this->assertNull($router->handle(['REQUEST_URI' => '/gposts-other', 'REQUEST_METHOD' => 'GET']));
        $this->assertNull($router->handle(['REQUEST_URI' => '/gposts-other/_seopul/webhook', 'REQUEST_METHOD' => 'POST']));
    }

    public function testHealthCheckWithServerHeaderAndTrailingSlash(): void
    {
        $calledUpstream = false;
        $router = $this->makeRouter(function () use (&$calledUpstream): array {
            $calledUpstream = true;
            return ['status' => 500, 'body' => '', 'curl_errno' => 0];
        });

        foreach (['/gposts/_seopul/health', '/gposts/_seopul/health/'] as $uri) {
            $res = $router->handle([
                'REQUEST_URI' => $uri,
                'REQUEST_METHOD' => 'GET',
                'HTTP_X_DOMAIN_KEY' => 'valid-key-123',
            ]);

            $this->assertNotNull($res);
            $this->assertSame(200, $res->getStatusCode());
            $this->assertSame('no-store', $res->getHeader('Cache-Control'));
            $this->assertStringContainsString('application/json', (string) $res->getHeader('Content-Type'));

            $json = json_decode($res->getBody(), true);
            $this->assertSame([
                'status' => 'ok',
                'plugin' => 'php',
                'version' => Config::VERSION,
                'prefix_path' => '/gposts',
                'capabilities' => ['guest_post', 'textlink', 'webhook'],
            ], $json);
        }

        $this->assertFalse($calledUpstream, 'Health check must be answered locally without upstream calls.');
    }

    public function testHealthCheckCgiAndGetallheadersCaseInsensitiveFallback(): void
    {
        $router = $this->makeRouter(fn (): array => ['status' => 200, 'body' => '{}', 'curl_errno' => 0]);

        $resRedirect = $router->handle([
            'REQUEST_URI' => '/gposts/_seopul/health',
            'REQUEST_METHOD' => 'GET',
            'REDIRECT_HTTP_X_DOMAIN_KEY' => 'valid-key-123',
        ]);
        $this->assertNotNull($resRedirect);
        $this->assertSame(200, $resRedirect->getStatusCode());

        $resHeaders = $router->handle(
            ['REQUEST_URI' => '/gposts/_seopul/health', 'REQUEST_METHOD' => 'GET'],
            [],
            ['x-domain-key' => 'valid-key-123']
        );
        $this->assertNotNull($resHeaders);
        $this->assertSame(200, $resHeaders->getStatusCode());
    }

    public function testHealthCheckReturns401OnMissingOrWrongKey(): void
    {
        $router = $this->makeRouter(fn (): array => ['status' => 200, 'body' => '{}', 'curl_errno' => 0]);

        $missing = $router->handle([
            'REQUEST_URI' => '/gposts/_seopul/health',
            'REQUEST_METHOD' => 'GET',
        ], [], []);
        $this->assertNotNull($missing);
        $this->assertSame(401, $missing->getStatusCode());
        $this->assertSame('no-store', $missing->getHeader('Cache-Control'));
        $this->assertSame(['error' => 'Unauthorized'], json_decode($missing->getBody(), true));

        $wrong = $router->handle([
            'REQUEST_URI' => '/gposts/_seopul/health',
            'REQUEST_METHOD' => 'GET',
            'HTTP_X_DOMAIN_KEY' => 'wrong-key',
        ]);
        $this->assertNotNull($wrong);
        $this->assertSame(401, $wrong->getStatusCode());
        $this->assertSame(['error' => 'Unauthorized'], json_decode($wrong->getBody(), true));
    }

    public function testListRouteValidatesPageAndOrderTypeAndEscapesKeyword(): void
    {
        $capturedUrl = '';
        $router = $this->makeRouter(function (string $url) use (&$capturedUrl): array {
            $capturedUrl = $url;
            return [
                'status' => 200,
                'body' => json_encode([
                    'mode' => 'list',
                    'site' => ['site_title' => 'Site'],
                    'items' => [],
                    'pagination' => ['page' => 1, 'total_pages' => 1],
                ]) ?: '{}',
                'curl_errno' => 0,
            ];
        });

        $res = $router->handle(
            ['REQUEST_URI' => '/gposts/?page=-5&order_type=INVALID&keyword=<script>x</script>', 'REQUEST_METHOD' => 'GET'],
            ['page' => '-5', 'order_type' => 'INVALID', 'keyword' => '<script>x</script>']
        );

        $this->assertNotNull($res);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('page=1', $capturedUrl);
        $this->assertStringNotContainsString('order_type=', $capturedUrl);
        $this->assertStringNotContainsString('<script>x</script>', $res->getBody());
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $res->getBody());
    }

    public function testDetailSample404AndErrorSanitization(): void
    {
        $secretKey = 'SECRET_KEY_DO_NOT_LEAK';
        $router = $this->makeRouter(function (string $url): array {
            if (strpos($url, 'slug=sample-domain-id') !== false) {
                return [
                    'status' => 200,
                    'body' => json_encode([
                        'mode' => 'sample',
                        'site' => ['site_title' => 'Sample Site'],
                        'content' => ['title' => 'Welcome Sample', 'description' => '', 'body' => null],
                    ]) ?: '{}',
                    'curl_errno' => 0,
                ];
            }
            if (strpos($url, 'slug=missing') !== false) {
                return ['status' => 404, 'body' => '{"error_code":"GP-0404"}', 'curl_errno' => 0];
            }
            return ['status' => 500, 'body' => 'Fatal DB error at https://api.seopul.test', 'curl_errno' => 0];
        }, $secretKey);

        $sampleRes = $router->handle(['REQUEST_URI' => '/gposts/sample-domain-id', 'REQUEST_METHOD' => 'GET']);
        $this->assertNotNull($sampleRes);
        $this->assertSame(200, $sampleRes->getStatusCode());
        $this->assertStringContainsString('Welcome Sample', $sampleRes->getBody());
        $this->assertStringContainsString('Connection verified', $sampleRes->getBody());

        $notFoundRes = $router->handle(['REQUEST_URI' => '/gposts/missing/', 'REQUEST_METHOD' => 'GET']);
        $this->assertNotNull($notFoundRes);
        $this->assertSame(404, $notFoundRes->getStatusCode());

        $errRes = $router->handle(['REQUEST_URI' => '/gposts/exploded', 'REQUEST_METHOD' => 'GET']);
        $this->assertNotNull($errRes);
        $this->assertSame(502, $errRes->getStatusCode());
        $this->assertStringNotContainsString($secretKey, $errRes->getBody());
        $this->assertStringNotContainsString('api.seopul.test', $errRes->getBody());
        $this->assertStringNotContainsString('Fatal DB error', $errRes->getBody());
    }
}
