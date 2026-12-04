<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Ops;

use ChatCms\App;
use ChatCms\Auth\Http\Html;
use ChatCms\Config;
use ChatCms\Ops\Setup;
use ChatCms\Ops\SetupController;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use PHPUnit\Framework\TestCase;

final class SetupTest extends TestCase
{
    private TempSite $site;

    protected function setUp(): void
    {
        $this->site = TempSite::createFromShipped();
        symlink(dirname(__DIR__, 3) . '/app/templates-system', $this->site->paths->app . '/templates-system');
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function controller(bool $allowSetup): SetupController
    {
        $clock = new FixedClock('2026-12-04T10:00:00Z');
        $app = App::boot($this->site->paths, new Config('https://example.com', $allowSetup, 20, []), $clock);
        return new SetupController(new Setup($app, $clock), new Html($this->site->paths));
    }

    private static function get(SetupController $c): ResponseInterface
    {
        return $c->show((new Psr17Factory())->createServerRequest('GET', 'https://example.com/setup'));
    }

    private static function post(SetupController $c): ResponseInterface
    {
        return $c->install((new Psr17Factory())->createServerRequest('POST', 'https://example.com/setup'));
    }

    public function test_setup_gates(): void
    {
        $p = $this->site->paths;

        // allow_setup off: nothing is shown and nothing is installed.
        $off = $this->controller(false);
        self::assertSame(404, self::get($off)->getStatusCode());
        self::assertSame(404, self::post($off)->getStatusCode());
        self::assertFileDoesNotExist($p->data . '/installed');
        self::assertDirectoryDoesNotExist($p->releases());

        // allow_setup on, fresh data: a page with a button; the POST installs.
        $on = $this->controller(true);
        $r = self::get($on);
        self::assertSame(200, $r->getStatusCode());
        $body = (string) $r->getBody();
        self::assertStringContainsString('<form method="post" action="/setup">', $body);
        self::assertStringContainsString('<button type="submit">Install</button>', $body);
        self::assertFileDoesNotExist($p->data . '/installed', 'GET must never install');

        $r = self::post($on);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        self::assertStringContainsString('Installed', (string) $r->getBody());
        self::assertFileExists($p->data . '/installed');
        self::assertStringContainsString('Require all denied', (string) file_get_contents($p->data . '/.htaccess'));
        self::assertFileExists($p->public . '/releases/.live');
        self::assertFileExists($p->rendered('r_0001') . '/index.html');

        // Installed: both routes are gone.
        self::assertSame(404, self::get($on)->getStatusCode());
        self::assertSame(404, self::post($on)->getStatusCode());
        self::assertFileDoesNotExist($p->rendered('r_0002'));
    }

    public function test_setup_refuses_data_with_a_release_but_no_marker(): void
    {
        $p = $this->site->paths;
        $clock = new FixedClock('2026-12-04T10:00:00Z');
        App::boot($p, new Config('https://example.com', false, 20, []), $clock)->installer->install();
        unlink($p->data . '/installed');
        $revision = (string) file_get_contents($p->releases() . '/draft.json');

        $on = $this->controller(true);
        self::assertSame(404, self::get($on)->getStatusCode());
        self::assertSame(404, self::post($on)->getStatusCode());
        self::assertFileDoesNotExist($p->data . '/installed');
        self::assertFileDoesNotExist($p->releases() . '/r_0002.json');
        self::assertSame($revision, (string) file_get_contents($p->releases() . '/draft.json'));
    }

    public function test_setup_runs_once_under_concurrency(): void
    {
        $p = $this->site->paths;
        $script = dirname(__DIR__, 2) . '/Support/run_setup.php';
        // Hold the setup lock so both children start, block on it, and then really contend once it is released.
        mkdir($p->locks(), 0777, true);
        $lock = fopen($p->locks() . '/setup.lock', 'c');
        self::assertTrue(flock($lock, LOCK_EX));
        $procs = [];
        $outs = [];
        for ($i = 0; $i < 2; $i++) {
            $procs[] = proc_open([PHP_BINARY, $script, $p->app, $p->data, $p->public], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $outs[] = $pipes;
        }
        usleep(500_000); // both children boot and wait on the lock
        self::assertFileDoesNotExist($p->data . '/installed');
        flock($lock, LOCK_UN);
        fclose($lock);

        $results = [];
        foreach ($procs as $i => $proc) {
            $results[] = trim((string) stream_get_contents($outs[$i][1])) . trim((string) stream_get_contents($outs[$i][2]));
            proc_close($proc);
        }
        sort($results);
        self::assertSame(['already', 'ok r_0001'], $results);
        self::assertSame(['r_0001.json'], array_map('basename', glob($p->releases() . '/r_*.json') ?: []));
    }

    public function test_a_failed_first_setup_can_be_retried(): void
    {
        $p = $this->site->paths;
        $layout = (string) file_get_contents($p->templates() . '/layout.html.twig');
        $this->site->writeTemplate('layout.html.twig', "{% block content %}{{ broken( }}{% endblock %}\n");
        self::assertSame(500, self::post($this->controller(true))->getStatusCode());
        self::assertSame('failed', json_decode((string) file_get_contents($p->releases() . '/r_0001.json'), true)['status'] ?? null);

        // Only a failed release: setup is still offered, and works once the template is fixed.
        $this->site->writeTemplate('layout.html.twig', $layout);
        $on = $this->controller(true);
        self::assertSame(200, self::get($on)->getStatusCode());
        $r = self::post($on);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        self::assertFileExists($p->data . '/installed');
        self::assertFileExists($p->public . '/releases/.live');
    }

    public function test_lock_failure_is_generic_and_logged(): void
    {
        // The lock file cannot be opened (a folder is in its way): a generic page, the reason in setup.log.
        mkdir($this->site->paths->locks() . '/setup.lock', 0777, true);
        $r = self::post($this->controller(true));
        self::assertSame(500, $r->getStatusCode());
        self::assertSame(1, preg_match('/Incident id: ([0-9a-f]{12})/', (string) $r->getBody(), $m));
        self::assertStringNotContainsString('setup.lock', (string) $r->getBody());
        $line = json_decode(trim((string) file_get_contents($this->site->paths->data . '/setup.log')), true);
        self::assertSame($m[1], $line['incident'] ?? null);
        self::assertSame(\RuntimeException::class, $line['class']);
        self::assertFileDoesNotExist($this->site->paths->data . '/installed');
    }

    public function test_failure_is_generic_and_logged(): void
    {
        $this->site->writeTemplate('layout.html.twig', "{% block content %}{{ broken( }}{% endblock %}\n");
        $r = self::post($this->controller(true));
        self::assertSame(500, $r->getStatusCode());
        $body = (string) $r->getBody();
        self::assertStringContainsString('Setup failed', $body);
        self::assertSame(1, preg_match('/Incident id: ([0-9a-f]{12})/', $body, $m), $body);
        self::assertStringNotContainsString('layout.html.twig', $body);
        self::assertStringNotContainsString($this->site->root(), $body);
        self::assertFileDoesNotExist($this->site->paths->data . '/installed');

        $line = json_decode(trim((string) file_get_contents($this->site->paths->data . '/setup.log')), true);
        self::assertIsArray($line);
        self::assertSame(['at', 'incident', 'class', 'message'], array_keys($line));
        self::assertSame($m[1], $line['incident']);
        self::assertNotSame('', $line['message']);
    }
}
