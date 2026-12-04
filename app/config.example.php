<?php

declare(strict_types=1);

// Copy to app/config.php and edit. app/config.php is not committed.
return [
    // Public origin of the site: https://host (no path, no trailing slash).
    // http://localhost[:port] is allowed for local development.
    'base_url' => 'https://example.com',

    // Enables the first-run setup flow. Keep false in production.
    'allow_setup' => false,

    // How many rendered release folders to keep.
    'retention' => 20,

    // People allowed to use the chat. Roles: 'editor' or 'publisher'.
    'users' => [
        // ['provider' => 'github', 'id' => 1234567, 'name' => 'alice', 'role' => 'publisher'],
    ],

    // Development only: honoured only when the environment variable CHATCMS_DEV_AUTH=1.
    // Static bearer tokens (at least 32 characters each) mapped to a user from 'users' above.
    // 'dev_tokens' => [
    //     'replace-with-a-long-random-string-of-32+chars' => ['provider' => 'github', 'id' => 1234567, 'client' => 'dev'],
    // ],

    // How people sign in to the chat (OAuth). One of:
    // 'signin' => ['provider' => 'github', 'client_id' => '...', 'client_secret' => '...'],
    // 'signin' => [
    //     'provider' => 'oidc',
    //     'discovery_url' => 'https://idp.example.com/.well-known/openid-configuration', // must be https://
    //     'client_id' => '...',
    //     'client_secret' => '...',
    //     'require_verified_email' => true, // default true
    // ],
    // Development only: no upstream login; usable only when the environment variable CHATCMS_DEV_AUTH=1.
    // 'signin' => ['provider' => 'dev'],

    // Uploaded images and PDFs. Every key is optional; these are the defaults.
    // 'media' => [
    //     'max_bytes' => 10000000,          // also capped by PHP post_max_size / upload_max_filesize
    //     'max_pixels' => 25000000,         // also capped by PHP memory_limit
    //     'variant_widths' => [800, 1600],  // 1 to 4 distinct widths, 100 to 4000
    //     'allow_http_import' => false,     // allow import_media_from_url over plain http://
    // ],

    // Extra origins the live site may load images, styles and other resources from (Content-Security-Policy).
    // https://host[:port] in lower case, no path. Default: none.
    // 'csp_origins' => ['https://cdn.example.com'],

    // Reverse proxies (IP addresses or CIDR ranges) whose X-Forwarded-* headers are trusted. Default: none.
    // 'trusted_proxies' => ['10.0.0.0/8'],

    // A backup export includes public_html/media/ only while it is smaller than this many bytes.
    // 'export_max_media_bytes' => 200000000,
];
