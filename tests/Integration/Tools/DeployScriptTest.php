<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Tools;

use ChatCms\Fs;
use ChatCms\Tests\Support\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs scripts/deploy against a fake server: a temporary HOME holding an installed site, reached through
 * tests/Support/fake-ssh (DEPLOY_SSH), so the real rsync and the real `cms` commands run. DEPLOY_SOURCE hands the
 * script a prepared folder instead of building the release zip.
 */
final class DeployScriptTest extends TestCase
{
    private const string REPO = __DIR__ . '/../../..';

    private string $root;
    private string $home;
    private string $source;
    /** Paths of this layout, relative to HOME. */
    private string $app;
    private string $public;

    protected function setUp(): void
    {
        if (trim((string) shell_exec('command -v rsync')) === '') {
            self::markTestSkipped('rsync is not installed (docker compose build dev)');
        }
        $this->root = sys_get_temp_dir() . '/chatcms-deploy-' . bin2hex(random_bytes(6));
        $this->home = "$this->root/home";
        $this->source = "$this->root/source";
        mkdir($this->home, 0777, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            Fs::removeTree($this->root);
        }
    }

    public function test_missing_target_is_refused_before_anything(): void
    {
        $this->server();
        $before = $this->snapshot();
        [$code, , $err] = $this->deploy(['DEPLOY_TARGET' => null], '--dry-run');
        self::assertSame(2, $code, $err);
        self::assertStringContainsString('DEPLOY_TARGET', $err);
        self::assertSame($before, $this->snapshot());
    }

    /** @return array<string, array{array<string, string>}> */
    public static function unsafeSettings(): array
    {
        return [
            'target as an ssh option' => [['DEPLOY_TARGET' => '-oProxyCommand=x']],
            'target with a space' => [['DEPLOY_TARGET' => 'user@host x']],
            'app path with ..' => [['DEPLOY_APP' => '../app']],
            'web root equal to app' => [['DEPLOY_PUBLIC' => 'app']],
            'web root inside app' => [['DEPLOY_PUBLIC' => 'app/public']],
            'plain http url' => [['DEPLOY_URL' => 'http://example.com']],
            'newline in a path' => [['DEPLOY_APP' => "a\nb"]],
            'dot segment in a path' => [['DEPLOY_PUBLIC' => './app/www']],
            'tilde in a path' => [['DEPLOY_APP' => '~/app']],
            'port not a number' => [['DEPLOY_PORT' => '22; rm -rf ~']],
        ];
    }

    /** @param array<string, string> $env */
    #[DataProvider('unsafeSettings')]
    public function test_unsafe_settings_are_refused(array $env): void
    {
        $this->server();
        $before = $this->snapshot();
        [$code, , $err] = $this->deploy($env, '--yes');
        self::assertSame(2, $code, $err);
        self::assertSame($before, $this->snapshot());
    }

    public function test_old_server_php_is_refused_before_the_build(): void
    {
        $this->server();
        [$code, , $err] = $this->deploy(['DEPLOY_PHP' => '/bin/false'], '--dry-run');
        self::assertSame(1, $code, $err);
        self::assertStringContainsString('DEPLOY_PHP', $err);
    }

    public function test_server_php_older_than_8_3_is_refused_before_the_build(): void
    {
        $this->server();
        $php = $this->fakePhp('[ "$1" = -v ] && { echo "PHP 8.2.29 (cli) (built: Jan  1 2026 00:00:00) (NTS)"; exit 0; }');
        [$code, , $err] = $this->deploy(['DEPLOY_PHP' => $php], '--dry-run');
        self::assertSame(1, $code, $err);
        self::assertStringContainsString('DEPLOY_PHP', $err);
        self::assertStringContainsString('8.2.29', $err);
    }

    /** Some hosts' `php` is a wrapper that runs scripts and answers -v, but refuses other options such as -r. */
    public function test_server_php_wrapper_that_refuses_options_is_accepted(): void
    {
        $this->server();
        $php = $this->fakePhp('case "$1" in -v) ;; -*) echo "Passing parameters to PHP interpreter is not allowed"; exit 1 ;; esac');
        [$code, $out, $err] = $this->deploy(['DEPLOY_PHP' => $php], '--dry-run');
        self::assertSame(0, $code, $out . $err);
    }

