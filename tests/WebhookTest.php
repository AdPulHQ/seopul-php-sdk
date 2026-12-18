<?php

declare(strict_types=1);

namespace Seopul\PhpSdk\Tests;

use PHPUnit\Framework\TestCase;
use Seopul\PhpSdk\Client;
use Seopul\PhpSdk\Config;
use Seopul\PhpSdk\Renderer;
use Seopul\PhpSdk\Router;
use Seopul\PhpSdk\TextlinkClient;

final class WebhookTest extends TestCase
{
    private string $tempCacheDir;

    protected function setUp(): void
    {
        $this->tempCacheDir = sys_get_temp_dir() . '/seopul-wh-test-cache-' . bin2hex(random_bytes(6));
        mkdir($this->tempCacheDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempCacheDir);
    }

    public function testNonPostMethodOnWebhookRouteReturns405WithAllowPost(): void
    {
        $calledUpstream = false;
        $config = new Config(
            'domain-key-1',
            '/gposts',
            'https://api.seopul.test',
            300,
            $this->tempCacheDir,
            null,
            900,
            Config::DEFAULT_TEXTLINK_CONNECT_TIMEOUT,
            Config::DEFAULT_TEXTLINK_TIMEOUT,
            'secret-webhook-token'
        );
        $client = new Client($config, function () use (&$calledUpstream): array {
            $calledUpstream = true;
            return ['status' => 500, 'body' => '', 'curl_errno' => 0];
        });
        $router = new Router($config, $client, new Renderer(), new TextlinkClient($config));

        foreach (['GET', 'HEAD', 'PUT', 'DELETE'] as $method) {
            foreach (['/gposts/_seopul/webhook', '/gposts/_seopul/webhook/'] as $uri) {
                $res = $router->handle([
                    'REQUEST_URI' => $uri,
                    'REQUEST_METHOD' => $method,
                ]);

                $this->assertNotNull($res);
                $this->assertSame(405, $res->getStatusCode());
                $this->assertSame('POST', $res->getHeader('Allow'));
                $this->assertSame('no-store', $res->getHeader('Cache-Control'));
                $this->assertStringContainsString('application/json', (string) $res->getHeader('Content-Type'));
                $this->assertSame([
                    'ok' => false,
                    'success' => false,
                    'error' => 'Method Not Allowed',
                ], json_decode($res->getBody(), true));
            }
        }

        $this->assertFalse($calledUpstream, 'Webhook route must never proxy to upstream Guest Post API.');
    }

    public function testReturns403WhenWebhookTokenIsNotConfigured(): void
    {
        $config = new Config('domain-key-1', '/gposts', 'https://api.seopul.test', 300, $this->tempCacheDir);
        $router = new Router($config);

        $res = $router->handle(
            [
                'REQUEST_URI' => '/gposts/_seopul/webhook',
                'REQUEST_METHOD' => 'POST',
                'HTTP_X_TOKEN' => 'any-token',
            ],
            [],
            null,
            json_encode(['type' => 'gp', 'action' => 'create']) ?: '{}'
        );

        $this->assertNotNull($res);
        $this->assertSame(403, $res->getStatusCode());
        $this->assertSame('no-store', $res->getHeader('Cache-Control'));
        $this->assertStringContainsString('application/json', (string) $res->getHeader('Content-Type'));
        $this->assertSame([
            'ok' => false,
            'success' => false,
            'error' => 'Webhook not configured',
        ], json_decode($res->getBody(), true));
    }

