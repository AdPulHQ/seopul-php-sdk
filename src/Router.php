<?php

declare(strict_types=1);

namespace Seopul\PhpSdk;

final class Router
{
    public const WEBHOOK_MAX_BODY_BYTES = 65536;

    public const WEBHOOK_CACHE_CLEAR_ACTIONS = [
        'create',
        'update',
        'delete',
        'renew',
        'expire',
        'schedule',
        'cancelled',
        'rejected',
        'end_time',
        'start_time',
        'rejected_gp_content',
    ];

    private Config $config;
    private Client $client;
    private Renderer $renderer;
    private TextlinkClient $textlinkClient;

    public function __construct(
        Config $config,
        ?Client $client = null,
        ?Renderer $renderer = null,
        ?TextlinkClient $textlinkClient = null
    ) {
        $this->config = $config;
        $this->client = $client ?? new Client($config);
        $this->renderer = $renderer ?? new Renderer();
        $this->textlinkClient = $textlinkClient ?? new TextlinkClient($config);
    }

    public function matches(string $requestUri): bool
    {
        $path = $this->extractPath($requestUri);
        $prefix = $this->config->getPrefixPath();

        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }

    public function handle(array $server, array $query = [], ?array $headers = null, ?string $rawBody = null): ?Response
    {
        $requestUri = (string) ($server['REQUEST_URI'] ?? '/');
        if (!$this->matches($requestUri)) {
            return null;
        }

        $path = $this->extractPath($requestUri);
        $prefix = $this->config->getPrefixPath();
        $relative = substr($path, strlen($prefix));

        if ($relative === '/_seopul/webhook' || $relative === '/_seopul/webhook/') {
            return $this->handleWebhook($server, $headers, $rawBody);
        }

        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET' && $method !== 'HEAD') {
            return $this->jsonResponse(
                405,
                ['error' => 'Method Not Allowed'],
                ['Allow' => 'GET, HEAD']
            );
        }

        if ($relative === '/_seopul/health' || $relative === '/_seopul/health/') {
            return $this->handleHealthCheck($server, $headers);
        }

        if ($relative === '/_seopul' || str_starts_with($relative, '/_seopul/')) {
            return $this->htmlResponse(404, $this->renderer->renderNotFound($prefix));
        }

        if ($relative === '' || $relative === '/') {
            return $this->handleList($query);
        }

        $trimmed = trim($relative, '/');
        if ($trimmed === '' || strpos($trimmed, '/') !== false) {
            return $this->htmlResponse(404, $this->renderer->renderNotFound($prefix));
        }

