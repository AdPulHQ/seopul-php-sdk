<?php

declare(strict_types=1);

namespace Seopul\PhpSdk\Tests;

use PHPUnit\Framework\TestCase;
use Seopul\PhpSdk\Config;
use Seopul\PhpSdk\TextlinkClient;

final class TextlinkClientTest extends TestCase
{
    private string $tempCacheDir;

    protected function setUp(): void
    {
        $this->tempCacheDir = sys_get_temp_dir() . '/seopul-tl-test-cache-' . bin2hex(random_bytes(6));
        mkdir($this->tempCacheDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempCacheDir);
    }

    public function testBuildsFeedUrlAndSetsCurlHeadersAndTimeouts(): void
    {
        $capturedUrl = '';
        $capturedOptions = [];

        $config = new Config(
            'domain key/123',
            '/gposts',
            'https://api.seopul.test',
            300,
            $this->tempCacheDir,
            'https://cdn.seopul.test/',
            0,
            1.5,
            3.0
        );

        $client = new TextlinkClient($config, function (string $url, array $options) use (&$capturedUrl, &$capturedOptions): array {
            $capturedUrl = $url;
            $capturedOptions = $options;
            return [
                'status' => 200,
                'body' => json_encode([
                    'data' => ['text_footer' => '<a id="u1" title="T" target="_blank" rel="dofollow" href="https://example.com">Anchor</a>'],
                    'aliases' => ['text_footer' => 'text_footer'],
                ]) ?: '{}',
                'curl_errno' => 0,
            ];
        });

        $html = $client->render('text_footer');

        $this->assertSame('https://cdn.seopul.test/domain%20key%2F123.json', $capturedUrl);
        $this->assertSame(1500, $capturedOptions[CURLOPT_CONNECTTIMEOUT_MS]);
        $this->assertSame(3000, $capturedOptions[CURLOPT_TIMEOUT_MS]);
        $this->assertContains('Accept: application/json', $capturedOptions[CURLOPT_HTTPHEADER]);
        $this->assertSame('<a id="u1" title="T" target="_blank" rel="dofollow" href="https://example.com">Anchor</a>', $html);
    }

    public function testRendersV2VerbatimAndResolvesCanonicalAndPayloadAliases(): void
    {
        $headerLink = '<a id="uuid-h" title="Header &quot;Title&quot;" target="_blank" rel="dofollow" href="https://a.example">Header Link</a>' . "\r\n";
        $footerLink = '<a id="uuid-f" title="Footer" target="_blank" rel="nofollow" href="https://b.example" data-sponsor="true">Footer Link</a>' . "\r\n";
        $bodyLink = '<a id="uuid-b" title="Body" target="_blank" rel="sponsored" href="https://c.example">Body Link</a>' . "\r\n";
        $crumbLink = '<a id="uuid-c" title="Crumb" target="_blank" rel="dofollow" href="https://d.example">Crumb Link</a>';
        $sidebarLink = '<a id="uuid-s" title="Side" target="_blank" rel="dofollow" href="https://e.example">Side Link</a>';

        $payload = [
            'data' => [
                'text_header' => $headerLink,
                'text_footer' => $footerLink,
                'text_body' => $bodyLink,
                'text_breadcrumb' => $crumbLink,
                'text_sidebar' => $sidebarLink,
            ],
            'aliases' => [
                'custom_top_alias' => 'text_header',
            ],
        ];

        $config = new Config('key-v2', '/gposts', 'https://api.seopul.test', 300, $this->tempCacheDir, null, 0);
        $client = new TextlinkClient($config, fn (): array => [
            'status' => 200,
            'body' => json_encode($payload) ?: '{}',
            'curl_errno' => 0,
        ]);

        $this->assertSame($headerLink, $client->render('text_header'));
        $this->assertSame($footerLink, $client->render('text_footer'));
        $this->assertSame($bodyLink, $client->render('text_body'));
        $this->assertSame($crumbLink, $client->render('text_breadcrumb'));
        $this->assertSame($sidebarLink, $client->render('text_sidebar'));

        $this->assertSame($headerLink, $client->render('custom_top_alias'));

        foreach (['top', 'header', 'textlink_top'] as $alias) {
            $this->assertSame($headerLink, $client->render($alias), "Alias {$alias} should resolve to text_header");
        }
        $this->assertSame($footerLink, $client->render('footer'));
        foreach (['home', 'body', 'textlink', 'textlink_home'] as $alias) {
            $this->assertSame($bodyLink, $client->render($alias), "Alias {$alias} should resolve to text_body");
        }
        $this->assertSame($crumbLink, $client->render('breadcrumb'));
        $this->assertSame($sidebarLink, $client->render('sidebar'));

        $this->assertSame('', $client->render('nonexistent_slot'));
    }