    public function test_dry_run_lists_changes_and_deletions_and_changes_nothing(): void
    {
        $this->server();
        $before = $this->snapshot();
        [$code, $out, $err] = $this->deploy([], '--dry-run');
        self::assertSame(0, $code, $err);
        self::assertMatchesRegularExpression('/Will be deleted from app\/ \(1\):\n.*src\/Obsolete\.php/', $out);
        self::assertStringContainsString('src/NewThing.php', $out);
        self::assertStringContainsString('index.php', $out);
        self::assertSame($before, $this->snapshot());
    }

    public function test_settings_come_from_deploy_env_and_environment_wins(): void
    {
        $this->server();
        $file = "$this->root/deploy.env";
        file_put_contents($file, "# comment\nDEPLOY_TARGET=test@server\nDEPLOY_APP=wrong\n");
        [$code, $out, $err] = $this->deploy(['DEPLOY_TARGET' => null, 'DEPLOY_APP' => 'app', 'DEPLOY_ENV_FILE' => $file], '--dry-run');
        self::assertSame(0, $code, $err);
        self::assertStringContainsString('src/Obsolete.php', $out);
    }

    public function test_without_a_terminal_and_without_yes_nothing_changes(): void
    {
        $this->server();
        $before = $this->snapshot();
        [$code, , $err] = $this->deploy([]);
        self::assertSame(1, $code, $err);
        self::assertStringContainsString('--yes', $err);
        self::assertSame($before, $this->snapshot());
    }

    /** @return array<string, array{string}> */
    public static function layouts(): array
    {
        return ['next-to' => ['next-to'], 'inside' => ['inside'], 'www' => ['www'], 'spaces' => ['spaces']];
    }

    #[DataProvider('layouts')]
    public function test_deploy_keeps_server_only_files_and_renders(string $layout): void
    {
        $this->server($layout);
        $app = "$this->home/$this->app";
        $public = "$this->home/$this->public";
        $config = (string) file_get_contents("$app/config.php");
        $before = $this->snapshot();
        $data = array_filter($before, static fn (string $k): bool => str_contains("/$k", '/data/'), ARRAY_FILTER_USE_KEY);
        self::assertNotSame([], $data);

        [$code, $out, $err] = $this->deploy([], '--yes');
        self::assertSame(0, $code, $out . $err);

        self::assertSame($config, file_get_contents("$app/config.php"));
        $after = $this->snapshot();
        // The render appends to the audit log and adds release records; the sync never removes or rewrites data/.
        foreach ($data as $file => $hash) {
            self::assertArrayHasKey($file, $after, "$file was removed");
            if (str_contains($file, '/entries/')) {
                self::assertSame($hash, $after[$file], "$file changed");
            }
        }
        self::assertFileExists("$public/releases/r_0001/index.html");
        self::assertFileExists("$public/releases/.live");
        self::assertSame('uploaded', file_get_contents("$public/media/m_000000000001.jpg"));
        self::assertFileDoesNotExist("$app/src/Obsolete.php");
        self::assertFileExists("$app/src/NewThing.php");
        self::assertStringEndsWith("// v2\n", (string) file_get_contents("$public/index.php"));
        self::assertFileExists("$public/releases/r_0002/index.html", 'rendered into this layout\'s web root');
        self::assertDirectoryDoesNotExist("$this->home/releases");
    }

    /**
     * Some hosts lock the SSH session into the web space: it starts in the account's folder, but HOME names a path
     * outside it that doesn't exist there, so `cd ~` fails. Paths are relative to the folder the session starts in,
     * as for rsync.
     */
    public function test_deploy_works_when_the_server_home_variable_is_unusable(): void
    {
        $this->server('inside');
        [$code, $out, $err] = $this->deploy(['FAKE_SSH_HOME' => "$this->root/no-such-home"], '--yes');
        self::assertSame(0, $code, $out . $err);
        self::assertFileExists("$this->home/$this->public/releases/r_0002/index.html");
    }

    public function test_not_installed_site_gets_files_but_no_render(): void
    {
        $this->server(install: false);
        [$code, $out, $err] = $this->deploy([], '--yes');
        self::assertSame(0, $code, $out . $err);
        self::assertStringContainsString('/setup', $out);
        self::assertStringContainsString('cms init', $out);
        self::assertFileExists("$this->home/app/src/NewThing.php");
        self::assertSame([], glob("$this->home/public_html/releases/r_*") ?: []);
    }

