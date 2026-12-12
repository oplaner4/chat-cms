<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Ops;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Http\Cookies;
use ChatCms\Auth\Sessions\BrowserSessions;
use ChatCms\Auth\Upstream\Identity;
use ChatCms\Ops\Export\ExportController;
use ChatCms\Ops\Export\SiteExporter;
use ChatCms\Tests\Support\McpHarness;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class ExportControllerTest extends TestCase
{
    private McpHarness $h;
    private SiteExporter $exporter;
    private BrowserSessions $sessions;
    private ExportController $controller;

    protected function setUp(): void
    {
        $this->h = McpHarness::create();
        $app = $this->h->app;
        $store = new AuthStore($app->paths, $app->clock);
        $this->exporter = new SiteExporter($app->paths, $app->config, $app->manifests, $store, $app->clock);
        $this->sessions = new BrowserSessions($store, new Cookies($app->config), $app->clock);
        $this->controller = new ExportController($this->exporter, $this->sessions, $app->config, $app->users);
    }

    protected function tearDown(): void
    {
        $this->h->destroy();
    }

    /** A signed-in browser of github user $uid: its session cookie value. */
    private function session(string $uid): string
    {
        $res = $this->sessions->start((new Psr17Factory())->createResponse(), new Identity('github', $uid, "user $uid"));
        self::assertSame(1, preg_match('/^chatcms_session=([A-Za-z0-9_-]+);/', $res->getHeaderLine('Set-Cookie'), $m));
        return $m[1];
    }

    private function get(string $token, ?string $cookie, string $method = 'GET'): ResponseInterface
    {
        $r = (new Psr17Factory())->createServerRequest($method, 'http://localhost:8080/export?t=' . $token)->withQueryParams(['t' => $token]);
        return $this->controller->download($cookie === null ? $r : $r->withHeader('Cookie', "chatcms_session=$cookie"));
    }

    /** @return array{string, string} url_token, zip path */
    private function link(): array
    {
        $built = $this->exporter->build();
        $alice = new \ChatCms\Actor('github:7', 'alice', \ChatCms\Role::Publisher, 'test');
        return [$this->exporter->issueDownload($alice, $built['file'])['url_token'], $this->h->app->paths->data . '/exports/' . $built['file']];
    }

    public function test_controller_requires_session(): void
    {
        [$token, $zip] = $this->link();

        $res = $this->get($token, null);
        self::assertSame(302, $res->getStatusCode());
        self::assertSame('/signin?return=' . rawurlencode('/export?t=' . $token), $res->getHeaderLine('Location'));
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));

        // Another user on the allow-list (bob): 410, and the link survives.
        $res = $this->get($token, $this->session('8'));
        self::assertSame(410, $res->getStatusCode());
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));

        // HEAD (link checkers, prefetchers) never uses the link up.
        $alice = $this->session('7');
        $head = $this->get($token, $alice, 'HEAD');
        self::assertSame(200, $head->getStatusCode());
        self::assertSame('application/zip', $head->getHeaderLine('Content-Type'));
        self::assertSame('', (string) $head->getBody());

        $res = $this->get($token, $alice);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('application/zip', $res->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="' . basename($zip) . '"', $res->getHeaderLine('Content-Disposition'));
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        self::assertSame((string) filesize($zip), $res->getHeaderLine('Content-Length'));
        self::assertSame(file_get_contents($zip), (string) $res->getBody());

        // Used: 410, for GET and HEAD alike.
        self::assertSame(410, $this->get($token, $alice)->getStatusCode());
        self::assertSame(410, $this->get($token, $alice, 'HEAD')->getStatusCode());
        // Unknown token.
        self::assertSame(410, $this->get(str_repeat('a', 64), $alice)->getStatusCode());
    }

    public function test_head_through_the_router_does_not_burn_the_link(): void
    {
        [$token] = $this->link();
        $router = new \ChatCms\Auth\Http\Router();
        $router->add('GET', '/export', $this->controller->download(...));
        $alice = $this->session('7');
        $request = static fn (string $method) => (new Psr17Factory())->createServerRequest($method, 'http://localhost:8080/export?t=' . $token)
            ->withQueryParams(['t' => $token])->withHeader('Cookie', "chatcms_session=$alice");
        self::assertSame(200, $router->dispatch($request('HEAD'))->getStatusCode());
        self::assertSame(200, $router->dispatch($request('HEAD'))->getStatusCode());
        self::assertSame(200, $router->dispatch($request('GET'))->getStatusCode());
        self::assertSame(410, $router->dispatch($request('GET'))->getStatusCode());
    }

    public function test_session_of_a_user_off_the_allow_list_is_refused(): void
    {
        [$token] = $this->link();
        // github:7 is alice; a session for an identity not in config.php does not count, whatever it claims.
        self::assertSame(410, $this->get($token, $this->session('99'))->getStatusCode());
        self::assertSame(200, $this->get($token, $this->session('7'))->getStatusCode());
    }

    public function test_admin_may_download_backup(): void
    {
        $c = $this->h->app->config;
        $users = [...$c->users, ['provider' => 'github', 'id' => 9, 'name' => 'carol', 'role' => 'admin']];
        $controller = new ExportController($this->exporter, $this->sessions, new \ChatCms\Config($c->baseUrl, $c->allowSetup, $c->retention, $users), $this->h->app->users);
        $built = $this->exporter->build();
        $carol = new \ChatCms\Actor('github:9', 'carol', \ChatCms\Role::Admin, 'test');
        $token = $this->exporter->issueDownload($carol, $built['file'])['url_token'];
        $r = (new Psr17Factory())->createServerRequest('GET', 'http://localhost:8080/export?t=' . $token)
            ->withQueryParams(['t' => $token])->withHeader('Cookie', 'chatcms_session=' . $this->session('9'));
        self::assertSame(200, $controller->download($r)->getStatusCode());
    }
}
