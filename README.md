# SEOPul PHP SDK (`seopul/php-sdk`)

Official zero-dependency PHP 8.0+ SDK for integrating **SEOPul Auto Guest Post**, **Textlinks**, and **Webhooks** into plain PHP websites and shared hosting environments.

## Requirements

- PHP `>= 8.0`
- Extensions: `ext-curl`, `ext-json`

## Installation

### Composer (Recommended)

```bash
composer require seopul/php-sdk
```

### Standalone Release ZIP (No Composer Required)

Download the latest archive from [GitHub Releases](https://github.com/AdPulHQ/seopul-php-sdk/releases/latest) and extract it into your web root:

```bash
curl -fL -o seopul-php-sdk-latest.zip \
  https://github.com/AdPulHQ/seopul-php-sdk/releases/latest/download/seopul-php-sdk-latest.zip
unzip seopul-php-sdk-latest.zip -d /path/to/webroot/
```

## Configuration

Set `DOMAIN_KEY`, `PREFIX_PATH`, and optionally `WEBHOOK_TOKEN` in `seopul-php-sdk/config.php` or via server environment variables (`SEOPUL_DOMAIN_KEY`, `SEOPUL_PREFIX_PATH`, `SEOPUL_WEBHOOK_TOKEN`):

```php
<?php

return [
    'DOMAIN_KEY' => 'your-domain-key',
    'PREFIX_PATH' => '/gposts',
    'API_BASE_URL' => 'https://api.seopul.com',
    'CACHE_TTL' => 300,
    'TEXTLINK_CACHE_TTL' => 900,
    'WEBHOOK_TOKEN' => '',
];
```

## Web Server Routing

### Apache (`.htaccess`)

```apache
RewriteEngine On
CGIPassAuth On
RewriteRule ^gposts(/.*)?$ /seopul-php-sdk/seopul-gpost.php [L,QSA]
```

### Nginx

```nginx
location ^~ /gposts {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/seopul-php-sdk/seopul-gpost.php;
    fastcgi_pass unix:/run/php/php8.2-fpm.sock;
}
```

## Textlinks

```php
<?php
require_once __DIR__ . '/seopul-php-sdk/textlink.php';
echo seopul_textlink('footer');
```

Supported positions: `header`, `footer`, `body`, `breadcrumb`, `sidebar`.

## Webhooks

Configure `WEBHOOK_TOKEN` (or `SEOPUL_WEBHOOK_TOKEN`) and point your SEOPul domain webhook to:

- Unified endpoint: `POST https://yourdomain.com/gposts/_seopul/webhook`
- Standalone Textlink-only endpoint: `POST https://yourdomain.com/seopul-php-sdk/webhook.php`

## Verification

```bash
curl -i -H "X-Domain-Key: YOUR_DOMAIN_KEY" "https://yourdomain.com/gposts/_seopul/health"
```

## Documentation

Full integration documentation is available at [docs.seopul.com/publisher/domain-integration](https://docs.seopul.com/publisher/domain-integration).

## License

MIT