    public function testReturns401OnMissingOrMismatchedTokenWithoutSecretLeak(): void
    {
        $secretToken = 'super-secret-webhook-token-32hex';
        $secretDomainKey = 'super-secret-domain-key-123';
        $config = new Config(
            $secretDomainKey,
            '/gposts',
            'https://internal.seopul.test',
            300,
            $this->tempCacheDir,
            null,
            900,
            Config::DEFAULT_TEXTLINK_CONNECT_TIMEOUT,
            Config::DEFAULT_TEXTLINK_TIMEOUT,
            $secretToken
        );
        $router = new Router($config);

        $cases = [
            ['server' => ['REQUEST_URI' => '/gposts/_seopul/webhook', 'REQUEST_METHOD' => 'POST'], 'headers' => []],
            ['server' => ['REQUEST_URI' => '/gposts/_seopul/webhook', 'REQUEST_METHOD' => 'POST', 'HTTP_X_TOKEN' => ''], 'headers' => []],
            ['server' => ['REQUEST_URI' => '/gposts/_seopul/webhook', 'REQUEST_METHOD' => 'POST', 'HTTP_X_TOKEN' => 'wrong-token'], 'headers' => []],
        ];

        foreach ($cases as $case) {
            $res = $router->handle($case['server'], [], $case['headers'], '{}');
            $this->assertNotNull($res);
            $this->assertSame(401, $res->getStatusCode());
            $this->assertSame('no-store', $res->getHeader('Cache-Control'));
            $this->assertStringContainsString('application/json', (string) $res->getHeader('Content-Type'));
            $this->assertSame([
                'ok' => false,
                'success' => false,
                'error' => 'Unauthorized',
            ], json_decode($res->getBody(), true));
            $this->assertStringNotContainsString($secretToken, $res->getBody());
            $this->assertStringNotContainsString($secretDomainKey, $res->getBody());
        }
    }

    public function testCgiRedirectAndGetallheadersTokenFallbacks(): void
    {
        $token = 'webhook-cgi-token-123';
        $config = new Config(
            'domain-key-1',
            '/gposts',
            'https://api.seopul.test',
            300,
            $this->tempCacheDir,
            null,
            900,
            Config::DEFAULT_TEXTLINK_CONNECT_TIMEOUT,
            Config::DEFAULT_TEXTLINK_TIMEOUT,
            $token
        );
        $router = new Router($config);
        $body = json_encode(['type' => 'testing', 'action' => 'testing']) ?: '{}';

        $resRedirect = $router->handle(
            [
                'REQUEST_URI' => '/gposts/_seopul/webhook',
                'REQUEST_METHOD' => 'POST',
                'REDIRECT_HTTP_X_TOKEN' => $token,
            ],
            [],
            [],
            $body
        );
        $this->assertNotNull($resRedirect);
        $this->assertSame(200, $resRedirect->getStatusCode());

        $resHeaders = $router->handle(
            [
                'REQUEST_URI' => '/gposts/_seopul/webhook/',
                'REQUEST_METHOD' => 'POST',
            ],
            [],
            ['x-token' => $token],
            $body
        );
        $this->assertNotNull($resHeaders);
        $this->assertSame(200, $resHeaders->getStatusCode());
    }

    public function testReturns413WhenPayloadExceeds65536BytesAndAcceptsExactLimit(): void
    {
        $token = 'webhook-size-token';
        $config = new Config(
            'domain-key-1',
            '/gposts',
            'https://api.seopul.test',
            300,
            $this->tempCacheDir,
            null,
            900,
            Config::DEFAULT_TEXTLINK_CONNECT_TIMEOUT,
            Config::DEFAULT_TEXTLINK_TIMEOUT,
            $token
        );
        $router = new Router($config);

        $oversized = str_repeat('a', 65537);
        $res413 = $router->handle(
            [
                'REQUEST_URI' => '/gposts/_seopul/webhook',
                'REQUEST_METHOD' => 'POST',
                'HTTP_X_TOKEN' => $token,
            ],
            [],
            null,
            $oversized
        );
        $this->assertNotNull($res413);
        $this->assertSame(413, $res413->getStatusCode());
        $this->assertSame('no-store', $res413->getHeader('Cache-Control'));
        $this->assertSame([
            'ok' => false,
            'success' => false,
            'error' => 'Payload too large',
        ], json_decode($res413->getBody(), true));

        $prefix = '{"type":"testing","action":"testing","pad":"';
        $suffix = '"}';
        $exactBody = $prefix . str_repeat('x', 65536 - strlen($prefix) - strlen($suffix)) . $suffix;
        $this->assertSame(65536, strlen($exactBody));

        $res200 = $router->handle(
            [
                'REQUEST_URI' => '/gposts/_seopul/webhook',
                'REQUEST_METHOD' => 'POST',
                'HTTP_X_TOKEN' => $token,
            ],
            [],
            null,
            $exactBody
        );
        $this->assertNotNull($res200);
        $this->assertSame(200, $res200->getStatusCode());
    }