    public function testWrapsTextHiddenAndAliasesInAccessibleHiddenDiv(): void
    {
        $hiddenLink = '<a id="uuid-hid" title="Hidden" target="_blank" rel="dofollow" href="https://hidden.example">Hidden Anchor</a>';
        $expected = '<div class="seopul-textlink-hidden" style="position:absolute;left:-9999px;top:0;" aria-hidden="true">'
            . $hiddenLink
            . '</div>';

        $config = new Config('key-hidden', '/gposts', 'https://api.seopul.test', 300, $this->tempCacheDir, null, 0);
        $client = new TextlinkClient($config, fn (): array => [
            'status' => 200,
            'body' => json_encode([
                'data' => ['text_hidden' => $hiddenLink],
                'aliases' => ['server_hidden_alias' => 'text_hidden'],
            ]) ?: '{}',
            'curl_errno' => 0,
        ]);

        foreach (['text_hidden', 'hidden_footer', 'hidden', 'textlink_hide', 'server_hidden_alias'] as $pos) {
            $this->assertSame($expected, $client->render($pos), "Position {$pos} must be wrapped in hidden div");
        }
    }

    public function testLegacyPayloadFallbackWithHostAndFlatSchema(): void
    {
        $topHtml = '<a id="leg-1" href="https://legacy.example">Legacy Top</a>';
        $hideHtml = '<a id="leg-2" href="https://legacy-hide.example">Legacy Hide</a>';

        $config = new Config('key-legacy', '/gposts', 'https://api.seopul.test', 300, $this->tempCacheDir, null, 0);

        $hostClient = new TextlinkClient($config, fn (): array => [
            'status' => 200,
            'body' => json_encode([
                'publisher.example.com' => [
                    'textlink_top' => $topHtml,
                    'textlink_hide' => $hideHtml,
                ],
            ]) ?: '{}',
            'curl_errno' => 0,
        ]);

        $this->assertSame($topHtml, $hostClient->render('text_header', 'publisher.example.com:443'));
        $this->assertSame(
            TextlinkClient::HIDDEN_WRAPPER_OPEN . $hideHtml . TextlinkClient::HIDDEN_WRAPPER_CLOSE,
            $hostClient->render('hidden_footer', 'www.publisher.example.com')
        );

        $flatClient = new TextlinkClient($config, fn (): array => [
            'status' => 200,
            'body' => json_encode(['textlink_top' => $topHtml]) ?: '{}',
            'curl_errno' => 0,
        ]);
        $this->assertSame($topHtml, $flatClient->render('header'));
    }

    public function testAtomicSha256CacheWithTtlAndDisabledWhenZero(): void
    {
        $now = 1700000000;
        $calls = 0;

        $config = new Config('cache-tl-key', '/gposts', 'https://api.seopul.test', 300, $this->tempCacheDir, null, 900);
        $client = new TextlinkClient(
            $config,
            function () use (&$calls): array {
                $calls++;
                return [
                    'status' => 200,
                    'body' => json_encode([
                        'data' => ['text_footer' => '<a id="c1" href="https://a.test">Cached ' . $calls . '</a>'],
                        'aliases' => [],
                    ]) ?: '{}',
                    'curl_errno' => 0,
                ];
            },
            static function () use (&$now): int {
                return $now;
            }
        );

        $first = $client->render('footer');
        $second = $client->render('text_footer');
        $this->assertSame(1, $calls, 'Second render within TTL should hit disk cache');
        $this->assertSame($first, $second);

        $files = array_values(array_diff(scandir($this->tempCacheDir) ?: [], ['.', '..']));
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}\.json$/', $files[0]);

        $now += 901;
        $refreshed = $client->render('footer');
        $this->assertSame(2, $calls);
        $this->assertStringContainsString('Cached 2', $refreshed);

