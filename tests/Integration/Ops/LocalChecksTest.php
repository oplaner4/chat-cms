<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Ops;

use ChatCms\App;
use ChatCms\Auth\Keys;
use ChatCms\Config;
use ChatCms\Ops\Health\CheckResult;
use ChatCms\Ops\Health\LocalChecks;
use ChatCms\Ops\Setup;
use ChatCms\Render\IslandFingerprint;
use ChatCms\Render\StyleFingerprint;
use ChatCms\Store\AuditLog;
use ChatCms\Store\LockFile;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class LocalChecksTest extends TestCase
{
    private const IDS = ['php_version', 'ext_required', 'disabled_functions', 'ext_zip', 'gd_webp', 'memory_limit', 'upload_limits', 'writable', 'flock',
        'pointer', 'keys', 'allow_setup', 'signin', 'users', 'dev_auth', 'code_changed', 'content_valid', 'templates_raw', 'styles_built', 'islands_built'];

    private TempSite $site;

    protected function setUp(): void
    {
        $this->site = TempSite::createDemo();
        symlink(dirname(__DIR__, 3) . '/app/templates-system', $this->site->paths->app . '/templates-system');
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    /** An installed site; $config customises the Config (named arguments). */
    private function checks(array $config = [], ?\Closure $ext = null, ?\Closure $ini = null, ?\Closure $env = null, bool $install = true): LocalChecks
    {
        $clock = new FixedClock('2026-12-04T10:00:00Z');
        $cfg = new Config(...[...['baseUrl' => 'https://example.com', 'allowSetup' => false, 'retention' => 20, 'users' => []], ...$config]);
        $app = App::boot($this->site->paths, $cfg, $clock);
        if ($install && !(new Setup($app, $clock))->installed()) {
            (new Setup($app, $clock))->run(fromShell: true);
        }
        return new LocalChecks(
            $app,
            $ext,
            $ini ?? static fn (string $n): string => $n === 'memory_limit' ? '512M' : '',
            $env ?? static fn (string $n): string|false => false,
        );
    }

    /** @return array<string, CheckResult> */
    private static function byId(LocalChecks $c): array
    {
        $out = [];
        foreach ($c->run() as $r) {
            $out[$r->id] = $r;
        }
        return $out;
    }

    private const ADMIN = ['provider' => 'github', 'id' => 1, 'name' => 'Ann', 'role' => 'admin'];

    public function test_download_extensions_check(): void
    {
        $with = fn (array $ext): array => self::byId($this->checks(['media' => [...Config::MEDIA_DEFAULTS, 'download_extensions' => $ext]]));
        self::assertArrayNotHasKey('download_extensions', $with([]));
        $ok = $with(['ifc', 'dwg'])['download_extensions'];
        self::assertSame('ok', $ok->status);
        self::assertSame('Unchecked downloads: .ifc, .dwg', $ok->message);
        $warn = $with(['ifc', 'exe', 'msi'])['download_extensions'];
        self::assertSame('warn', $warn->status);
        self::assertSame("Downloads of programs (.exe, .msi) are allowed: offering them from the site's domain can get it flagged as unsafe", $warn->message);
    }

    public function test_healthy_site_is_all_ok_or_expected_warnings(): void
    {
        $results = $this->checks(['users' => [self::ADMIN]])->run();
        self::assertSame(self::IDS, array_map(static fn (CheckResult $r): string => $r->id, $results));
        foreach ($results as $r) {
            self::assertContains($r->status, ['ok', 'warn'], "$r->id: $r->message");
            self::assertNotSame('', $r->message);
        }
        $by = self::byId($this->checks(['users' => [self::ADMIN]]));
        self::assertSame('ok', $by['users']->status, $by['users']->message);
        self::assertSame('ok', $by['pointer']->status);
        self::assertSame('ok', $by['content_valid']->status);
        self::assertSame('ok', $by['code_changed']->status);
        self::assertSame('ok', $by['templates_raw']->status, $by['templates_raw']->message);
        self::assertSame('warn', $by['signin']->status);
        self::assertStringContainsString('only dev tokens can sign in', $by['signin']->message);
        self::assertSame('ok', $by['upload_limits']->status);
    }

    private function writeUsers(array $rows): void
    {
        file_put_contents($this->site->paths->data . '/users.json', json_encode(['users' => $rows]));
    }

    public function test_warns_without_config_admin(): void
    {
        $r = self::byId($this->checks(['users' => [['provider' => 'github', 'id' => 2, 'name' => 'Bob', 'role' => 'editor']]]))['users'];
        self::assertSame('warn', $r->status);
        self::assertSame('No admin in config.php: nobody is guaranteed admin access; add one there', $r->message);
    }

    public function test_ok_with_config_admin(): void
    {
        self::assertSame('ok', self::byId($this->checks(['users' => [self::ADMIN]]))['users']->status);
    }

    public function test_warns_on_person_in_both_places(): void
    {
        $this->writeUsers([
            ['email' => 'ann@example.com', 'role' => 'editor', 'name' => 'Ann', 'provider' => 'github', 'uid' => '1', 'added_by' => 'x', 'added_at' => '2026-12-01T00:00:00Z', 'linked_at' => '2026-12-02T00:00:00Z'],
            ['email' => 'zed@example.com', 'role' => 'editor', 'name' => 'Zed', 'provider' => 'github', 'uid' => '99', 'added_by' => 'x', 'added_at' => '2026-12-01T00:00:00Z', 'linked_at' => '2026-12-02T00:00:00Z'],
        ]);
        $r = self::byId($this->checks(['users' => [self::ADMIN]]))['users'];
        self::assertSame('warn', $r->status);
        self::assertStringContainsString('In both config.php and the chat list: Ann; config.php decides their role', $r->message);
        self::assertStringNotContainsString('Zed', $r->message);
    }

    public function test_health_reports_unreadable_users_json(): void
    {
        file_put_contents($this->site->paths->data . '/users.json', '{not json');
        $r = self::byId($this->checks(['users' => [self::ADMIN]]))['users'];
        self::assertSame('fail', $r->status);
        self::assertStringStartsWith('data/users.json cannot be read: ', $r->message);
    }

    public function test_missing_extension_and_memory(): void
    {
        $by = self::byId($this->checks(
            ext: static fn (string $n): bool => !in_array($n, ['zip', 'exif'], true),
            ini: static fn (string $n): string => $n === 'memory_limit' ? '128M' : '',
        ));
        self::assertSame('warn', $by['ext_zip']->status);
        self::assertArrayNotHasKey('ext_exif', $by, 'orientation is read without the exif extension');
        self::assertSame('ok', $by['ext_required']->status);
        self::assertSame('warn', $by['memory_limit']->status);
        self::assertStringContainsString('about 7 megapixels', $by['memory_limit']->message);

        $ini = ['memory_limit' => '128M'];
        $raised = new LocalChecks(
            App::boot($this->site->paths, new Config('https://example.com', false, 20, []), new FixedClock('2026-12-04T10:00:00Z')),
            null,
            static function (string $n) use (&$ini): string { return $ini[$n] ?? ''; },
            static fn (string $n): string|false => false,
            static function (string $n, string $v) use (&$ini): bool { $ini[$n] = $v; return true; },
        );
        $r = self::byId($raised)['memory_limit'];
        self::assertSame('ok', $r->status);
        self::assertStringContainsString('128M and is raised', $r->message);
        self::assertStringContainsString('about 25 megapixels', $r->message);

        $by = self::byId($this->checks(ext: static fn (string $n): bool => $n !== 'gd' && $n !== 'curl'));
        self::assertSame('fail', $by['ext_required']->status);
        self::assertStringContainsString('gd, curl', $by['ext_required']->message);
    }

    public function test_disabled_functions(): void
    {
        $disabled = static fn (string $list): \Closure => static fn (string $n): string => match ($n) {
            'memory_limit' => '512M',
            'disable_functions' => $list,
            default => '',
        };
        $by = self::byId($this->checks(ini: $disabled('exec, shell_exec,system,passthru,proc_open,popen,link,symlink,curl_multi_exec')));
        self::assertSame('ok', $by['disabled_functions']->status, $by['disabled_functions']->message);

        $by = self::byId($this->checks(ini: $disabled('exec,CHMOD, flock')));
        self::assertSame('fail', $by['disabled_functions']->status);
        self::assertStringContainsString('flock, chmod', $by['disabled_functions']->message);

        $by = self::byId($this->checks(ini: $disabled('dns_get_record,gethostbynamel')));
        self::assertSame('fail', $by['disabled_functions']->status);
        self::assertStringContainsString('dns_get_record', $by['disabled_functions']->message);

        $by = self::byId($this->checks(ini: $disabled('dns_get_record')));
        self::assertSame('warn', $by['disabled_functions']->status);
        self::assertStringContainsString('IPv4', $by['disabled_functions']->message);

        $by = self::byId($this->checks(ini: $disabled('ini_set')));
        self::assertSame('warn', $by['disabled_functions']->status);
        self::assertStringContainsString('ini_set', $by['disabled_functions']->message);
    }

    public function test_dev_auth_on_public_base_url_fails(): void
    {
        $on = static fn (string $n): string|false => $n === 'CHATCMS_DEV_AUTH' ? '1' : false;
        self::assertSame('fail', self::byId($this->checks(env: $on))['dev_auth']->status);
        self::assertSame('fail', self::byId($this->checks(['devTokens' => [['token' => 'x', 'user' => 'a']]]))['dev_auth']->status);
        self::assertSame('fail', self::byId($this->checks(['signin' => ['provider' => 'dev']]))['dev_auth']->status);
        self::assertSame('ok', self::byId($this->checks(['baseUrl' => 'http://localhost:8080'], env: $on))['dev_auth']->status);
        self::assertSame('ok', self::byId($this->checks(['baseUrl' => 'http://localhost:8080', 'signin' => ['provider' => 'dev']]))['dev_auth']->status);
        self::assertSame('ok', self::byId($this->checks())['dev_auth']->status);
    }

    public function test_keys_permissions(): void
    {
        $dir = $this->site->paths->data . '/auth/keys';
        self::assertSame('ok', self::byId($this->checks())['keys']->status);
        mkdir($dir, 0700, true);
        file_put_contents("$dir/private.pem", 'x');
        chmod("$dir/private.pem", 0600);
        self::assertSame('ok', self::byId($this->checks())['keys']->status);
        chmod("$dir/private.pem", 0644);
        $r = self::byId($this->checks())['keys'];
        self::assertSame('fail', $r->status);
        self::assertStringContainsString('private.pem', $r->message);
        chmod("$dir/private.pem", 0600);
        chmod($dir, 0755);
        self::assertSame('fail', self::byId($this->checks())['keys']->status);
    }

    /** Keys writes public.pem as 0644 on purpose: it is public, and the folder (0700) already keeps it private. */
    public function test_keys_as_generated_pass(): void
    {
        (new Keys($this->site->paths))->publicKeyPath();
        $r = self::byId($this->checks())['keys'];
        self::assertSame('ok', $r->status, $r->message);
        chmod($this->site->paths->data . '/auth/keys/encryption.key', 0640);
        $r = self::byId($this->checks())['keys'];
        self::assertSame('fail', $r->status);
        self::assertStringContainsString('encryption.key', $r->message);
        self::assertStringNotContainsString('public.pem', $r->message);
    }

    public function test_allow_setup_after_install_warns(): void
    {
        self::assertSame('warn', self::byId($this->checks(['allowSetup' => true]))['allow_setup']->status);
        self::assertSame('ok', self::byId($this->checks())['allow_setup']->status);
    }

    public function test_invalid_content_and_raw_templates(): void
    {
        $this->checks();
        $schema = (string) file_get_contents($this->site->paths->schemaFile());
        $changed = str_replace("'required' => ['title', 'description', 'blocks'],", "'required' => ['title', 'description', 'blocks', 'subtitle'],", $schema);
        self::assertNotSame($schema, $changed);
        $changed = str_replace("'description' => ['type' => 'string', 'maxLength' => 160],", "'description' => ['type' => 'string', 'maxLength' => 160], 'subtitle' => ['type' => 'string'],", $changed);
        file_put_contents($this->site->paths->schemaFile(), $changed);

        $r = self::byId($this->checks())['content_valid'];
        self::assertSame('fail', $r->status);
        self::assertStringContainsString('page/', $r->message);
        self::assertStringContainsString('subtitle', $r->message);

        $this->site->writeTemplate('blocks/bad.html.twig', '<div>{{ x|raw }}</div>');
        $this->site->writeTemplate('blocks/good.html.twig', '<div>{{ x|markdown|raw }}</div>');
        $r = self::byId($this->checks())['templates_raw'];
        self::assertSame('warn', $r->status);
        self::assertStringContainsString('blocks/bad.html.twig', $r->message);
        self::assertStringNotContainsString('good.html.twig', $r->message);

        unlink($this->site->paths->templates() . '/blocks/bad.html.twig');
        self::assertSame('ok', self::byId($this->checks())['templates_raw']->status);
    }

    /** Tailwind in use: a styles/site.css, and templates/site.css built from the current sources (banner included). */
    private function useTailwind(bool $banner = true): void
    {
        $p = $this->site->paths;
        mkdir($p->styles(), 0777, true);
        file_put_contents($p->styles() . '/site.css', '@import "tailwindcss";');
        $hash = StyleFingerprint::current($p);
        file_put_contents($p->templates() . '/site.css', ($banner ? "/*! chat-cms-styles $hash */\n" : '') . 'body{margin:0}');
    }

    public function test_styles_built_ok_when_not_used(): void
    {
        $r = self::byId($this->checks())['styles_built'];
        self::assertSame('ok', $r->status);
        self::assertSame('Tailwind is not used (no app/styles/site.css)', $r->message);
    }

    public function test_styles_built_ok_when_current(): void
    {
        $this->useTailwind();
        $r = self::byId($this->checks())['styles_built'];
        self::assertSame('ok', $r->status, $r->message);
        self::assertSame('The stylesheet matches the templates', $r->message);
    }

    public function test_styles_built_fails_after_template_edit(): void
    {
        $this->useTailwind();
        $this->site->writeTemplate('blocks/edited.html.twig', '<div class="p-4"></div>');
        $r = self::byId($this->checks())['styles_built'];
        self::assertSame('fail', $r->status);
        self::assertSame('app/templates/site.css is out of date or was built by scripts/css --watch: run scripts/css and upload app/styles/ and app/templates/', $r->message);
    }

    public function test_styles_built_fails_without_banner(): void
    {
        $this->useTailwind(banner: false);
        $r = self::byId($this->checks())['styles_built'];
        self::assertSame('fail', $r->status);
        self::assertStringContainsString('run scripts/css', $r->message);
    }

    public function test_islands_built_ok_when_not_used(): void
    {
        $r = self::byId($this->checks())['islands_built'];
        self::assertSame('ok', $r->status);
        self::assertSame('Islands are not used (no app/islands/)', $r->message);
    }

    public function test_islands_built_ok_when_current_and_fails_when_stale(): void
    {
        $p = $this->site->paths;
        mkdir($p->islands());
        file_put_contents($p->islands() . '/main.tsx', 'a');
        $banner = '/*! chat-cms-islands src=' . IslandFingerprint::src($p) . ' build=' . str_repeat('0', 64) . " */\n";
        file_put_contents($p->templates() . '/islands.js', $banner . 'x');
        file_put_contents($p->templates() . '/islands.css', $banner . '.x{}');
        $r = self::byId($this->checks())['islands_built'];
        self::assertSame('ok', $r->status, $r->message);
        self::assertSame('The islands bundle matches app/islands/', $r->message);

        file_put_contents($p->islands() . '/main.tsx', 'edited');
        $r = self::byId($this->checks())['islands_built'];
        self::assertSame('fail', $r->status);
        self::assertSame('app/templates/islands.js or islands.css is out of date or was built by scripts/js --watch: run scripts/js and upload app/islands/ and app/templates/ together', $r->message);
    }

    public function test_pointer_repair_is_reported(): void
    {
        $this->checks();
        $p = $this->site->paths;
        // a second release folder to point at
        mkdir($p->rendered('r_0000'));
        $link = $p->public . '/releases/current';
        unlink($link);
        symlink('r_0000', $link);

        $r = self::byId($this->checks())['pointer'];
        self::assertSame('warn', $r->status);
        self::assertSame('r_0001', basename((string) readlink($link)));
        self::assertSame('ok', self::byId($this->checks())['pointer']->status);
        $audit = array_map(static fn (array $e): string => (string) $e['action'], (new AuditLog($p, new FixedClock('2026-12-04T10:00:00Z')))->read());
        self::assertContains('release.repair', $audit);

        unlink($p->public . '/releases/.live');
        $r = self::byId($this->checks())['pointer'];
        self::assertSame('warn', $r->status);
        self::assertFileExists($p->public . '/releases/.live');
    }

    public function test_pointer_not_touched_while_a_publish_runs(): void
    {
        $this->checks();
        $p = $this->site->paths;
        mkdir($p->rendered('r_0000'));
        $link = $p->public . '/releases/current';
        unlink($link);
        symlink('r_0000', $link);
        $h = LockFile::open($p->locks() . '/publish.lock');
        self::assertTrue(flock($h, LOCK_EX | LOCK_NB));
        try {
            $r = self::byId($this->checks())['pointer'];
        } finally {
            fclose($h);
        }
        self::assertSame('ok', $r->status);
        self::assertStringContainsString('publish is running', $r->message);
        self::assertSame('r_0000', basename((string) readlink($link)), 'no mutation');
    }

    public function test_outdated_htaccess_pointer_file_is_refreshed_and_reported(): void
    {
        $this->checks();
        $p = $this->site->paths;
        file_put_contents($p->data . '/live-mode', "htaccess\n");
        unlink($p->public . '/releases/current');
        $file = $p->public . '/releases/.htaccess';
        file_put_contents($file, "RewriteEngine On\nRewriteRule ^current/(.*)\$ r_0001/\$1 [L]\n");

        $r = self::byId($this->checks())['pointer'];
        self::assertSame('warn', $r->status);
        self::assertStringContainsString('REDIRECT_STATUS', (string) file_get_contents($file));
        self::assertSame('ok', self::byId($this->checks())['pointer']->status);
    }

    public function test_content_valid_lists_at_most_ten_entries(): void
    {
        $clock = new FixedClock('2026-12-04T10:00:00Z');
        $app = App::boot($this->site->paths, new Config('https://example.com', false, 20, []), $clock);
        (new Setup($app, $clock))->run(fromShell: true);
        for ($i = 1; $i <= 12; $i++) {
            $id = sprintf('p%02d', $i);
            $app->draft->save(Actors::publisher(), 'page', $id, ['slug' => $id, 'title' => 'T', 'description' => 'D', 'blocks' => []], null);
        }
        $schema = (string) file_get_contents($this->site->paths->schemaFile());
        $schema = str_replace("'required' => ['title', 'description', 'blocks'],", "'required' => ['title', 'description', 'blocks', 'subtitle'],", $schema);
        $schema = str_replace("'description' => ['type' => 'string', 'maxLength' => 160],", "'description' => ['type' => 'string', 'maxLength' => 160], 'subtitle' => ['type' => 'string'],", $schema);
        file_put_contents($this->site->paths->schemaFile(), $schema);

        $r = self::byId($this->checks())['content_valid'];
        self::assertSame('fail', $r->status);
        self::assertSame(10, substr_count($r->message, 'page/'));
        self::assertMatchesRegularExpression('/and \d+ more/', $r->message);
    }

    public function test_no_live_release_fails_pointer(): void
    {
        $r = self::byId($this->checks(install: false))['pointer'];
        self::assertSame('fail', $r->status);
    }

    public function test_messages_have_no_paths(): void
    {
        $dir = $this->site->paths->data . '/auth/keys';
        mkdir($dir, 0755, true);
        file_put_contents("$dir/private.pem", 'x');
        chmod("$dir/private.pem", 0644);
        $this->site->writeTemplate('bad.html.twig', '{{ x|raw }}');
        foreach ($this->checks(['signin' => ['provider' => 'dev']])->run() as $r) {
            self::assertStringNotContainsString($this->site->root(), $r->message, $r->id);
            self::assertStringNotContainsString('/tmp/', $r->message, $r->id);
        }
    }
}