        $decodedSlug = rawurldecode($trimmed);
        return $this->handleDetail($decodedSlug);
    }

    public function handleWebhook(array $server, ?array $headers = null, ?string $rawBody = null): Response
    {
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'POST') {
            return $this->jsonResponse(
                405,
                [
                    'ok' => false,
                    'success' => false,
                    'error' => 'Method Not Allowed',
                ],
                ['Allow' => 'POST']
            );
        }

        $configuredToken = $this->config->getWebhookToken();
        if ($configuredToken === '') {
            return $this->jsonResponse(403, [
                'ok' => false,
                'success' => false,
                'error' => 'Webhook not configured',
            ]);
        }

        $providedToken = $this->extractHeader($server, $headers, 'X-Token');
        if (
            $providedToken === null
            || $providedToken === ''
            || !hash_equals($configuredToken, $providedToken)
        ) {
            return $this->jsonResponse(401, [
                'ok' => false,
                'success' => false,
                'error' => 'Unauthorized',
            ]);
        }

        if ($rawBody === null) {
            if (
                isset($server['CONTENT_LENGTH'])
                && is_numeric($server['CONTENT_LENGTH'])
                && (int) $server['CONTENT_LENGTH'] > self::WEBHOOK_MAX_BODY_BYTES
            ) {
                return $this->jsonResponse(413, [
                    'ok' => false,
                    'success' => false,
                    'error' => 'Payload too large',
                ]);
            }

            $read = @file_get_contents('php://input', false, null, 0, self::WEBHOOK_MAX_BODY_BYTES + 1);
            $rawBody = is_string($read) ? $read : '';
        }

        if (strlen($rawBody) > self::WEBHOOK_MAX_BODY_BYTES) {
            return $this->jsonResponse(413, [
                'ok' => false,
                'success' => false,
                'error' => 'Payload too large',
            ]);
        }

        $decodedObj = json_decode($rawBody, false);
        if (!($decodedObj instanceof \stdClass)) {
            return $this->jsonResponse(400, [
                'ok' => false,
                'success' => false,
                'error' => 'Invalid JSON payload',
            ]);
        }

        $decodedAssoc = json_decode($rawBody, true);
        if (!is_array($decodedAssoc)) {
            return $this->jsonResponse(400, [
                'ok' => false,
                'success' => false,
                'error' => 'Invalid JSON payload',
            ]);
        }

        $payload = $decodedAssoc;
        $rawType = $payload['type'] ?? '';
        $type = is_scalar($rawType) ? strtolower(trim((string) $rawType)) : '';

        $rawAction = $payload['action'] ?? '';
        $action = is_scalar($rawAction) ? strtolower(trim((string) $rawAction)) : '';

        $isClearAction = in_array($action, self::WEBHOOK_CACHE_CLEAR_ACTIONS, true);
        $scope = 'none';
        $invalidated = false;

        if ($isClearAction && $type === 'textlink') {
            $this->textlinkClient->invalidateCache();
            $scope = 'textlink';
            $invalidated = true;
        } elseif ($isClearAction && $type === 'gp') {
            $this->client->invalidateCache();
            $scope = 'gp';
            $invalidated = true;
        }

        $onWebhook = $this->config->getOnWebhook();
        if ($onWebhook !== null) {
            $event = [
                'type' => $type,
                'action' => $action,
                'scope' => $scope,
                'invalidated' => $invalidated,
                'payload' => $payload,
            ];
            try {
                $onWebhook($event);
            } catch (\Throwable $e) {

            }
        }

        return $this->jsonResponse(200, [
            'ok' => true,
            'success' => true,
            'type' => $type,
            'action' => $action,
            'scope' => $scope,
            'invalidated' => $invalidated,
            'message' => 'Webhook received.',
        ]);
    }

    private function handleHealthCheck(array $server, ?array $headers = null): Response
    {
        $providedKey = $this->extractHeader($server, $headers, 'X-Domain-Key');

        if (
            $providedKey === null
            || $providedKey === ''
            || !hash_equals($this->config->getDomainKey(), $providedKey)
        ) {
            return $this->jsonResponse(401, ['error' => 'Unauthorized']);
        }

        return $this->jsonResponse(200, [
            'status' => 'ok',
            'plugin' => Config::PLATFORM,
            'version' => Config::VERSION,
            'prefix_path' => $this->config->getPrefixPath(),
            'capabilities' => ['guest_post', 'textlink', 'webhook'],
        ]);
    }

    private function handleList(array $query): Response
    {
        $prefix = $this->config->getPrefixPath();

        $page = 1;
        if (isset($query['page']) && is_scalar($query['page'])) {
            $rawPage = trim((string) $query['page']);
            if (ctype_digit($rawPage) && (int) $rawPage >= 1) {
                $page = (int) $rawPage;
            }
        }

        $orderType = null;
        if (isset($query['order_type']) && is_scalar($query['order_type'])) {
            $candidate = strtolower(trim((string) $query['order_type']));
            if ($candidate === 'asc' || $candidate === 'desc') {
                $orderType = $candidate;
            }
        }

        $keyword = null;
        if (isset($query['keyword']) && is_scalar($query['keyword'])) {
            $cleaned = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', (string) $query['keyword']));
            if ($cleaned !== '') {
                $keyword = substr($cleaned, 0, 200);
            }
        }

        $result = $this->client->fetchList($page, $orderType, $keyword);
        $status = $result['status'];

        if ($status === 200 && is_array($result['data'])) {
            return $this->htmlResponse(
                200,
                $this->renderer->renderList($result['data'], $prefix, $page, $orderType, $keyword)
            );
        }

        if ($status === 404) {
            return $this->htmlResponse(404, $this->renderer->renderNotFound($prefix));
        }

        $errorCode = $status === 503 ? 503 : 502;
        return $this->htmlResponse($errorCode, $this->renderer->renderError($errorCode));
    }

    private function handleDetail(string $slug): Response
    {
        $prefix = $this->config->getPrefixPath();
        $sanitized = Client::sanitizeSlug($slug);
        if ($sanitized === '') {
            return $this->htmlResponse(404, $this->renderer->renderNotFound($prefix));
        }

        $result = $this->client->fetchDetail($sanitized);
        $status = $result['status'];

        if ($status === 200 && is_array($result['data'])) {
            return $this->htmlResponse(
                200,
                $this->renderer->renderDetail($result['data'], $prefix)
            );
        }

        if ($status === 404) {
            return $this->htmlResponse(404, $this->renderer->renderNotFound($prefix));
        }

        $errorCode = $status === 503 ? 503 : 502;
        return $this->htmlResponse($errorCode, $this->renderer->renderError($errorCode));
    }

    private function extractHeader(array $server, ?array $headers, string $headerName): ?string
    {
        $upperKey = strtoupper(str_replace('-', '_', $headerName));
        foreach (['HTTP_' . $upperKey, 'REDIRECT_HTTP_' . $upperKey] as $serverKey) {
            if (isset($server[$serverKey]) && is_string($server[$serverKey])) {
                $val = trim($server[$serverKey]);
                if ($val !== '') {
                    return $val;
                }
            }
        }

        $headerList = $headers;
        if ($headerList === null && function_exists('getallheaders')) {
            $fetched = getallheaders();
            $headerList = is_array($fetched) ? $fetched : [];
        }

        $target = strtolower($headerName);
        if (is_array($headerList)) {
            foreach ($headerList as $name => $value) {
                if (is_string($name) && strtolower($name) === $target && is_scalar($value)) {
                    $val = trim((string) $value);
                    if ($val !== '') {
                        return $val;
                    }
                }
            }
        }

        return null;
    }

    private function jsonResponse(int $statusCode, array $payload, array $extraHeaders = []): Response
    {
        $headers = array_merge([
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
        ], $extraHeaders);

        return new Response(
            $statusCode,
            json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}',
            $headers
        );
    }

    private function extractPath(string $requestUri): string
    {
        $parsed = parse_url($requestUri, PHP_URL_PATH);
        if (!is_string($parsed) || $parsed === '') {
            return '/';
        }

        return $parsed;
    }

    private function htmlResponse(int $statusCode, string $html): Response
    {
        return new Response($statusCode, $html, [
            'Content-Type' => 'text/html; charset=utf-8',
        ]);
    }
}
