<?php

declare(strict_types=1);

// Copy to app/config.php and edit. app/config.php is not committed. Every key but base_url is optional; README.md
// ("Configuration") explains each one.
return [
    // Public origin of the site: https://host (no path, no trailing slash).
    // http://localhost[:port] is allowed for local development.
    'base_url' => 'https://example.com',

    // Enables the first-run setup at {base_url}/setup (only while nothing is installed). Set it back to false after
    // installing.
    'allow_setup' => false,

    // How many rendered release folders to keep (older ones are removed by the clean-up; the history in data/ stays).
    'retention' => 20,

    // The site's time zone, for dates in templates and the daily re-render. Default: the host's PHP time zone.
    // 'timezone' => 'Europe/Prague',

    // Render the live site again once a day, so lists by date stay current. Needs a call of /_tick every hour, see
    // "Daily re-render" in docs/operating.md.
    // 'daily_rerender' => true,

    // People allowed to use the chat and the preview (the allow-list). Removing someone here cuts their access at once.
    // provider: 'github' (numeric account id) or 'oidc' (the sub claim). Roles: 'editor' edits the draft;
    // 'publisher' also publishes, rolls back, purges media, makes backups and runs site_health; 'admin' can do
    // everything a publisher can.
    'users' => [
        // ['provider' => 'github', 'id' => 1234567, 'name' => 'alice', 'role' => 'admin'],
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
    // Either provider also takes, inside 'signin':
    //     // Only domains whose mailboxes your organisation manages, and only with a sign-in app restricted to your
    //     // organisation (Entra: single-tenant). People added from the chat with such an address are let in on first
    //     // sign-in.
    //     'trusted_email_domains' => ['example.com'],
    // Development only: no upstream login; usable only when the environment variable CHATCMS_DEV_AUTH=1.
    // 'signin' => ['provider' => 'dev'],

    // Uploaded images and files. Every key is optional; these are the defaults.
    // 'media' => [
    //     'max_bytes' => 10000000,          // also capped by PHP post_max_size / upload_max_filesize (with S3 too)
    //     'max_pixels' => 25000000,         // also capped by PHP memory_limit
    //     'variant_widths' => [800, 1600],  // 1 to 4 distinct widths, 100 to 4000
    //     'allow_http_import' => false,     // allow import_media_from_url over plain http://
    //     'types' => ['jpeg', 'png', 'webp', 'gif', 'pdf'],  // accepted file types; see docs/media.md
    //     // 'download_extensions' => ['ifc', 'dwg'],  // unchecked downloads; see docs/media.md
    //     // Keep the media in an S3 bucket instead of on the disk; see docs/media.md and docs/configuration.md.
    //     // 'storage' => [
    //     //     'driver' => 's3',                  // 's3', or 'local' = configured, not switched (for cms media push)
    //     //     'access' => 'server',              // 'server': only the web server reaches the bucket
    //     //                                        // 'direct': browsers send files into the bucket (needs public_url)
    //     //     'endpoint' => 'https://s3.example.com',  // https://host[:port], no path
    //     //     'region' => 'us-east-1',
    //     //     'bucket' => 'my-site-media',       // must exist
    //     //     'access_key' => getenv('CHATCMS_S3_ACCESS_KEY'),
    //     //     'secret_key' => getenv('CHATCMS_S3_SECRET_KEY'),
    //     //     'public_url' => 'https://cdn.example.com',  // server: optional CDN in front of the site
    //     //                                        // direct: required, the bucket's public address with the prefix
    //     //     'private_bucket' => 'my-site-private',  // direct only: holds incoming/ and files/ (must stay private)
    //     //     'prefix' => '',                    // optional, e.g. 'sites/blog/'
    //     //     'path_style' => false,             // true for services that want the bucket in the path
    //     // ],
    // ],

    // Extra origins the live site may load images, styles and other resources from (Content-Security-Policy).
    // https://host[:port] in lower case, no path. Default: none.
    // 'csp_origins' => ['https://cdn.example.com'],

    // Reverse proxies (IP addresses or CIDR ranges) whose X-Forwarded-For header gives the client IP for rate limits.
    // Default: none.
    // 'trusted_proxies' => ['10.0.0.0/8'],

    // A backup (export_site, cms backup) includes public_html/media/ only while it is at most this many bytes.
    // 'export_max_media_bytes' => 200000000,
];
