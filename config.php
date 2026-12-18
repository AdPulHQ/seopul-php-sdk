<?php

declare(strict_types=1);

return [

    'DOMAIN_KEY' => getenv('SEOPUL_DOMAIN_KEY') !== false ? (string) getenv('SEOPUL_DOMAIN_KEY') : '',
    'PREFIX_PATH' => getenv('SEOPUL_PREFIX_PATH') !== false ? (string) getenv('SEOPUL_PREFIX_PATH') : '/gposts',

    'API_BASE_URL' => getenv('SEOPUL_API_BASE_URL') !== false ? (string) getenv('SEOPUL_API_BASE_URL') : 'https://api.seopul.com',
    'CACHE_TTL' => getenv('SEOPUL_CACHE_TTL') !== false ? (int) getenv('SEOPUL_CACHE_TTL') : 300,

    'TEXTLINK_BASE_URL' => getenv('SEOPUL_TEXTLINK_BASE_URL') !== false ? (string) getenv('SEOPUL_TEXTLINK_BASE_URL') : '',
    'TEXTLINK_CACHE_TTL' => getenv('SEOPUL_TEXTLINK_CACHE_TTL') !== false ? (int) getenv('SEOPUL_TEXTLINK_CACHE_TTL') : 900,
    'TEXTLINK_CONNECT_TIMEOUT' => getenv('SEOPUL_TEXTLINK_CONNECT_TIMEOUT') !== false ? (float) getenv('SEOPUL_TEXTLINK_CONNECT_TIMEOUT') : 1.5,
    'TEXTLINK_TIMEOUT' => getenv('SEOPUL_TEXTLINK_TIMEOUT') !== false ? (float) getenv('SEOPUL_TEXTLINK_TIMEOUT') : 3.0,

    'WEBHOOK_TOKEN' => getenv('SEOPUL_WEBHOOK_TOKEN') !== false ? (string) getenv('SEOPUL_WEBHOOK_TOKEN') : '',

];