    public function test_check_failures_are_warnings(): void
    {
        $this->server();
        // A stylesheet source that no longer matches the built site.css: `cms check` reports styles_built as FAIL.
        file_put_contents("$this->source/app/styles/site.css", "\n/* edited */\n", FILE_APPEND);
        [$code, $out, $err] = $this->deploy([], '--yes');
        self::assertSame(0, $code, $out . $err);
        self::assertStringContainsString('FAIL', $out . $err);
        self::assertStringContainsString('warning', $err);
    }

    public function test_unreachable_url_fails_after_deploying(): void
    {
        $this->server();
        [$code, $out, $err] = $this->deploy(['DEPLOY_URL' => 'https://127.0.0.1:9'], '--yes');
        self::assertSame(1, $code, $out . $err);
        self::assertStringContainsString('already deployed', $err);
        self::assertFileExists("$this->home/public_html/releases/r_0002/index.html");
    }

    public function test_an_empty_environment_variable_does_not_hide_deploy_env(): void
    {
        // GitHub sets every listed variable, unset ones as empty strings.
        $this->server();
        $file = "$this->root/deploy.env";
        file_put_contents($file, "DEPLOY_TARGET=test@server\n");
        [$code, , $err] = $this->deploy(['DEPLOY_TARGET' => '', 'DEPLOY_ENV_FILE' => $file], '--dry-run');
        self::assertSame(0, $code, $err);
    }

    /** Settings whose strings look fine but name the wrong folders on the server: refused before any sync. */
    public function test_settings_that_resolve_to_dangerous_folders_are_refused(): void
    {
        $this->server();
        mkdir("$this->home/keep");
        file_put_contents("$this->home/keep/precious", 'x');
        $before = $this->snapshot();
        foreach ([
            'app is the home folder' => ['DEPLOY_APP' => '.'],
            'app is the home folder, absolute' => ['DEPLOY_APP' => $this->home],
            'app is not a chat-cms app' => ['DEPLOY_APP' => 'keep'],
            'web root inside app, absolute' => ['DEPLOY_PUBLIC' => "$this->home/app/www"],
            'data inside app' => ['DEPLOY_DATA' => 'app/data'],
            'missing web root next to an installed app' => ['DEPLOY_PUBLIC' => 'publichtml'],
            'missing data folder' => ['DEPLOY_DATA' => 'nodata'],
        ] as $case => $env) {
            if (str_contains($case, 'inside app')) {
                @mkdir("$this->home/app/www");
                @mkdir("$this->home/app/data");
            }
            [$code, $out, $err] = $this->deploy($env, '--yes');
            self::assertNotSame(0, $code, "$case: $out$err");
            self::assertStringNotContainsString('Files synced', $out, $case);
            @rmdir("$this->home/app/www");
            @rmdir("$this->home/app/data");
            self::assertSame($before, $this->snapshot(), $case);
        }
    }

    public function test_preview_lists_only_files_whose_content_changed(): void
    {
        // The release zip gives every file the build time, so times can't tell what changed.
        $this->server();
        exec('find ' . escapeshellarg($this->source) . ' -exec touch -h -d @1577836800 {} +', $o, $c);
        self::assertSame(0, $c);
        [$code, $out, $err] = $this->deploy([], '--dry-run');
        self::assertSame(0, $code, $err);
        self::assertStringContainsString("Will change in app/ (1):\n  src/NewThing.php\n", $out);
        self::assertStringContainsString("Will change in public_html/ (1):\n  index.php\n", $out);
    }

    public function test_rsync_without_secluded_args_is_refused(): void
    {
        // macOS ships openrsync / rsync 2.6, which lack the -s the deploy relies on for paths with spaces.
        $this->server();
        $bin = "$this->root/bin";
        mkdir($bin);
        file_put_contents("$bin/rsync", "#!/bin/sh\necho 'openrsync: protocol version 29'\n");
        chmod("$bin/rsync", 0755);
        [$code, , $err] = $this->deploy(['PATH' => "$bin:" . getenv('PATH')], '--dry-run');
        self::assertSame(1, $code, $err);
        self::assertStringContainsString('rsync 3', $err);
    }

