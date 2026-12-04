<?php

declare(strict_types=1);

// PHP notices and warnings go to the log, never into a response body.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Public front controller: every request it receives goes through the Router: the MCP endpoint and its
// protected-resource metadata, the one-time upload links (/upload), and (with a 'signin' section in
// config.php) the OAuth server, the browser sign-in and the draft preview. Anything else is 404. (Static site
// files are served by the web server from releases/current/ and media/, see .htaccess.)

use ChatCms\App;
use ChatCms\Auth\AuthApp;
use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Http\Html;
use ChatCms\Auth\Http\Router;
use ChatCms\Config;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\UploadController;
use ChatCms\Media\UploadTickets;
use ChatCms\Paths;
use Http\Discovery\Psr17Factory;
use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;

$paths = null;

/** Plain-text response straight to the client; used for the 500 where no PSR-7 stack may exist. */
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
    $devAuth = getenv('CHATCMS_DEV_AUTH') === '1';
    $app = App::boot($paths, $config);

    $router = new Router();
    // Without a signin section no OAuth key is ever needed: the sign-in routes simply do not exist (404).
    if ($config->signin !== null) {
        AuthApp::boot($app, $devAuth)->routes($router);
    }
    // Upload links work without sign-in (the ticket is the credential), so these routes always exist.
    $upload = static fn (): UploadController => new UploadController(
        new UploadTickets(new AuthStore($paths, $app->clock), $app->clock),
        new ActorResolver($config),
        $app->media,
        new MediaLimits($config),
        new Html($paths),
    );
    $router->add('GET', '/upload', static fn ($request) => $upload()->show($request));
    $router->add('POST', '/upload', static fn ($request) => $upload()->receive($request));
    // The MCP endpoint answers every method itself (405s, CORS preflight), as do the metadata paths.
    $mcp = static fn ($request) => $app->mcp($devAuth)->handle($request);
    foreach (['/mcp', '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'] as $path) {
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD'] as $method) {
            $router->add($method, $path, $mcp);
        }
    }

    $response = $router->dispatch((new Psr17Factory())->createServerRequestFromGlobals());
    (new SapiEmitter())->emit($response);

    // Housekeeping after the response is out (once an hour, one run at a time); it never reaches the client.
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        flush();
    }
    try {
        $app->cleanup()->maybeRun();
    } catch (\Throwable $e) {
        try {
            $dir = $paths->data . '/logs';
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents($dir . '/cleanup.log', json_encode(['at' => gmdate('c'), 'step' => 'run', 'class' => get_class($e)], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // logging must never throw
        }
    }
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
