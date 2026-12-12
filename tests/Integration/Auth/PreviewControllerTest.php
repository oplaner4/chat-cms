<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\Controllers\PreviewController;
use ChatCms\Tests\Support\OAuthHarness;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class PreviewControllerTest extends TestCase
{
    private OAuthHarness $h;

    protected function setUp(): void
    {
        $this->h = OAuthHarness::create(['signin' => ['provider' => 'dev']], true, false);
    }

    protected function tearDown(): void
    {
        $this->h->destroy();
    }

    /** Browser sign-in through the dev provider page, as the person with this user value would. */
    private function signInDev(string $user = 'github:8', string $return = '/_preview/'): ResponseInterface
    {
        $res = $this->h->browse('GET', '/signin?return=' . rawurlencode($return));
        self::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        $page = $this->h->browse('GET', $res->getHeaderLine('Location'));
        self::assertSame(200, $page->getStatusCode(), (string) $page->getBody());
        $state = OAuthHarness::query($res->getHeaderLine('Location'))['state'];
        $res = $this->h->browse('POST', '/signin/dev', ['state' => $state, 'csrf' => OAuthHarness::csrf($page), 'user' => $user]);
        self::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        return $this->h->browse('GET', $res->getHeaderLine('Location'));
    }

    private static function assertSignInRedirect(ResponseInterface $res, string $path): void
    {
        self::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('/signin?return=' . rawurlencode($path), $res->getHeaderLine('Location'));
    }

    public function test_preview_requires_session(): void
    {
        $this->h->app->preview->render();
        self::assertSignInRedirect($this->h->browse('GET', '/_preview/'), '/_preview/');
        self::assertSame('/signin?return=%2F_preview%2F', $this->h->browse('GET', '/_preview/')->getHeaderLine('Location'));
        self::assertSignInRedirect($this->h->browse('GET', '/_preview/about/'), '/_preview/about/');
        // A forged or unknown session cookie counts as none.
        self::assertSignInRedirect($this->h->request('GET', '/_preview/', [], ['chatcms_session' => str_repeat('a', 64)]), '/_preview/');
    }

    public function test_preview_requires_current_allow_list(): void
    {
        $this->h->app->preview->render();
        $res = $this->signInDev('github:8');
        self::assertSame(302, $res->getStatusCode());
        self::assertSame('/_preview/', $res->getHeaderLine('Location'));

        $res = $this->h->browse('GET', '/_preview/');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertStringStartsWith('text/html', $res->getHeaderLine('Content-Type'));
        self::assertSame(file_get_contents($this->h->app->paths->preview() . '/index.html'), (string) $res->getBody());

        // bob is removed from config.php: the very next request is refused, the session is still stored.
        $this->h->reconfigure(static function (array $c): array {
            $c['users'] = array_values(array_filter($c['users'], static fn (array $u): bool => $u['name'] !== 'bob'));
            return $c;
        });
        self::assertSignInRedirect($this->h->browse('GET', '/_preview/'), '/_preview/');

        // A role change keeps access; the identity, not the role, is what counts.
        $this->h->reconfigure(static function (array $c): array {
            $c['users'][] = ['provider' => 'github', 'id' => 8, 'name' => 'bob', 'role' => 'publisher'];
            return $c;
        });
        self::assertSame(200, $this->h->browse('GET', '/_preview/')->getStatusCode());
    }

    public function test_preview_headers(): void
    {
        $this->h->app->preview->render();
        $this->signInDev();
        $res = $this->h->browse('GET', '/_preview/');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('noindex', $res->getHeaderLine('X-Robots-Tag'));
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        self::assertSame("default-src 'none'; script-src 'self'; img-src 'self'; style-src 'self' 'unsafe-inline'; font-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'", $res->getHeaderLine('Content-Security-Policy'));
        self::assertSame('DENY', $res->getHeaderLine('X-Frame-Options'));
        self::assertSame('no-referrer', $res->getHeaderLine('Referrer-Policy'));
        self::assertSame('nosniff', $res->getHeaderLine('X-Content-Type-Options'));

        // Missing file: 404, still not indexable.
        $res = $this->h->browse('GET', '/_preview/no-such-page/');
        self::assertSame(404, $res->getStatusCode());
        self::assertSame('noindex', $res->getHeaderLine('X-Robots-Tag'));
    }

    public function test_preview_csp(): void
    {
        $this->h->app->preview->render();
        $this->signInDev();
        // Without a media base: the policy as it always was, byte for byte.
        self::assertSame("default-src 'none'; script-src 'self'; img-src 'self'; style-src 'self' 'unsafe-inline'; font-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'", $this->h->browse('GET', '/_preview/')->getHeaderLine('Content-Security-Policy'));
        $this->h->destroy();

        $storage = ['endpoint' => 'https://s3.example.org', 'region' => 'eu-central-1', 'bucket' => 'media-bucket', 'access_key' => 'AKIAEXAMPLE', 'secret_key' => 'secret', 'public_url' => 'https://cdn.example.net/site-a'];
        $this->h = OAuthHarness::create(['signin' => ['provider' => 'dev'], 'media' => ['storage' => $storage]], true, false);
        $this->h->app->preview->render();
        $this->signInDev();
        foreach (['/_preview/', '/_preview/no-such-page/'] as $path) {
            self::assertSame("default-src 'none'; script-src 'self'; img-src 'self' https://cdn.example.net; media-src https://cdn.example.net; style-src 'self' 'unsafe-inline'; font-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'", $this->h->browse('GET', $path)->getHeaderLine('Content-Security-Policy'));
        }
    }

    public function test_preview_content_types(): void
    {
        $dir = $this->h->app->paths->preview();
        @mkdir($dir, 0777, true);
        $types = [
            'a.html' => 'text/html; charset=utf-8',
            'sitemap.xml' => 'application/xml; charset=utf-8',
            'robots.txt' => 'text/plain; charset=utf-8',
            'a.css' => 'text/css; charset=utf-8',
            'a.js' => 'text/javascript; charset=utf-8',
            'a.svg' => 'image/svg+xml',
            'a.png' => 'image/png',
            'a.jpg' => 'image/jpeg',
            'a.jpeg' => 'image/jpeg',
            'a.webp' => 'image/webp',
            'a.gif' => 'image/gif',
            'a.pdf' => 'application/pdf',
        ];
        foreach (array_keys($types) as $f) {
            file_put_contents("$dir/$f", "x-$f");
        }
        file_put_contents("$dir/a.php", '<?php echo 1;');
        file_put_contents("$dir/.htaccess", 'x');
        $this->signInDev();
        foreach ($types as $f => $type) {
            $res = $this->h->browse('GET', "/_preview/$f");
            self::assertSame(200, $res->getStatusCode(), $f);
            self::assertSame($type, $res->getHeaderLine('Content-Type'), $f);
            self::assertSame("x-$f", (string) $res->getBody());
        }
        // Unknown types and hidden files are not served.
        self::assertSame(404, $this->h->browse('GET', '/_preview/a.php')->getStatusCode());
        self::assertSame(404, $this->h->browse('GET', '/_preview/.htaccess')->getStatusCode());
    }

    public function test_preview_path_safety(): void
    {
        $this->h->app->preview->render();
        $dir = $this->h->app->paths->preview();
        @mkdir("$dir/about", 0777, true);
        file_put_contents("$dir/about/index.html", 'about-page');
        // A symlink inside the preview that points outside it is not followed.
        symlink($this->h->app->paths->app . '/config.php', "$dir/leak.html");
        $this->signInDev();

        $res = $this->h->browse('GET', '/_preview/about/');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('about-page', (string) $res->getBody());

        foreach ([
            '/_preview/../app/config.php',
            '/_preview/about/../../app/config.php',
            '/_preview/./index.html',
            '/_preview/%2e%2e/x',
            '/_preview/%2e%2e%2fapp%2fconfig.php',
            '/_preview/about%2Findex.html',
            '/_preview//etc/passwd',
            '/_preview/about//index.html',
            '/_preview/about\\index.html',
            '/_preview/leak.html',
            '/_preview/about',
            '/_preview/nope.html',
        ] as $path) {
            $res = $this->h->browse('GET', $path);
            self::assertSame(404, $res->getStatusCode(), $path);
            self::assertStringNotContainsString('base_url', (string) $res->getBody(), $path);
        }
        // Control characters, including NUL, are refused even where PSR-7 would let them through.
        foreach (["\0", "\x01", "\n", "\x7f"] as $c) {
            self::assertNull(PreviewController::relativeFile('/_preview/a' . $c . 'b.html'), bin2hex($c));
        }
        self::assertSame('index.html', PreviewController::relativeFile('/_preview/'));
        self::assertSame('about/index.html', PreviewController::relativeFile('/_preview/about/'));
        self::assertSame('media/a.png', PreviewController::relativeFile('/_preview/media/a.png'));
        self::assertNull(PreviewController::relativeFile('/_preview/' . str_repeat('a', 2001)));
        self::assertNull(PreviewController::relativeFile('/elsewhere/index.html'));
        foreach (['/_preview/%2e%2e/x', '/_preview/a%20b.html', '/_preview/../x', '/_preview/a/../b.html', '/_preview/./a.html',
            '/_preview//etc/passwd', '/_preview/a//b.html', '/_preview/a\\b.html', '/_preview/.htaccess', '/_preview/a/.git/'] as $bad) {
            self::assertNull(PreviewController::relativeFile($bad), $bad);
        }

        // /_preview without the slash goes to /_preview/.
        $res = $this->h->browse('GET', '/_preview');
        self::assertSame(301, $res->getStatusCode());
        self::assertSame('/_preview/', $res->getHeaderLine('Location'));
    }
}
