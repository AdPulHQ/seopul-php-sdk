<?php

declare(strict_types=1);

namespace Seopul\PhpSdk\Tests;

use PHPUnit\Framework\TestCase;
use Seopul\PhpSdk\Renderer;

final class RendererTest extends TestCase
{
    private Renderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new Renderer();
    }

    public function testDetailRendersTitleMetaH1EscapedAndBodyVerbatim(): void
    {
        $payload = [
            'mode' => 'detail',
            'site' => [
                'site_title' => 'Publisher <Blog>',
                'lang_code' => 'en',
            ],
            'content' => [
                'title' => 'SEO Guide & "Best" <Practices>',
                'description' => 'Learn <SEO> & "ranking" tips',
                'body' => '<div class="google-doc-content"><h2>Intro</h2><p>Exact body content with <a href="https://example.com">link</a>.</p></div>',
                'created_at' => '2026-12-07',
            ],
            'related' => [
                ['title' => 'Related <Post>', 'slug' => 'related-post'],
            ],
        ];

        $html = $this->renderer->renderDetail($payload, '/gposts');

        $this->assertStringContainsString('<title>SEO Guide &amp; &quot;Best&quot; &lt;Practices&gt;</title>', $html);
        $this->assertStringContainsString('<h1>SEO Guide &amp; &quot;Best&quot; &lt;Practices&gt;</h1>', $html);
        $this->assertStringContainsString('<meta name="description" content="Learn &lt;SEO&gt; &amp; &quot;ranking&quot; tips">', $html);

        $this->assertStringContainsString($payload['content']['body'], $html);

        $this->assertStringContainsString('Related &lt;Post&gt;', $html);
        $this->assertStringContainsString('href="/gposts/related-post"', $html);
    }

    public function testSampleModeHandlesNullBodyCleanlyWithoutWarnings(): void
    {
        $payload = [
            'mode' => 'sample',
            'site' => [
                'site_title' => 'My Site',
                'lang_code' => 'en',
            ],
            'content' => [
                'title' => 'Welcome to Your Guest Post Platform',
                'description' => 'Sample description',
                'body' => null,
            ],
        ];

        $html = $this->renderer->renderDetail($payload, '/gposts');

        $this->assertStringContainsString('<title>Welcome to Your Guest Post Platform</title>', $html);
        $this->assertStringContainsString('<h1>Welcome to Your Guest Post Platform</h1>', $html);
        $this->assertStringContainsString('Connection verified', $html);
        $this->assertStringContainsString('href="/gposts"', $html);
    }

    public function testListEscapesKeywordToPreventReflectedXss(): void
    {
        $payload = [
            'mode' => 'list',
            'site' => ['site_title' => 'News', 'lang_code' => 'en'],
            'items' => [
                ['title' => 'First Article', 'description' => 'Desc', 'slug' => 'first-article'],
            ],
            'pagination' => ['page' => 1, 'total_pages' => 2],
        ];

        $xss = '"><script>alert(1)</script>';
        $html = $this->renderer->renderList($payload, '/gposts', 1, 'desc', $xss);

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('href="/gposts/first-article"', $html);
        $this->assertStringContainsString('Page 1 of 2', $html);
    }

    public function testNotFoundPage(): void
    {
        $html = $this->renderer->renderNotFound('/gposts');
        $this->assertStringContainsString('404', $html);
        $this->assertStringContainsString('href="/gposts"', $html);
    }
}
