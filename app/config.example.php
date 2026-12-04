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
];