    /**
     * Builds the fake server under HOME (an installed site) and the source folder to deploy.
     * Layouts: next-to (~/app, ~/public_html), inside (~/public_html/app), www (~/app, ~/www), spaces (~/my site/…).
     */
    private function server(string $layout = 'next-to', bool $install = true): void
    {
        [$this->app, $this->public] = match ($layout) {
            'next-to' => ['app', 'public_html'],
            'inside' => ['public_html/app', 'public_html'],
            'www' => ['app', 'www'],
            'spaces' => ['my site/app', 'my site/public_html'],
        };
        $app = "$this->home/$this->app";
        $public = "$this->home/$this->public";
        $this->copyApp($app);
        file_put_contents("$app/config.php", "<?php return ['base_url' => 'http://localhost:8080'];\n");
        $this->copyPublic($public);
        if ($install) {
            $out = [];
            exec('CHATCMS_PUBLIC=' . escapeshellarg($public) . ' php ' . escapeshellarg("$app/bin/cms") . ' init 2>&1', $out, $code);
            self::assertSame(0, $code, implode("\n", $out));
            file_put_contents("$public/media/m_000000000001.jpg", 'uploaded');
        }
        file_put_contents("$app/src/Obsolete.php", "<?php // dropped by the new version\n");

        $this->copyApp("$this->source/app");
        file_put_contents("$this->source/app/src/NewThing.php", "<?php // new in this version\n");
        $this->copyPublic("$this->source/public_html");
        file_put_contents("$this->source/public_html/index.php", "\n// v2\n", FILE_APPEND);
    }

    private function copyApp(string $to): void
    {
        $repo = realpath(self::REPO . '/app');
        mkdir($to, 0777, true);
        foreach (['bin', 'src', 'templates', 'templates-system', 'styles'] as $dir) {
            exec('cp -R ' . escapeshellarg("$repo/$dir") . ' ' . escapeshellarg("$to/$dir"), $o, $code);
            self::assertSame(0, $code);
        }
        copy("$repo/schema.php", "$to/schema.php");
        copy("$repo/seed.php", "$to/seed.php");
        copy("$repo/.htaccess", "$to/.htaccess");
        symlink("$repo/vendor", "$to/vendor");
    }

    private function copyPublic(string $to): void
    {
        $repo = realpath(self::REPO . '/public_html');
        mkdir("$to/media", 0777, true);
        copy("$repo/index.php", "$to/index.php");
        copy("$repo/.htaccess", "$to/.htaccess");
        copy("$repo/media/.htaccess", "$to/media/.htaccess");
    }

    /** A `php` for DEPLOY_PHP: runs $prelude (sh), then hands its arguments to the real php. Returns its path. */
    private function fakePhp(string $prelude): string
    {
        $path = "$this->root/fake-php";
        file_put_contents($path, "#!/bin/sh\n$prelude\nexec php \"\$@\"\n");
        chmod($path, 0755);
        return $path;
    }

    /**
     * Runs scripts/deploy with the fake ssh and the prepared source; stdin is a pipe, never a terminal.
     * A null value removes the variable.
     *
     * @param array<string, string|null> $env
     * @return array{int, string, string}
     */
    private function deploy(array $env, string ...$args): array
    {
        $vars = array_merge([
            'PATH' => (string) getenv('PATH'),
            'HOME' => $this->home,
            'DEPLOY_SSH' => realpath(self::REPO . '/tests/Support/fake-ssh'),
            'DEPLOY_SOURCE' => $this->source,
            'DEPLOY_ENV_FILE' => "$this->root/none.env",
            'DEPLOY_TARGET' => 'test@server',
            'DEPLOY_APP' => $this->app,
            'DEPLOY_PUBLIC' => $this->public,
        ], $env);
        $vars = array_filter($vars, static fn (?string $v): bool => $v !== null);
        // proc_open leaves out variables whose value is empty: those go through env(1) instead.
        $empty = array_keys(array_filter($vars, static fn (string $v): bool => $v === ''));
        $cmd = array_merge(
            $empty === [] ? [] : ['env', ...array_map(static fn (string $k): string => "$k=", $empty)],
            [realpath(self::REPO . '/scripts/deploy') ?: self::REPO . '/scripts/deploy'],
            $args,
        );
        return Process::run($cmd, $this->root, $vars);
    }

    /** @return array<string, string> every file under HOME (symlinks not followed) => its hash */
    private function snapshot(): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->home, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            $path = $f->getPathname();
            if (str_contains($path, '/vendor/')) {
                continue;
            }
            $files[substr($path, strlen($this->home) + 1)] = $f->isLink() ? 'link:' . readlink($path) : (string) hash_file('sha256', $path);
        }
        ksort($files);
        return $files;
    }
}
