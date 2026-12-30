<?php

declare(strict_types=1);

// PHP notices and warnings go to the log, never into a response body.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Public front controller: every request it receives goes through the Router: the MCP endpoint and its
// protected-resource metadata, the one-time upload links (/upload), the listed downloads (/_files/<id>/<name>), media
// that is not on this disk (/media/<id>/<name>, from the bucket with S3 storage), the first setup (/setup),
// the call for the daily re-render (/_tick, with 'daily_rerender' in config.php), and (with a 'signin' section in
// config.php) the OAuth server, the browser sign-in, the draft preview and the backup downloads (/export). Anything else is 404. Until the site is installed every path but /setup answers 503
// "not installed". (Static site files are served by the web server from releases/current/ and media/, see
// .htaccess.)
// app/ is looked for next to this folder first, then inside it; data/ sits next to app/ (see Paths::fromPublic).

use ChatCms\App;
use ChatCms\Auth\AuthApp;
use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Http\Html;
use ChatCms\Auth\Http\Router;
use ChatCms\Config;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Media\DirectUploadController;
use ChatCms\Media\FileDownloadController;
use ChatCms\Media\MediaController;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\UploadAnswers;
use ChatCms\Media\UploadController;
use ChatCms\Media\UploadTickets;
use ChatCms\Ops\CanonicalHost;
use ChatCms\Ops\Export\ExportController;
use ChatCms\Ops\Health\ProbeController;
use ChatCms\Ops\SetupController;
use ChatCms\Ops\TickController;
use ChatCms\Paths;
use Http\Discovery\Psr17Factory;
use Laminas\HttpHandlerRunner\Emitter\SapiStreamEmitter;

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
    // Same rule as Paths::fromPublic() / Paths::isApp(), which cannot be loaded before the autoloader.
    $isApp = static fn (string $dir): bool => is_file("$dir/vendor/autoload.php") && is_file("$dir/src/App.php");
    $appDir = $isApp(dirname(__DIR__) . '/app') ? dirname(__DIR__) . '/app' : __DIR__ . '/app';
    if (!$isApp($appDir)) {
        throw new \RuntimeException('app/ not found');   // no log possible yet: plain 500 below
    }
    require $appDir . '/vendor/autoload.php';
    $paths = Paths::fromPublic(__DIR__);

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
    // Every dynamic route belongs to the canonical host only; this runs before anything else, setup pages included.
    if (!CanonicalHost::matches($config, (string) ($_SERVER['HTTP_HOST'] ?? ''))) {
        $plain(421, 'Misdirected request');
        return;
    }
    $devAuth = getenv('CHATCMS_DEV_AUTH') === '1';
    $app = App::boot($paths, $config);

    $html = new Html($paths);
    $setup = $app->setup();
    $installed = $setup->installed();
    $request = (new Psr17Factory())->createServerRequestFromGlobals();

    $router = new Router();
    // GET shows the Install button, POST installs; both are 404 unless setup is allowed.
    $router->add('GET', '/setup', static fn ($request) => (new SetupController($setup, $html))->show($request));
    $router->add('POST', '/setup', static fn ($request) => (new SetupController($setup, $html))->install($request));
    if ($installed) {
        // Without a signin section no OAuth key is ever needed: the sign-in routes simply do not exist (404).
        if ($config->signin !== null) {
            $auth = AuthApp::boot($app, $devAuth);
            $auth->routes($router);
            // Backup downloads need the browser session of the publisher who asked (HEAD never uses the link up).
            $router->add('GET', '/export', static fn ($request) => (new ExportController($app->exporter(), $auth->sessions, $config, $app->users))->download($request));
        }
        // Upload links work without sign-in (the ticket is the credential), so these routes always exist. In direct
        // mode a file goes straight to the bucket (/upload/direct, then /upload/complete) and POST /upload takes none;
        // in every other mode the two direct routes answer 404.
        $tickets = static fn (): UploadTickets => new UploadTickets(new AuthStore($paths, $app->clock), $app->clock);
        $upload = static fn (): UploadController => new UploadController(
            $tickets(),
            new ActorResolver($config, $app->users),
            $app->media,
            new MediaLimits($config),
            $html,
            $app->directStore() !== null,
            $config->baseUrl,
            $config->uploadOrigins(),
        );
        $direct = static function () use ($tickets, $app, $config, $html): DirectUploadController {
            $t = $tickets();
            return new DirectUploadController($t, new ActorResolver($config, $app->users), $app->media, new MediaLimits($config),
                $app->directStore(), new UploadAnswers($t, $html), $app->clock);
        };
        $router->add('GET', '/upload', static fn ($request) => $upload()->show($request));
        $router->add('POST', '/upload', static fn ($request) => $upload()->receive($request));
        $router->add('GET', '/upload/status', static fn ($request) => $upload()->status($request));
        $router->add('POST', '/upload/direct', static fn ($request) => $direct()->request($request));
        $router->add('POST', '/upload/complete', static fn ($request) => $direct()->complete($request));
        // Listed downloads: stored outside the web root, served only here with every security header set by PHP.
        // With S3 storage, media not on this disk come from the bucket (a local file still wins).
        $fromBucket = $config->storage?->isS3() ?? false;
        $nyholm = new \Nyholm\Psr7\Factory\Psr17Factory();
        $directStore = $app->directStore();
        (new FileDownloadController($paths, $nyholm, $fromBucket ? $app->s3 : null, $directStore !== null))->routes($router);
        (new MediaController($app->s3, $fromBucket, $nyholm, $directStore !== null ? $config->mediaBase() : null))->routes($router);
        // Self-probe target for site_health: is the Authorization header handed to PHP?
        $router->add('GET', '/_health/auth', static fn ($request) => (new ProbeController())->auth($request));
        // Without the setting the address does not exist (404).
        if ($config->dailyRerender) {
            $router->add('GET', TickController::PATH, static fn ($request) => (new TickController())->tick($request));
        }
        // The MCP endpoint answers every method itself (405s, CORS preflight), as do the metadata paths.
        $mcp = static fn ($request) => $app->mcp($devAuth)->handle($request);
        foreach (['/mcp', '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'] as $path) {
            foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD'] as $method) {
                $router->add($method, $path, $mcp);
            }
        }
    }
    if ($installed || $request->getUri()->getPath() === '/setup') {
        $response = $router->dispatch($request);
    } else {
        // Generic text; the setup link only while config.php allows setup.
        $response = $html->page('not-installed.html.twig', ['setup' => $config->allowSetup], 503)
            ->withHeader('Retry-After', '3600')
            ->withHeader('Cache-Control', 'no-store');
    }
    // A listed download or a media file goes straight out: a host with output_buffering=On must not hold a large file in memory.
    if ($response->hasHeader(FileDownloadController::ROUTE_HEADER)) {
        while (ob_get_level() > 0 && @ob_end_clean()) {
        }
    }
    // Streamed in 8 KiB chunks: a backup download can be larger than memory_limit.
    (new SapiStreamEmitter())->emit($response);

    // Housekeeping after the response is out (once an hour, one run at a time); it never reaches the client.
    // Nothing to keep house for before the site is installed.
    if ($installed) {
        ignore_user_abort(true);   // the caller may hang up now
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }
            flush();
        }
        // A failing step is logged to data/logs/cleanup.log and never stops the other.
        $logStep = static function (string $step, \Throwable $e) use ($paths): void {
            try {
                $dir = $paths->data . '/logs';
                if (!is_dir($dir)) {
                    @mkdir($dir, 0775, true);
                }
                @file_put_contents($dir . '/cleanup.log', json_encode(['at' => gmdate('c'), 'step' => $step, 'class' => get_class($e)], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
            } catch (\Throwable) {
                // logging must never throw
            }
        };
        try {
            // A site set up by an older version gets the marker .htaccess needs and, without symlinks, today's
            // releases/.htaccess pointer rules (same live release; skipped while a publish runs).
            $app->live->upgrade();
        } catch (\Throwable $e) {
            $logStep('live_marker', $e);
        }
        try {
            $app->cleanup()->maybeRun();
        } catch (\Throwable $e) {
            $logStep('run', $e);
        }
        // Last, so a render cut off by the host's time limit never costs the clean-up. Where PHP cannot finish the
        // response first, a person's request would wait for the render: there only /_tick starts it.
        if (function_exists('fastcgi_finish_request') || $request->getUri()->getPath() === TickController::PATH) {
            try {
                $app->dailyRerender()->maybeRun();
            } catch (\Throwable $e) {
                $logStep('daily_rerender', $e);
            }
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