        $noCacheCalls = 0;
        $noCacheDir = $this->tempCacheDir . '/disabled';
        mkdir($noCacheDir, 0755, true);
        $noCacheConfig = new Config('nocache-tl', '/gposts', 'https://api.seopul.test', 300, $noCacheDir, null, 0);
        $noCacheClient = new TextlinkClient($noCacheConfig, function () use (&$noCacheCalls): array {
            $noCacheCalls++;
            return [
                'status' => 200,
                'body' => json_encode(['data' => ['text_footer' => '<a>OK</a>']]) ?: '{}',
                'curl_errno' => 0,
            ];
        });

        $noCacheClient->render('footer');
        $noCacheClient->render('footer');
        $this->assertSame(2, $noCacheCalls);
        $this->assertCount(0, array_diff(scandir($noCacheDir) ?: [], ['.', '..']));
    }

    public function testStaleWhileErrorFallbackAnd60sErrorBackoff(): void
    {
        $now = 1700000000;
        $calls = 0;
        $shouldFail = false;

        $config = new Config('stale-key', '/gposts', 'https://api.seopul.test', 300, $this->tempCacheDir, null, 900);
        $client = new TextlinkClient(
            $config,
            function () use (&$calls, &$shouldFail): array {
                $calls++;
                if ($shouldFail) {
                    return ['status' => 503, 'body' => 'Service Unavailable', 'curl_errno' => 0];
                }
                return [
                    'status' => 200,
                    'body' => json_encode([
                        'data' => ['text_footer' => '<a id="s1" href="https://stale.test">Link v' . $calls . '</a>'],
                        'aliases' => [],
                    ]) ?: '{}',
                    'curl_errno' => 0,
                ];
            },
            static function () use (&$now): int {
                return $now;
            }
        );

        $initial = $client->render('footer');
        $this->assertStringContainsString('Link v1', $initial);
        $this->assertSame(1, $calls);

        $now += 901;
        $shouldFail = true;
        $stale1 = $client->render('footer');
        $this->assertSame($initial, $stale1, 'Must serve stale cached HTML when upstream fails');
        $this->assertSame(2, $calls);

        $now += 30;
        $stale2 = $client->render('footer');
        $this->assertSame($initial, $stale2);
        $this->assertSame(2, $calls, 'Must respect 60s error backoff and avoid hammering upstream');

        $now += 31;
        $shouldFail = false;
        $recovered = $client->render('footer');
        $this->assertSame(3, $calls);
        $this->assertStringContainsString('Link v3', $recovered);
    }

    public function testStrictlyFailOpenOnAllErrorsAndNegativeBackoff(): void
    {
        $now = 1700000000;
        $calls = 0;

        $config = new Config('fail-open-key', '/gposts', 'https://api.seopul.test', 300, $this->tempCacheDir, null, 900);

        $timeoutClient = new TextlinkClient(
            $config,
            function () use (&$calls): array {
                $calls++;
                return ['status' => 0, 'body' => '', 'curl_errno' => CURLE_OPERATION_TIMEDOUT];
            },
            static function () use (&$now): int {
                return $now;
            }
        );

        $this->assertSame('', $timeoutClient->render('footer'));
        $this->assertSame('', $timeoutClient->render('footer'));
        $this->assertSame(1, $calls, 'Negative 60s backoff should prevent repeated timeouts');

        $noCacheConfig = new Config('throw-key', '/gposts', 'https://api.seopul.test', 300, $this->tempCacheDir, null, 0);
        $throwingClient = new TextlinkClient($noCacheConfig, function (): array {
            throw new \RuntimeException('Simulated fatal transport error');
        });
        $this->assertSame('', $throwingClient->render('text_header'));

        $badJsonClient = new TextlinkClient($noCacheConfig, fn (): array => [
            'status' => 200,
            'body' => '{not valid json',
            'curl_errno' => 0,
        ]);
        $this->assertSame('', $badJsonClient->render('text_header'));

        $emptyClient = new TextlinkClient($noCacheConfig, fn (): array => [
            'status' => 200,
            'body' => '{}',
            'curl_errno' => 0,
        ]);
        $this->assertSame('', $emptyClient->render('text_footer'));
    }

    public function testDropInHelperFunctionIsStrictlyFailOpen(): void
    {
        require_once __DIR__ . '/../textlink.php';

        $this->assertTrue(function_exists('seopul_textlink'));

        $this->assertSame('', seopul_textlink('footer', ['DOMAIN_KEY' => '']));

        $this->assertSame('', seopul_textlink('footer', [
            'DOMAIN_KEY' => 'some-key',
            'TEXTLINK_BASE_URL' => 'not-a-valid-url',
        ]));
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