    public function testReturns400OnInvalidOrNonObjectJsonAndAcceptsEmptyObject(): void
    {
        $token = 'webhook-json-token';
        $config = new Config(
            'domain-key-1',
            '/gposts',
            'https://api.seopul.test',
            300,
            $this->tempCacheDir,
            null,
            900,
            Config::DEFAULT_TEXTLINK_CONNECT_TIMEOUT,
            Config::DEFAULT_TEXTLINK_TIMEOUT,
            $token
        );
        $router = new Router($config);

        foreach (['', '   ', '{broken', '[]', '[1,2,3]', '"string"', '123', 'true', 'null'] as $badBody) {
            $res = $router->handle(
                [
                    'REQUEST_URI' => '/gposts/_seopul/webhook',
                    'REQUEST_METHOD' => 'POST',
                    'HTTP_X_TOKEN' => $token,
                ],
                [],
                null,
                $badBody
            );
            $this->assertNotNull($res);
            $this->assertSame(400, $res->getStatusCode(), "Expected 400 for body: {$badBody}");
            $this->assertSame('no-store', $res->getHeader('Cache-Control'));
            $this->assertSame([
                'ok' => false,
                'success' => false,
                'error' => 'Invalid JSON payload',
            ], json_decode($res->getBody(), true));
        }

        $resEmptyObj = $router->handle(
            [
                'REQUEST_URI' => '/gposts/_seopul/webhook',
                'REQUEST_METHOD' => 'POST',
                'HTTP_X_TOKEN' => $token,
            ],
            [],
            null,
            '{}'
        );
        $this->assertNotNull($resEmptyObj);
        $this->assertSame(200, $resEmptyObj->getStatusCode());
        $this->assertSame([
            'ok' => true,
            'success' => true,
            'type' => '',
            'action' => '',
            'scope' => 'none',
            'invalidated' => false,
            'message' => 'Webhook received.',
        ], json_decode($resEmptyObj->getBody(), true));
    }

    public function testSelectiveInvalidationBetweenGpTextlinkAndTesting(): void
    {
        $token = 'webhook-selective-token';
        $gpCalls = 0;
        $tlCalls = 0;

        $config = new Config(
            'domain-key-selective',
            '/gposts',
            'https://api.seopul.test',
            300,
            $this->tempCacheDir,
            null,
            900,
            Config::DEFAULT_TEXTLINK_CONNECT_TIMEOUT,
            Config::DEFAULT_TEXTLINK_TIMEOUT,
            $token
        );

        $gpClient = new Client($config, function () use (&$gpCalls): array {
            $gpCalls++;
            return [
                'status' => 200,
                'body' => json_encode([
                    'mode' => 'detail',
                    'content' => ['title' => 'GP v' . $gpCalls, 'body' => '<p>Article v' . $gpCalls . '</p>'],
                ]) ?: '{}',
                'curl_errno' => 0,
            ];
        });

        $tlClient = new TextlinkClient($config, function () use (&$tlCalls): array {
            $tlCalls++;
            return [
                'status' => 200,
                'body' => json_encode([
                    'data' => ['text_footer' => '<a id="tl-' . $tlCalls . '" href="https://example.com">Link v' . $tlCalls . '</a>'],
                    'aliases' => [],
                ]) ?: '{}',
                'curl_errno' => 0,
            ];
        });

        $router = new Router($config, $gpClient, new Renderer(), $tlClient);

        $this->assertSame('GP v1', $gpClient->fetchDetail('post-1')['data']['content']['title'] ?? null);
        $this->assertStringContainsString('Link v1', $tlClient->render('footer'));
        $this->assertSame(1, $gpCalls);
        $this->assertSame(1, $tlCalls);

        $this->assertSame('GP v1', $gpClient->fetchDetail('post-1')['data']['content']['title'] ?? null);
        $this->assertStringContainsString('Link v1', $tlClient->render('footer'));
        $this->assertSame(1, $gpCalls);
        $this->assertSame(1, $tlCalls);

        $testRes = $router->handle(
            ['REQUEST_URI' => '/gposts/_seopul/webhook', 'REQUEST_METHOD' => 'POST', 'HTTP_X_TOKEN' => $token],
            [],
            null,
            json_encode(['type' => 'testing', 'action' => 'testing']) ?: '{}'
        );
        $this->assertNotNull($testRes);
        $this->assertSame(200, $testRes->getStatusCode());
        $this->assertSame([
            'ok' => true,
            'success' => true,
            'type' => 'testing',
            'action' => 'testing',
            'scope' => 'none',
            'invalidated' => false,
            'message' => 'Webhook received.',
        ], json_decode($testRes->getBody(), true));

        $gpClient->fetchDetail('post-1');
        $tlClient->render('footer');
        $this->assertSame(1, $gpCalls);
        $this->assertSame(1, $tlCalls);

        $gpRes = $router->handle(
            ['REQUEST_URI' => '/gposts/_seopul/webhook/', 'REQUEST_METHOD' => 'POST', 'HTTP_X_TOKEN' => $token],
            [],
            null,
            json_encode(['type' => ' GP ', 'action' => ' Rejected ']) ?: '{}'
        );
        $this->assertNotNull($gpRes);
        $this->assertSame(200, $gpRes->getStatusCode());
        $this->assertSame([
            'ok' => true,
            'success' => true,
            'type' => 'gp',
            'action' => 'rejected',
            'scope' => 'gp',
            'invalidated' => true,
            'message' => 'Webhook received.',
        ], json_decode($gpRes->getBody(), true));
        $this->assertSame(2, $gpClient->getCacheGeneration());

        $this->assertSame('GP v2', $gpClient->fetchDetail('post-1')['data']['content']['title'] ?? null);
        $this->assertStringContainsString('Link v1', $tlClient->render('footer'));
        $this->assertSame(2, $gpCalls);
        $this->assertSame(1, $tlCalls);

        $tlRes = $router->handle(
            ['REQUEST_URI' => '/gposts/_seopul/webhook', 'REQUEST_METHOD' => 'POST', 'HTTP_X_TOKEN' => $token],
            [],
            null,
            json_encode(['type' => 'textlink', 'action' => 'create']) ?: '{}'
        );
        $this->assertNotNull($tlRes);
        $this->assertSame(200, $tlRes->getStatusCode());
        $this->assertSame([
            'ok' => true,
            'success' => true,
            'type' => 'textlink',
            'action' => 'create',
            'scope' => 'textlink',
            'invalidated' => true,
            'message' => 'Webhook received.',
        ], json_decode($tlRes->getBody(), true));

        $this->assertSame('GP v2', $gpClient->fetchDetail('post-1')['data']['content']['title'] ?? null);
        $this->assertStringContainsString('Link v2', $tlClient->render('footer'));
        $this->assertSame(2, $gpCalls);
        $this->assertSame(2, $tlCalls);
    }

