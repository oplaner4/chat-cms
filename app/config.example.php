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
];
