<?php

declare(strict_types=1);

// PHP notices and warnings go to the log, never into a response body.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Public front controller: routes the MCP endpoint and its OAuth metadata; everything else is 404.
// (Static site files are served by the web server from releases/current/, see .htaccess.)

use ChatCms\App;
use ChatCms\Config;
use ChatCms\Paths;
use Http\Discovery\Psr17Factory;
use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;

$paths = null;

/** Plain-text response straight to the client; used for 404 and 500 where no PSR-7 stack is needed. */
$plain = static function (int $status, string $text): void {
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo $text;
};

try {
    $root = dirname(__DIR__);
    require $root . '/app/vendor/autoload.php';
    $paths = Paths::fromRoot($root);

    $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (!in_array($path, ['/mcp', '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'], true)) {
        $plain(404, 'Not found');
        return;
    }

    // Apache with mod_php can drop the Authorization header from $_SERVER.
    if (!isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if ($auth === null && function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strcasecmp((string) $name, 'Authorization') === 0) {
                    $auth = $value;
                }
            }
        }
        if (is_string($auth) && $auth !== '') {
            $_SERVER['HTTP_AUTHORIZATION'] = $auth;
        }
    }

    $config = Config::fromFile($paths->app . '/config.php');
    $endpoint = App::boot($paths, $config)->mcp(getenv('CHATCMS_DEV_AUTH') === '1');
    $response = $endpoint->handle((new Psr17Factory())->createServerRequestFromGlobals());
    (new SapiEmitter())->emit($response);
} catch (\Throwable $e) {
    if ($paths instanceof Paths) {
        try {
            $dir = $paths->data . '/logs';
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents($dir . '/php-errors.log', json_encode([
                'at' => gmdate('c'),
                'class' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // logging must never throw
        }
    }
    $plain(500, 'Server error');
}
