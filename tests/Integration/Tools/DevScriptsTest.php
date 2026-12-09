<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Tools;

use ChatCms\Fs;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real scripts/test, scripts/lint and scripts/js with tests/Support/fake-php, fake-pnpm and fake-docker
 * (CHATCMS_PHP_BIN, CHATCMS_PNPM_BIN, CHATCMS_DOCKER_BIN), which log how they were called instead of running anything.
 */
final class DevScriptsTest extends TestCase
{
    private const string REPO = __DIR__ . '/../../..';
    private const string MISSING = '/nonexistent/chatcms-no-such-binary';

    private string $dir;
    /** The version scripts/release builds in a test, so tearDown can remove its dist/ folder. */
    private ?string $release = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/chatcms-devscripts-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        Fs::removeTree($this->dir);
        if ($this->release !== null) {
            Fs::removeTree(self::REPO . "/dist/chat-cms-$this->release");
            Fs::removeTree(self::REPO . "/dist/.build-$this->release");
        }
    }

    public function test_qualifying_local_php_runs_phpunit_locally(): void
    {
        [$code, $log, $err] = $this->runScript('test', ['--filter', 'a b'], $this->localPhp());
        self::assertSame(0, $code, $err);
        self::assertSame("php\napp/vendor/bin/phpunit\n--filter\na b\n--\n", $log);
        self::assertStringContainsString('test: local PHP 8.6.0', $err);
    }

    public function test_docker_flag_forces_the_container(): void
    {
        [$code, $log, $err] = $this->runScript('test', ['--docker', '--filter', 'x'], $this->localPhp());
        self::assertSame(0, $code, $err);
        self::assertSame("docker\ncompose\nrun\n--rm\ndev\napp/vendor/bin/phpunit\n--filter\nx\n--\n", $log);
        self::assertStringContainsString('test: Docker dev container', $err);
    }

    public function test_docker_env_forces_the_container(): void
    {
        [$code, $log, $err] = $this->runScript('test', [], $this->localPhp() + ['CHATCMS_DOCKER' => '1']);
        self::assertSame(0, $code, $err);
        self::assertStringStartsWith("docker\n", $log);
    }

    public function test_docker_flag_later_goes_to_the_tool(): void
    {
        [$code, $log, $err] = $this->runScript('test', ['--filter', 'x', '--docker'], $this->localPhp());
        self::assertSame(0, $code, $err);
        self::assertStringStartsWith("php\n", $log);
        self::assertStringEndsWith("--docker\n--\n", $log);
    }

    public function test_unqualified_php_falls_back_and_says_why(): void
    {
        $env = ['FAKE_PHP_CHECK_OUT' => 'PHP 8.6.0 has gd without WebP support', 'FAKE_PHP_CHECK_STATUS' => '1'];
        [$code, $log, $err] = $this->runScript('test', [], $env);
        self::assertSame(0, $code, $err);
        self::assertStringStartsWith("docker\n", $log);
        self::assertStringContainsString('test: local PHP 8.6.0 has gd without WebP support; using Docker', $err);
    }

    public function test_missing_php_falls_back(): void
    {
        [$code, $log, $err] = $this->runScript('test', [], ['CHATCMS_PHP_BIN' => self::MISSING]);
        self::assertSame(0, $code, $err);
        self::assertStringStartsWith("docker\n", $log);
        self::assertStringContainsString('test: no local PHP; using Docker', $err);
    }

    public function test_neither_fails_with_both_ways_out(): void
    {
        [$code, $log, $err] = $this->runScript('test', [], ['CHATCMS_PHP_BIN' => self::MISSING, 'CHATCMS_DOCKER_BIN' => self::MISSING]);
        self::assertSame(2, $code, $err);
        self::assertSame('', $log);
        self::assertStringContainsString('PHP 8.3+', $err);
        self::assertStringContainsString('Docker', $err);
        self::assertStringContainsString('no local PHP', $err);
    }

    public function test_forced_docker_without_docker_fails(): void
    {
        $env = $this->localPhp() + ['CHATCMS_DOCKER' => '1', 'CHATCMS_DOCKER_BIN' => self::MISSING];
        [$code, $log, $err] = $this->runScript('test', [], $env);
        self::assertSame(2, $code, $err);
        self::assertSame('', $log);
        self::assertStringContainsString('test: Docker was requested but is not installed', $err);
    }

    public function test_check_warnings_stay_out_of_the_status_line(): void
    {
        $env = $this->localPhp() + ['FAKE_PHP_CHECK_STDERR' => 'PHP Warning:  PHP Startup: Unable to load nosuch',
            'FAKE_PHP_CHECK_PREFIX' => 'Warning: PHP Startup: Unable to load nosuch'];
        [$code, , $err] = $this->runScript('test', [], $env);
        self::assertSame(0, $code, $err);
        self::assertStringStartsWith("test: local PHP 8.6.0\n", $err);
        self::assertStringNotContainsString('nosuch', $err);
    }

    public function test_failing_check_without_output_still_falls_back(): void
    {
        $env = ['FAKE_PHP_CHECK_OUT' => '', 'FAKE_PHP_CHECK_STATUS' => '255'];
        [$code, $log, $err] = $this->runScript('test', [], $env);
        self::assertSame(0, $code, $err);
        self::assertStringStartsWith("docker\n", $log);
        self::assertStringContainsString('test: local PHP cannot run tools/dev-php-check.php; using Docker', $err);
    }

    /** @return array<string, array{string, string}> */
    public static function dockerEnvValues(): array
    {
        return ['1' => ['1', 'docker'], 'true' => ['true', 'docker'], 'yes' => ['yes', 'docker'],
            'TRUE' => ['TRUE', 'docker'], '0' => ['0', 'php'], 'false' => ['false', 'php'], 'empty' => ['', 'php']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dockerEnvValues')]
    public function test_docker_env_values(string $value, string $runs): void
    {
        [$code, $log, $err] = $this->runScript('test', [], $this->localPhp() + ['CHATCMS_DOCKER' => $value]);
        self::assertSame(0, $code, $err);
        self::assertStringStartsWith("$runs\n", $log);
    }

    public function test_docker_exit_code_is_kept(): void
    {
        [$code] = $this->runScript('test', ['--docker'], ['FAKE_DOCKER_EXIT' => '4']);
        self::assertSame(4, $code);
    }

    public function test_tool_exit_code_is_kept(): void
    {
        [$code] = $this->runScript('test', [], $this->localPhp() + ['FAKE_PHP_EXIT' => '3']);
        self::assertSame(3, $code);
    }

    public function test_lint_runs_phpcs_without_a_tty_in_docker(): void
    {
        [$code, $log, $err] = $this->runScript('lint', ['--docker'], $this->localPhp());
        self::assertSame(0, $code, $err);
        self::assertSame("docker\ncompose\nrun\n--rm\n-T\ndev\napp/vendor/bin/phpcs\n--\n", $log);
        self::assertStringContainsString('lint: Docker dev container', $err);
    }

    public function test_git_hooks_run_captainhook_on_the_local_php(): void
    {
        [$code, $log, $err] = $this->runScript('captainhook', ['--configuration=captainhook.json', 'hook:commit-msg', '.git/COMMIT_EDITMSG'], $this->localPhp());
        self::assertSame(0, $code, $err);
        self::assertSame("php\napp/vendor/bin/captainhook\n--configuration=captainhook.json\nhook:commit-msg\n.git/COMMIT_EDITMSG\n--\n", $log);
        self::assertStringContainsString('captainhook: local PHP 8.6.0', $err);
    }

    public function test_git_hooks_fall_back_to_the_container_without_a_tty(): void
    {
        [$code, $log, $err] = $this->runScript('captainhook', ['hook:commit-msg', 'msg'], ['CHATCMS_PHP_BIN' => self::MISSING]);
        self::assertSame(0, $code, $err);
        self::assertSame("docker\ncompose\nrun\n--rm\n-T\ndev\napp/vendor/bin/captainhook\nhook:commit-msg\nmsg\n--\n", $log);
        self::assertStringContainsString('captainhook: no local PHP; using Docker', $err);
    }

    /** The installed hooks call scripts/captainhook, which picks local PHP or the container like the other scripts. */
    public function test_captainhook_config_runs_hooks_through_the_script(): void
    {
        $config = json_decode((string) file_get_contents(self::REPO . '/captainhook.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertSame(['mode' => 'shell', 'path' => 'scripts/captainhook'], $config['config']['run'] ?? null);
    }

    public function test_release_builds_on_the_local_php_and_composer(): void
    {
        [$code, $log, $err] = $this->runRelease([], $this->localPhp());
        self::assertSame(0, $code, $err);
        self::assertStringContainsString('release: local PHP 8.6.0', $err);
        self::assertStringStartsWith("composer\ninstall\n--no-dev\n", $log);
        self::assertStringContainsString("php\n-r\n", $log);
        self::assertStringContainsString("php\ntools/release-bundle.php\n", $log);
        self::assertStringNotContainsString('docker', $log);
        self::assertDirectoryExists(self::REPO . "/dist/chat-cms-$this->release");
    }

    public function test_release_without_local_composer_builds_in_the_container(): void
    {
        $env = $this->localPhp() + ['CHATCMS_COMPOSER_BIN' => self::MISSING];
        [$code, $log, $err] = $this->runRelease([], $env);
        self::assertSame(0, $code, $err);
        self::assertStringContainsString('release: local PHP 8.6.0 but no local Composer; using Docker', $err);
        self::assertSame(3, substr_count($log, "docker\ncompose\nrun\n--rm\n-T\n--no-deps\ndev\n"), $log);
        self::assertStringNotContainsString("--\nphp\n", "--\n$log", 'no call of the local php');
    }

    public function test_release_docker_flag_forces_the_container(): void
    {
        [$code, $log, $err] = $this->runRelease(['--docker'], $this->localPhp());
        self::assertSame(0, $code, $err);
        self::assertStringContainsString('release: Docker dev container', $err);
        self::assertSame(3, substr_count($log, "docker\ncompose\nrun\n--rm\n-T\n--no-deps\ndev\n"), $log);
        self::assertStringNotContainsString("--\nphp\n", "--\n$log", 'no call of the local php');
        self::assertStringNotContainsString("--\ncomposer\n", "--\n$log", 'no call of the local composer');
    }

    public function test_css_builds_with_the_local_tailwind_of_the_pinned_version(): void
    {
        [$code, $log, $err] = $this->runScript('css', [], ['FAKE_TW_VERSION' => $this->pinnedTailwind()]);
        self::assertSame(7, $code, $err);
        self::assertStringStartsWith("tailwindcss\n-i\napp/styles/site.css\n", $log);
        self::assertStringContainsString('css: local Tailwind CSS ' . $this->pinnedTailwind(), $err);
    }

    public function test_css_with_another_local_tailwind_builds_in_the_container(): void
    {
        [$code, $log, $err] = $this->runScript('css', [], ['FAKE_TW_VERSION' => '4.0.0']);
        self::assertSame(0, $code, $err);
        self::assertSame("docker\ncompose\nrun\n--rm\n-T\ndev\nscripts/css\n--\n", $log);
        self::assertStringContainsString('css: local Tailwind CSS 4.0.0, not ' . $this->pinnedTailwind() . '; using Docker', $err);
    }

    public function test_css_without_local_tailwind_watches_in_the_container(): void
    {
        [$code, $log, $err] = $this->runScript('css', ['--watch'], ['CHATCMS_TAILWIND_BIN' => self::MISSING]);
        self::assertSame(0, $code, $err);
        self::assertSame("docker\ncompose\nrun\n--rm\ndev\nscripts/css\n--watch\n--\n", $log);
        self::assertStringContainsString('css: no local Tailwind CSS; using Docker', $err);
    }

    public function test_css_docker_flag_forces_the_container(): void
    {
        [$code, $log, $err] = $this->runScript('css', ['--docker'], ['FAKE_TW_VERSION' => $this->pinnedTailwind()]);
        self::assertSame(0, $code, $err);
        self::assertSame("docker\ncompose\nrun\n--rm\n-T\ndev\nscripts/css\n--\n", $log);
        self::assertStringContainsString('css: Docker dev container', $err);
    }

    /** TAILWINDCSS names the executable to use: no container, and a wrong version is an error, not a fallback. */
    public function test_css_tailwindcss_setting_is_used_without_fallback(): void
    {
        $tw = self::REPO . '/tests/Support/fake-tailwindcss';
        [$code, $log, $err] = $this->runScript('css', [], ['TAILWINDCSS' => $tw, 'FAKE_TW_VERSION' => '4.0.0']);
        self::assertSame(1, $code, $err);
        self::assertSame('', $log);
        self::assertStringContainsString('TAILWINDCSS', $err);
        [$code, $log, $err] = $this->runScript('css', [], ['TAILWINDCSS' => $tw, 'FAKE_TW_VERSION' => $this->pinnedTailwind()]);
        self::assertSame(7, $code, $err);
        self::assertStringStartsWith("tailwindcss\n", $log);
    }

    public function test_js_uses_local_pnpm_of_the_pinned_version(): void
    {
        // The fake pnpm fails the install, so the build stops before it would touch app/templates/.
        $env = $this->localPnpm() + ['FAKE_PNPM_EXIT' => '7'];
        [$code, $log, $err] = $this->runScript('js', [], $env);
        self::assertSame(7, $code, $err);
        self::assertStringStartsWith("pnpm\ninstall\n--frozen-lockfile\n--\n", $log);
        self::assertStringNotContainsString('docker', $log);
        self::assertStringContainsString('js: local pnpm ' . $this->pinnedPnpm(), $err);
    }

    public function test_js_without_local_pnpm_falls_back_to_docker(): void
    {
        [$code, $log, $err] = $this->runScript('js', ['--watch'], ['CHATCMS_PNPM_BIN' => self::MISSING]);
        self::assertSame(0, $code, $err);
        self::assertSame("docker\ncompose\nrun\n--rm\nnode\nscripts/js\n--watch\n--\n", $log);
        self::assertStringContainsString('js: no local pnpm; using Docker', $err);
    }

    public function test_js_with_another_pnpm_version_falls_back_and_says_why(): void
    {
        [$code, $log, $err] = $this->runScript('js', [], ['FAKE_PNPM_VERSION' => '1.0.0']);
        self::assertSame(0, $code, $err);
        self::assertSame("docker\ncompose\nrun\n--rm\n-T\nnode\nscripts/js\n--\n", $log);
        self::assertStringContainsString('js: local pnpm 1.0.0, not ' . $this->pinnedPnpm() . '; using Docker', $err);
    }

    public function test_js_docker_flag_forces_the_container(): void
    {
        [$code, $log, $err] = $this->runScript('js', ['--docker', '--watch'], $this->localPnpm());
        self::assertSame(0, $code, $err);
        self::assertSame("docker\ncompose\nrun\n--rm\nnode\nscripts/js\n--watch\n--\n", $log);
        self::assertStringContainsString('js: Docker node container', $err);
    }

    public function test_js_docker_env_forces_the_container(): void
    {
        [$code, $log, $err] = $this->runScript('js', [], $this->localPnpm() + ['CHATCMS_DOCKER' => 'yes']);
        self::assertSame(0, $code, $err);
        self::assertStringStartsWith("docker\n", $log);
    }

    public function test_js_neither_fails_with_both_ways_out(): void
    {
        [$code, $log, $err] = $this->runScript('js', [], ['FAKE_PNPM_VERSION' => '1.0.0', 'CHATCMS_DOCKER_BIN' => self::MISSING]);
        self::assertSame(2, $code, $err);
        self::assertSame('', $log);
        self::assertStringContainsString('npm install -g pnpm@' . $this->pinnedPnpm(), $err);
        self::assertStringContainsString('Docker', $err);
        self::assertStringContainsString('local pnpm 1.0.0', $err);
    }

    public function test_js_forced_docker_without_docker_fails(): void
    {
        $env = $this->localPnpm() + ['CHATCMS_DOCKER' => '1', 'CHATCMS_DOCKER_BIN' => self::MISSING];
        [$code, $log, $err] = $this->runScript('js', [], $env);
        self::assertSame(2, $code, $err);
        self::assertSame('', $log);
        self::assertStringContainsString('js: Docker was requested but is not installed', $err);
    }

    /** @return array<string, string> */
    private function localPnpm(): array
    {
        return ['FAKE_PNPM_VERSION' => $this->pinnedPnpm()];
    }

    private function pinnedPnpm(): string
    {
        $package = json_decode((string) file_get_contents(self::REPO . '/package.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertIsString($package['packageManager'] ?? null);
        self::assertSame(1, preg_match('/^pnpm@(.+)$/', $package['packageManager'], $m));
        return $m[1];
    }

    /** @return array<string, string> */
    /**
     * Runs scripts/release --dir with the fakes, under a version of its own (its dist/ folder is removed in tearDown).
     *
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{int, string, string}
     */
    private function runRelease(array $args, array $env): array
    {
        $this->release = 'devscripts-' . bin2hex(random_bytes(4));
        return $this->runScript('release', [...$args, '--dir', $this->release], $env);
    }

    private function pinnedTailwind(): string
    {
        preg_match('/^version (\S+)$/m', (string) file_get_contents(self::REPO . '/app/styles/tailwind.lock'), $m);
        return $m[1] ?? self::fail('app/styles/tailwind.lock has no version line');
    }

    private function localPhp(): array
    {
        return ['FAKE_PHP_CHECK_OUT' => '8.6.0', 'FAKE_PHP_CHECK_STATUS' => '0'];
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{int, string, string} exit code, the fakes' log, stderr
     */
    private function runScript(string $script, array $args, array $env): array
    {
        $log = "$this->dir/log";
        $env += [
            'CHATCMS_PHP_BIN' => self::REPO . '/tests/Support/fake-php',
            'CHATCMS_PNPM_BIN' => self::REPO . '/tests/Support/fake-pnpm',
            'CHATCMS_COMPOSER_BIN' => self::REPO . '/tests/Support/fake-composer',
            'CHATCMS_TAILWIND_BIN' => self::REPO . '/tests/Support/fake-tailwindcss',
            'CHATCMS_DOCKER_BIN' => self::REPO . '/tests/Support/fake-docker',
        ];
        $env += ['FAKE_LOG' => $log, 'PATH' => (string) getenv('PATH'), 'HOME' => $this->dir];
        $cmd = array_merge([self::REPO . "/scripts/$script"], $args);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        return [$code, is_file($log) ? (string) file_get_contents($log) : '', $err];
    }
}