    public function testCanonicalCacheClearActionsAndOnWebhookIsolation(): void
    {
        $token = 'webhook-hook-token';
        $capturedEvents = [];

        $config = new Config(
            'domain-key-hook',
            '/gposts',
            'https://api.seopul.test',
            300,
            $this->tempCacheDir,
            null,
            900,
            Config::DEFAULT_TEXTLINK_CONNECT_TIMEOUT,
            Config::DEFAULT_TEXTLINK_TIMEOUT,
            $token,
            static function (array $event) use (&$capturedEvents): void {
                $capturedEvents[] = $event;
            }
        );
        $router = new Router($config);

        foreach (Router::WEBHOOK_CACHE_CLEAR_ACTIONS as $action) {
            $res = $router->handleWebhook(
                ['REQUEST_METHOD' => 'POST', 'HTTP_X_TOKEN' => $token],
                null,
                json_encode(['type' => 'gp', 'action' => $action, 'order_number' => 'ORD-1']) ?: '{}'
            );
            $this->assertSame(200, $res->getStatusCode());
            $decoded = json_decode($res->getBody(), true);
            $this->assertTrue($decoded['invalidated'] ?? false, "Expected action '{$action}' to invalidate GP cache");
            $this->assertSame('gp', $decoded['scope'] ?? null);
        }

        $this->assertCount(count(Router::WEBHOOK_CACHE_CLEAR_ACTIONS), $capturedEvents);
        $this->assertSame('ORD-1', $capturedEvents[0]['payload']['order_number'] ?? null);

        $gpCalls = 0;
        $throwingConfig = new Config(
            'domain-key-throw',
            '/gposts',
            'https://api.seopul.test',
            300,
            $this->tempCacheDir,
            null,
            900,
            Config::DEFAULT_TEXTLINK_CONNECT_TIMEOUT,
            Config::DEFAULT_TEXTLINK_TIMEOUT,
            $token,
            static function (): void {
                throw new \RuntimeException('INTERNAL_HOOK_EXCEPTION_SECRET');
            }
        );
        $gpClient = new Client($throwingConfig, function () use (&$gpCalls): array {
            $gpCalls++;
            return [
                'status' => 200,
                'body' => json_encode(['mode' => 'detail', 'content' => ['title' => 'T' . $gpCalls, 'body' => 'B']]) ?: '{}',
                'curl_errno' => 0,
            ];
        });
        $throwingRouter = new Router($throwingConfig, $gpClient);

        $gpClient->fetchDetail('slug-a');
        $this->assertSame(1, $gpCalls);

        $res = $throwingRouter->handleWebhook(
            ['REQUEST_METHOD' => 'POST', 'HTTP_X_TOKEN' => $token],
            null,
            json_encode(['type' => 'gp', 'action' => 'update']) ?: '{}'
        );
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringNotContainsString('INTERNAL_HOOK_EXCEPTION_SECRET', $res->getBody());
        $this->assertSame(2, $gpClient->getCacheGeneration());

        $gpClient->fetchDetail('slug-a');
        $this->assertSame(2, $gpCalls);
    }

