<?php

declare(strict_types=1);

namespace Seopul\PhpSdk\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Seopul\PhpSdk\Config;

final class ConfigTest extends TestCase
{
    public function testVersionAndPlatformConstantsMatchManifests(): void
    {
        $this->assertSame('0.3.0', Config::VERSION);
        $this->assertSame('php', Config::PLATFORM);

        $versionFile = trim((string) file_get_contents(__DIR__ . '/../VERSION'));
        $this->assertSame(Config::VERSION, $versionFile);

        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);
        $this->assertIsArray($composer);
        $this->assertSame('seopul/php-sdk', $composer['name'] ?? null);
        $this->assertArrayNotHasKey('version', $composer);
    }

    public function testPrefixPathNormalization(): void
    {
        $this->assertSame('/gposts', Config::normalizePrefixPath('gposts'));
        $this->assertSame('/gposts', Config::normalizePrefixPath('/gposts/'));
        $this->assertSame('/gposts', Config::normalizePrefixPath('///gposts///'));
        $this->assertSame('/blog/guest-posts', Config::normalizePrefixPath('blog/guest-posts/'));
    }

    public function testPrefixPathRejectsEmptyAndRoot(): void
    {
        foreach (['', '   ', '/', '///', '/gposts/../admin', '/gposts?foo=1'] as $invalid) {
            try {
                Config::normalizePrefixPath($invalid);
                $this->fail("Expected InvalidArgumentException for prefix: {$invalid}");
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function testRequiresNonEmptyDomainKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Config('   ', '/gposts');
    }

    public function testFromArrayWithDefaults(): void
    {
        $config = Config::fromArray([
            'DOMAIN_KEY' => 'key-123',
            'PREFIX_PATH' => 'gposts/',
        ]);

        $this->assertSame('key-123', $config->getDomainKey());
        $this->assertSame('/gposts', $config->getPrefixPath());
        $this->assertSame('https://api.seopul.com', $config->getApiBaseUrl());
        $this->assertSame(300, $config->getCacheTtl());
        $this->assertSame('https://api.seopul.com', $config->getTextlinkBaseUrl());
        $this->assertSame(900, $config->getTextlinkCacheTtl());
        $this->assertSame(1.5, $config->getTextlinkConnectTimeout());
        $this->assertSame(3.0, $config->getTextlinkTimeout());
        $this->assertSame('', $config->getWebhookToken());
        $this->assertNull($config->getOnWebhook());
    }

    public function testTextlinkOptionalConfigOverridesAndDefaults(): void
    {

        $inherited = Config::fromArray([
            'domain_key' => 'key-123',
            'prefix_path' => '/gposts',
            'api_base_url' => 'https://staging.seopul.test/',
        ]);
        $this->assertSame('https://staging.seopul.test', $inherited->getTextlinkBaseUrl());

        $custom = Config::fromArray([
            'domain_key' => 'key-123',
            'prefix_path' => '/gposts',
            'api_base_url' => 'https://api.seopul.test',
            'textlink_base_url' => 'https://cdn.seopul.test/',
            'textlink_cache_ttl' => 0,
            'textlink_connect_timeout' => 2.25,
            'textlink_timeout' => 4.5,
        ]);
        $this->assertSame('https://cdn.seopul.test', $custom->getTextlinkBaseUrl());
        $this->assertSame(0, $custom->getTextlinkCacheTtl());
        $this->assertSame(2.25, $custom->getTextlinkConnectTimeout());
        $this->assertSame(4.5, $custom->getTextlinkTimeout());
    }

    public function testFromFileLoadsTwoFieldConfig(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'seopul_cfg_');
        $this->assertNotFalse($tmp);

        file_put_contents(
            $tmp,
            "<?php\nreturn ['DOMAIN_KEY' => 'file-key', 'PREFIX_PATH' => '/articles/', 'CACHE_TTL' => 0];\n"
        );

        try {
            $config = Config::fromFile($tmp);
            $this->assertSame('file-key', $config->getDomainKey());
            $this->assertSame('/articles', $config->getPrefixPath());
            $this->assertSame(0, $config->getCacheTtl());
        } finally {
            @unlink($tmp);
        }
    }

    public function testWebhookTokenAndOnWebhookResolutionAcrossCasesEnvAndConstants(): void
    {
        $callback = static function (array $event): void {
        };

        $direct = new Config(
            'key-123',
            '/gposts',
            Config::DEFAULT_API_BASE_URL,
            Config::DEFAULT_CACHE_TTL,
            null,
            null,
            Config::DEFAULT_TEXTLINK_CACHE_TTL,
            Config::DEFAULT_TEXTLINK_CONNECT_TIMEOUT,
            Config::DEFAULT_TEXTLINK_TIMEOUT,
            '  secret-token-abc  ',
            $callback
        );
        $this->assertSame('secret-token-abc', $direct->getWebhookToken());
        $this->assertSame($callback, $direct->getOnWebhook());

        $upper = Config::fromArray([
            'DOMAIN_KEY' => 'k1',
            'PREFIX_PATH' => '/gposts',
            'WEBHOOK_TOKEN' => '  tok-upper  ',
            'ON_WEBHOOK' => $callback,
        ]);
        $this->assertSame('tok-upper', $upper->getWebhookToken());
        $this->assertSame($callback, $upper->getOnWebhook());

        $snake = Config::fromArray([
            'domain_key' => 'k2',
            'prefix_path' => '/gposts',
            'webhook_token' => 'tok-snake',
            'on_webhook' => $callback,
        ]);
        $this->assertSame('tok-snake', $snake->getWebhookToken());
        $this->assertSame($callback, $snake->getOnWebhook());

        $camel = Config::fromArray([
            'domainKey' => 'k3',
            'prefixPath' => '/gposts',
            'webhookToken' => 'tok-camel',
            'onWebhook' => 'not-a-callable-string-xyz',
        ]);
        $this->assertSame('tok-camel', $camel->getWebhookToken());
        $this->assertNull($camel->getOnWebhook());

        $prevToken = getenv('SEOPUL_WEBHOOK_TOKEN');
        putenv('SEOPUL_WEBHOOK_TOKEN=env-webhook-token-xyz');
        try {
            $fromEnv = Config::fromArray([
                'DOMAIN_KEY' => 'k4',
                'PREFIX_PATH' => '/gposts',
            ]);
            $this->assertSame('env-webhook-token-xyz', $fromEnv->getWebhookToken());
        } finally {
            if ($prevToken === false) {
                putenv('SEOPUL_WEBHOOK_TOKEN');
            } else {
                putenv('SEOPUL_WEBHOOK_TOKEN=' . $prevToken);
            }
        }

        if (!defined('SEOPUL_WEBHOOK_TOKEN')) {
            $constFile = tempnam(sys_get_temp_dir(), 'seopul_const_');
            $this->assertNotFalse($constFile);
            file_put_contents(
                $constFile,
                "<?php\ndefine('SEOPUL_DOMAIN_KEY', 'const-domain');\ndefine('SEOPUL_PREFIX_PATH', '/news');\ndefine('SEOPUL_WEBHOOK_TOKEN', 'const-webhook-tok');\nreturn true;\n"
            );
            try {
                $fromConst = Config::fromFile($constFile);
                $this->assertSame('const-domain', $fromConst->getDomainKey());
                $this->assertSame('/news', $fromConst->getPrefixPath());
                $this->assertSame('const-webhook-tok', $fromConst->getWebhookToken());
            } finally {
                @unlink($constFile);
            }
        }
    }
}
