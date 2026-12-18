# Changelog

All notable changes to `seopul/php-sdk` are documented in this file.

## [0.3.0]

### Added
- Standalone and Composer-installable PHP 8.0+ SDK for Auto Guest Post, Textlinks, and Webhooks.
- Zero-dependency cURL client with optional file-based caching and fail-open stale-while-error fallback.
- Authenticated health check (`GET {prefix}/_seopul/health`) and webhook invalidation (`POST {prefix}/_seopul/webhook` and standalone `webhook.php`).
- Apache `.htaccess` and Nginx rewrite configuration examples.