    public function testDegradesGracefullyWhenCacheDirIsUnwritableAndSupportsStandaloneTextlinkHandleWebhook(): void
    {
        $blockingFile = $this->tempCacheDir . '/blocking-file';
        file_put_contents($blockingFile, 'not a directory');
        $unwritableDir = $blockingFile . '/sub';

        $token = 'webhook-unwritable-token';
        $unwritableConfig = new Config(
            'domain-key-unwritable',
            '/gposts',
            'https://api.seopul.test',
            300,
            $unwritableDir,
            null,
            900,
            Config::DEFAULT_TEXTLINK_CONNECT_TIMEOUT,
            Config::DEFAULT_TEXTLINK_TIMEOUT,
            $token
        );
        $unwritableRouter = new Router($unwritableConfig);

        foreach (['gp', 'textlink'] as $type) {
            $res = $unwritableRouter->handleWebhook(
                ['REQUEST_METHOD' => 'POST', 'HTTP_X_TOKEN' => $token],
                null,
                json_encode(['type' => $type, 'action' => 'delete']) ?: '{}'
            );
            $this->assertSame(200, $res->getStatusCode());
            $json = json_decode($res->getBody(), true);
            $this->assertTrue($json['ok'] ?? false);
            $this->assertTrue($json['invalidated'] ?? false);
            $this->assertSame($type, $json['scope'] ?? null);
        }

        $tlCalls = 0;
        $shouldFail = true;
        $now = 1700000000;
        $standaloneConfig = new Config(
            'domain-key-standalone',
            '/gposts',
            'https://api.seopul.test',
            300,
            $this->tempCacheDir,
            null,
            900,
            Config::DEFAULT_TEXTLINK_CONNECT_TIMEOUT,
            Config::DEFAULT_TEXTLINK_TIMEOUT,
            $token
        );
        $tlClient = new TextlinkClient(
            $standaloneConfig,
            function () use (&$tlCalls, &$shouldFail): array {
                $tlCalls++;
                if ($shouldFail) {
                    return ['status' => 503, 'body' => 'Down', 'curl_errno' => 0];
                }
                return [
                    'status' => 200,
                    'body' => json_encode(['data' => ['text_footer' => '<a href="https://ok.test">Recovered</a>']]) ?: '{}',
                    'curl_errno' => 0,
                ];
            },
            static function () use (&$now): int {
                return $now;
            }
        );

        $this->assertSame('', $tlClient->render('footer'));
        $this->assertSame('', $tlClient->render('footer'));
        $this->assertSame(1, $tlCalls);

        $shouldFail = false;
        $standaloneRouter = new Router($standaloneConfig, null, null, $tlClient);
        $whRes = $standaloneRouter->handleWebhook(
            ['REQUEST_METHOD' => 'POST', 'HTTP_X_TOKEN' => $token],
            null,
            json_encode(['type' => 'textlink', 'action' => 'renew']) ?: '{}'
        );
        $this->assertSame(200, $whRes->getStatusCode());
        $this->assertStringContainsString('Recovered', $tlClient->render('footer'));
        $this->assertSame(2, $tlCalls);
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
