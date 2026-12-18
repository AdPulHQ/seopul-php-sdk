<?php

declare(strict_types=1);

namespace Seopul\PhpSdk;

final class Renderer
{
    public static function escape(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function renderDetail(array $payload, string $prefixPath): string
    {
        $site = is_array($payload['site'] ?? null) ? $payload['site'] : [];
        $content = is_array($payload['content'] ?? null) ? $payload['content'] : [];
        $related = is_array($payload['related'] ?? null) ? $payload['related'] : [];
        $mode = (string) ($payload['mode'] ?? 'detail');

        $lang = self::escape((string) ($site['lang_code'] ?? 'en'));
        $siteTitle = self::escape((string) ($site['site_title'] ?? 'Guest Posts'));
        $title = self::escape((string) ($content['title'] ?? $siteTitle));
        $description = trim((string) ($content['description'] ?? ''));
        $metaDescription = $description !== ''
            ? "\n    <meta name=\"description\" content=\"" . self::escape($description) . '">'
            : '';

        $body = $content['body'] ?? null;
        $isSample = ($mode === 'sample' || $body === null);

        $prefixEsc = self::escape($prefixPath);
        $createdAt = trim((string) ($content['created_at'] ?? ''));
        $metaDateHtml = $createdAt !== ''
            ? '<p class="seopul-meta"><time>' . self::escape($createdAt) . '</time></p>'
            : '';

        if ($isSample) {
            $bodyHtml = '<div class="seopul-sample">'
                . '<p>Connection verified. Your SEOPul Auto Guest Post plugin is active and ready to publish articles under <code>' . $prefixEsc . '</code>.</p>'
                . '<p><a href="' . $prefixEsc . '">View guest posts</a></p>'
                . '</div>';
        } else {

            $bodyHtml = '<div class="seopul-content">' . (string) $body . '</div>';
        }

        $relatedHtml = '';
        if (!$isSample && count($related) > 0) {
            $itemsHtml = '';
            foreach ($related as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $relTitle = self::escape((string) ($item['title'] ?? ''));
                $relSlug = trim((string) ($item['slug'] ?? ''));
                if ($relTitle === '' || $relSlug === '') {
                    continue;
                }
                $relHref = self::escape($prefixPath . '/' . rawurlencode($relSlug));
                $itemsHtml .= '<li><a href="' . $relHref . '">' . $relTitle . '</a></li>';
            }
            if ($itemsHtml !== '') {
                $relatedHtml = '<aside class="seopul-related"><h2>Related Articles</h2><ul>' . $itemsHtml . '</ul></aside>';
            }
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$title}</title>{$metaDescription}
</head>
<body>
    <header class="seopul-header">
        <nav><a href="{$prefixEsc}">{$siteTitle}</a></nav>
    </header>
    <main class="seopul-main">
        <article class="seopul-article">
            <h1>{$title}</h1>
            {$metaDateHtml}
            {$bodyHtml}
        </article>
        {$relatedHtml}
    </main>
</body>
</html>
HTML;
    }

    public function renderList(
        array $payload,
        string $prefixPath,
        int $page = 1,
        ?string $orderType = null,
        ?string $keyword = null
    ): string {
        $site = is_array($payload['site'] ?? null) ? $payload['site'] : [];
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $pagination = is_array($payload['pagination'] ?? null) ? $payload['pagination'] : [];

        $lang = self::escape((string) ($site['lang_code'] ?? 'en'));
        $siteTitle = self::escape((string) ($site['site_title'] ?? 'Guest Posts'));
        $siteDesc = trim((string) ($site['description'] ?? ''));
        $metaDescription = $siteDesc !== ''
            ? "\n    <meta name=\"description\" content=\"" . self::escape($siteDesc) . '">'
            : '';

        $prefixEsc = self::escape($prefixPath);
        $keywordEsc = self::escape($keyword ?? '');
        $orderTypeNorm = ($orderType !== null && in_array(strtolower($orderType), ['asc', 'desc'], true))
            ? strtolower($orderType)
            : '';

        $listHtml = '';
        if (count($items) === 0) {
            $listHtml = '<p class="seopul-empty">No guest posts found.</p>';
        } else {
            $cards = '';
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $itemTitle = self::escape((string) ($item['title'] ?? 'Untitled'));
                $itemDesc = self::escape((string) ($item['description'] ?? ''));
                $itemSlug = trim((string) ($item['slug'] ?? ''));
                $itemDate = self::escape((string) ($item['created_at'] ?? ''));
                $itemHref = $itemSlug !== ''
                    ? self::escape($prefixPath . '/' . rawurlencode($itemSlug))
                    : $prefixEsc;

                $cards .= '<article class="seopul-card">';
                $cards .= '<h2><a href="' . $itemHref . '">' . $itemTitle . '</a></h2>';
                if ($itemDesc !== '') {
                    $cards .= '<p>' . $itemDesc . '</p>';
                }
                if ($itemDate !== '') {
                    $cards .= '<time>' . $itemDate . '</time>';
                }
                $cards .= '</article>';
            }
            $listHtml = '<section class="seopul-list">' . $cards . '</section>';
        }

        $currentPage = max(1, (int) ($pagination['page'] ?? $page));
        $totalPages = max(1, (int) ($pagination['total_pages'] ?? $currentPage));
        $paginationHtml = $this->renderPagination($prefixPath, $currentPage, $totalPages, $orderTypeNorm, $keyword ?? '');

        $descSelected = $orderTypeNorm === 'desc' ? ' selected' : '';
        $ascSelected = $orderTypeNorm === 'asc' ? ' selected' : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$siteTitle}</title>{$metaDescription}
</head>
<body>
    <header class="seopul-header">
        <h1><a href="{$prefixEsc}">{$siteTitle}</a></h1>
    </header>
    <main class="seopul-main">
        <form class="seopul-search" method="get" action="{$prefixEsc}">
            <input type="search" name="keyword" value="{$keywordEsc}" placeholder="Search articles...">
            <select name="order_type">
                <option value="desc"{$descSelected}>Newest</option>
                <option value="asc"{$ascSelected}>Oldest</option>
            </select>
            <button type="submit">Search</button>
        </form>
        {$listHtml}
        {$paginationHtml}
    </main>
</body>
</html>
HTML;
    }

    public function renderNotFound(string $prefixPath): string
    {
        $prefixEsc = self::escape($prefixPath);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>404 Not Found</title>
</head>
<body>
    <main class="seopul-not-found">
        <h1>404 - Page Not Found</h1>
        <p>The requested guest post could not be found.</p>
        <p><a href="{$prefixEsc}">Back to articles</a></p>
    </main>
</body>
</html>
HTML;
    }

    public function renderError(int $statusCode = 502): string
    {
        $code = ($statusCode >= 500 && $statusCode < 600) ? $statusCode : 502;

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Service Unavailable</title>
</head>
<body>
    <main class="seopul-error">
        <h1>{$code} - Service Temporarily Unavailable</h1>
        <p>Please try again in a few moments.</p>
    </main>
</body>
</html>
HTML;
    }

    private function renderPagination(
        string $prefixPath,
        int $currentPage,
        int $totalPages,
        string $orderType,
        string $keyword
    ): string {
        if ($totalPages <= 1 && $currentPage <= 1) {
            return '';
        }

        $links = '';
        if ($currentPage > 1) {
            $prevUrl = $this->buildListUrl($prefixPath, $currentPage - 1, $orderType, $keyword);
            $links .= '<a class="seopul-prev" href="' . self::escape($prevUrl) . '">Previous</a>';
        }
        $links .= '<span class="seopul-page-info">Page ' . $currentPage . ' of ' . $totalPages . '</span>';
        if ($currentPage < $totalPages) {
            $nextUrl = $this->buildListUrl($prefixPath, $currentPage + 1, $orderType, $keyword);
            $links .= '<a class="seopul-next" href="' . self::escape($nextUrl) . '">Next</a>';
        }

        return '<nav class="seopul-pagination">' . $links . '</nav>';
    }

    private function buildListUrl(string $prefixPath, int $page, string $orderType, string $keyword): string
    {
        $params = ['page' => (string) $page];
        if ($orderType !== '') {
            $params['order_type'] = $orderType;
        }
        if (trim($keyword) !== '') {
            $params['keyword'] = trim($keyword);
        }

        return $prefixPath . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
