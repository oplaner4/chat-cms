<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\TokenFamilies;
use ChatCms\Paths;
use ChatCms\Role;
use ChatCms\Store\AuditLog;
use ChatCms\Store\WriteLock;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\Process;
use ChatCms\Tests\Support\TempSite;
use ChatCms\Users\ManagedUser;
use ChatCms\Users\UserStore;
use PHPUnit\Framework\TestCase;

/**
 * Runs a copy of app/bin/cms in a temp app/ (the demo schema and templates, its own config.php,
 * vendor/ linked to the repository's) with CHATCMS_DATA/CHATCMS_PUBLIC pointing into the temp site.
 */
final class CliTest extends TestCase
{
    private TempSite $site;
    private string $tmpData;
    private string $tmpPublic;
    private bool $debug = false;
    /** @var list<string> php -d options for the cms process */
    private array $phpOptions = [];

    protected function setUp(): void
    {
        $this->site = TempSite::createDemo();
        $app = $this->site->paths->app;
        $repoApp = dirname(__DIR__, 2) . '/app';
        mkdir("$app/bin");
        copy("$repoApp/bin/cms", "$app/bin/cms");
        symlink("$repoApp/vendor", "$app/vendor");
        // The sign-in pages ship with the code (revoke-user boots the auth wiring).
        mkdir("$app/templates-system");
        foreach (glob("$repoApp/templates-system/*.twig") ?: [] as $t) {
            copy($t, "$app/templates-system/" . basename($t));
        }
        file_put_contents("$app/config.php", "<?php return ['base_url' => 'http://localhost:8080'];\n");
        // Env overrides point somewhere other than the defaults next to app/, to prove they are honoured.
        $this->tmpData = $this->site->root() . '/elsewhere/data';
        $this->tmpPublic = $this->site->root() . '/elsewhere/public_html';
        mkdir($this->tmpPublic, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_init_then_status_then_render(): void
    {
        [$code, $out, $err] = $this->cms('init');
        self::assertSame(0, $code, $err);
        self::assertStringContainsString('Installed. Live release: r_0001', $out);
        self::assertFileExists($this->tmpData . '/installed');
        self::assertFileExists($this->tmpPublic . '/releases/r_0001/index.html');
        self::assertDirectoryDoesNotExist($this->site->paths->data . '/releases');

        [$code, $out] = $this->cms('status');
        self::assertSame(0, $code);
        self::assertSame(
            "Live release: r_0001\nPointer: symlink\nDraft revision: 4\nUnpublished changes: 0\nCode changed: no\n",
            $out,
        );

        [$code, $out, $err] = $this->cms('render');
        self::assertSame(0, $code, $err);
        self::assertStringContainsString('r_0002', $out);
        self::assertStringContainsString('Live release: r_0002', $this->cms('status')[1]);
    }

    /** What shared hosts commonly put in disable_functions; PHP 8 then has no such functions at all. */
    public function test_init_works_with_the_functions_shared_hosts_disable(): void
    {
        $this->phpOptions = ['disable_functions=link,symlink,exec,shell_exec,system,passthru,proc_open,popen,'
            . 'putenv,set_time_limit,ignore_user_abort,disk_free_space,getmypid,fsync,parse_ini_file,show_source'];
        [$code, $out, $err] = $this->cms('init');
        self::assertSame(0, $code, $out . $err);
        self::assertStringContainsString('Installed. Live release: r_0001', $out);
        self::assertFileExists($this->tmpPublic . '/releases/r_0001/index.html');
        self::assertStringContainsString("Pointer: htaccess\n", $this->cms('status')[1]);
    }

    public function test_check_prints_results_and_exits_1_on_fail(): void
    {
        [$code, $out] = $this->cms('check');
        self::assertSame(1, $code, 'no live release before install');
        self::assertStringContainsString('FAIL pointer: There is no live release', $out);

        $this->cms('init');
        [$code, $out, $err] = $this->cms('check');
        self::assertSame(0, $code, $out . $err);
        self::assertStringContainsString('OK   php_version:', $out);
        self::assertStringContainsString('OK   pointer:', $out);
    }

    public function test_gc_prints_the_counts(): void
    {
        $this->cms('init');
        [$code, $out, $err] = $this->cms('gc');
        self::assertSame(0, $code, $err);
        self::assertSame("auth_records: 0\nstale_releases: 0\nretention: 0\nabandoned_media: 0\nstaging: 0\nexports: 0\n", $out);
    }

    public function test_status_before_install_and_after_code_change(): void
    {
        [$code, $out] = $this->cms('status');
        self::assertSame(0, $code);
        self::assertStringContainsString("Live release: none\n", $out);
        self::assertStringContainsString("Code changed: no\n", $out);

        $this->cms('init');
        file_put_contents($this->site->paths->templates() . '/404.html.twig', "{% extends 'layout.html.twig' %}\n{% block content %}<h1>Gone</h1>{% endblock %}\n");
        self::assertStringContainsString("Code changed: yes\n", $this->cms('status')[1]);
    }

    public function test_init_ignores_allow_setup_and_refuses_when_installed(): void
    {
        file_put_contents($this->site->paths->app . '/config.php', "<?php return ['base_url' => 'http://localhost:8080', 'allow_setup' => false];\n");
        [$code, $out, $err] = $this->cms('init');
        self::assertSame(0, $code, $err);
        self::assertStringContainsString('Installed. Live release: r_0001', $out);

        [$code, $out, $err] = $this->cms('init');
        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertSame("Error: Already installed\n", $err);
        self::assertFileDoesNotExist($this->tmpData . '/releases/r_0002.json');
    }

    public function test_errors_exit_non_zero(): void
    {
        $this->cms('init');
        [$code, $out, $err] = $this->cms('init');
        self::assertSame(1, $code);
        self::assertStringContainsString('Error: Already installed', $err);
        self::assertSame('', $out);

        [$code, , $err] = $this->cms('nope');
        self::assertSame(2, $code);
        self::assertStringContainsString('Usage:', $err);
        self::assertSame(2, $this->cms()[0]);
    }

    public function test_revoke_user_ends_tokens_and_sessions(): void
    {
        $this->cms('init');
        $paths = new Paths($this->site->paths->app, $this->tmpData, $this->tmpPublic);
        $clock = new FixedClock(gmdate('Y-m-d\TH:i:s\Z')); // the CLI runs on the real clock
        $store = new AuthStore($paths, $clock);
        $families = new TokenFamilies($store, $clock, new AuditLog($paths, $clock));
        $bobA = $families->start('github:8', 'c_000000000000000000000001', 'http://localhost:8080/mcp');
        $bobB = $families->start('github:8', 'c_000000000000000000000002', 'http://localhost:8080/mcp');
        $alice = $families->start('github:7', 'c_000000000000000000000001', 'http://localhost:8080/mcp');
        foreach (['b1' => '8', 'b2' => '8', 'a1' => '7'] as $id => $uid) {
            $store->put('sessions', $id, ['provider' => 'github', 'uid' => $uid, 'name' => 'x', 'created_at' => 0], 3600);
        }

        [$code, $out, $err] = $this->cms('revoke-user', 'github:8');
        self::assertSame(0, $code, $err);
        self::assertSame("Revoked 2 token families and 2 sessions for github:8\n", $out);
        self::assertNotNull($store->get('oauth_families', $bobA)['revoked_at']);
        self::assertNotNull($store->get('oauth_families', $bobB)['revoked_at']);
        self::assertNull($store->get('oauth_families', $alice)['revoked_at']);
        self::assertNull($store->get('sessions', 'b1'));
        self::assertNull($store->get('sessions', 'b2'));
        self::assertNotNull($store->get('sessions', 'a1'));
        $rows = (new AuditLog($paths, $clock))->read(10, null, 'user.revoked');
        self::assertCount(1, $rows);
        self::assertNull($rows[0]['userId']);
        self::assertSame(['user' => 'github:8', 'families' => 2, 'sessions' => 2], $rows[0]['details']);

        // Argument validation: exactly one provider:id.
        self::assertSame(2, $this->cms('revoke-user')[0]);
        self::assertSame(2, $this->cms('revoke-user', 'bob')[0]);
        self::assertSame(2, $this->cms('revoke-user', 'github:8', 'extra')[0]);
        self::assertSame(2, $this->cms('revoke-user', 'github:')[0]);
        self::assertSame(2, $this->cms('revoke-user', ':8')[0]);

        // The id may contain colons (OIDC subjects): split on the first one.
        $urn = $families->start('oidc:urn:x:42', 'c_000000000000000000000001', 'http://localhost:8080/mcp');
        [$code, $out, $err] = $this->cms('revoke-user', 'oidc:urn:x:42');
        self::assertSame(0, $code, $err);
        self::assertSame("Revoked 1 token families and 0 sessions for oidc:urn:x:42\n", $out);
        self::assertNotNull($store->get('oauth_families', $urn)['revoked_at']);
    }

    public function test_revoke_user_warns_when_still_on_the_chat_list(): void
    {
        $this->cms('init');
        $paths = new Paths($this->site->paths->app, $this->tmpData, $this->tmpPublic);
        $store = new UserStore($paths, new WriteLock($paths));
        $store->update(static fn (array $all): array => [[...$all, new ManagedUser('bob@example.org', Role::Admin, 'Bob', 'github', '8', 'github:7', '2026-12-01T10:00:00Z', '2026-12-02T10:00:00Z')], null]);

        [$code, $out, $err] = $this->cms('revoke-user', 'github:8');
        self::assertSame(0, $code, $err);
        self::assertStringContainsString('Revoked 0 token families and 0 sessions for github:8', $out);
        self::assertStringContainsString('Warning: github:8 is still on the chat list (role admin); remove them with remove_user or they keep access.', $out . $err);

        [, $out, $err] = $this->cms('revoke-user', 'github:9');
        self::assertStringNotContainsString('Warning', $out . $err);
    }

    public function test_revoke_user_succeeds_when_the_chat_list_is_unreadable(): void
    {
        $this->cms('init');
        $paths = new Paths($this->site->paths->app, $this->tmpData, $this->tmpPublic);
        $clock = new FixedClock(gmdate('Y-m-d\TH:i:s\Z')); // the CLI runs on the real clock
        $store = new AuthStore($paths, $clock);
        $bob = (new TokenFamilies($store, $clock, new AuditLog($paths, $clock)))->start('github:8', 'c_000000000000000000000001', 'http://localhost:8080/mcp');
        file_put_contents($this->tmpData . '/users.json', '{not json');

        [$code, $out, $err] = $this->cms('revoke-user', 'github:8');
        self::assertSame(0, $code, $err);
        self::assertSame("Revoked 1 token families and 0 sessions for github:8\n", $out);
        self::assertStringStartsWith('Warning: could not read the chat list (data/users.json): Invalid JSON in ', $err);
        self::assertStringEndsWith("; check it with list_users once it is repaired.\n", $err);
        self::assertStringNotContainsString('Error:', $err);
        self::assertNotNull($store->get('oauth_families', $bob)['revoked_at']);
    }

    public function test_backup_then_restore_on_an_empty_site(): void
    {
        $this->cms('init');
        [$code, $out, $err] = $this->cms('backup');
        self::assertSame(0, $code, $err);
        self::assertSame(1, preg_match('#^Backup: (\S+/data/exports/export-[0-9-]+-[0-9a-f]{8}\.zip) \(\d+ bytes, media included\)$#m', $out, $m), $out);
        $zip = $this->site->root() . '/backup.zip';
        rename($m[1], $zip);

        // Over the installed site: refused without --replace.
        [$code, $out, $err] = $this->cms('restore', $zip);
        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertStringContainsString('--replace', $err);

        // A new host: empty data/ and web root. Restore, then the live release is rendered again.
        exec('rm -rf ' . escapeshellarg($this->tmpData) . ' ' . escapeshellarg($this->tmpPublic));
        mkdir($this->tmpPublic, 0777, true);
        [$code, $out, $err] = $this->cms('restore', $zip);
        self::assertSame(0, $code, $err);
        self::assertSame("Restored. Live release: r_0002\nTook the list of people from the backup\n", $out);
        self::assertFileExists($this->tmpPublic . '/releases/r_0002/index.html');
        self::assertStringContainsString("Draft revision: 4\n", $this->cms('status')[1]);

        file_put_contents($this->tmpData . '/users.json', '{"users":[]}');
        [$code, $out, $err] = $this->cms('restore', $zip, '--replace');
        self::assertSame(0, $code, $err);
        self::assertSame("Restored. Live release: r_0002\nKept the site's list of people (data/users.json)\n", $out);
        self::assertSame('{"users":[]}', file_get_contents($this->tmpData . '/users.json'));

        self::assertSame(2, $this->cms('restore')[0]);
        self::assertSame(2, $this->cms('restore', $zip, '--force')[0]);
        self::assertSame(2, $this->cms('backup', 'x')[0]);
    }

    public function test_restore_says_the_site_is_offline_when_rendering_fails(): void
    {
        $this->cms('init');
        [, $out] = $this->cms('backup');
        self::assertSame(1, preg_match('#^Backup: (\S+\.zip) #m', $out, $m), $out);
        // The schema no longer fits the backup's content (no 'columns' block): the restore works, the render does not.
        $schemaFile = $this->site->paths->schemaFile();
        $schema = require $schemaFile;
        unset($schema['blocks']['columns']);
        $schema['types']['page']['fields']['blocks']['items']['blocks'] = ['hero', 'text', 'gallery', 'cta'];
        file_put_contents($schemaFile, '<?php return ' . var_export($schema, true) . ';');

        [$code, $out, $err] = $this->cms('restore', $m[1], '--replace');
        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertStringContainsString('The backup was restored, but the live release could not be rendered: the site is offline until `cms render` succeeds.', $err);
        self::assertStringContainsString('page/about: ', $err);
    }

    public function test_render_failure_lists_payload_lines(): void
    {
        $this->cms('init');
        // Remove the 'columns' block from the schema: the seeded about page no longer validates.
        $schemaFile = $this->site->paths->schemaFile();
        $schema = require $schemaFile;
        unset($schema['blocks']['columns']);
        $schema['types']['page']['fields']['blocks']['items']['blocks'] = ['hero', 'text', 'gallery', 'cta'];
        file_put_contents($schemaFile, '<?php return ' . var_export($schema, true) . ';');

        [$code, , $err] = $this->cms('render');
        self::assertSame(1, $code);
        $lines = explode("\n", trim($err));
        self::assertStringStartsWith('Error: ', $lines[0]);
        self::assertStringStartsWith('  page/about: ', $lines[1]);
    }

    public function test_unexpected_errors_exit_1_without_trace(): void
    {
        file_put_contents($this->site->paths->app . '/config.php', "<?php return [\n");
        [$code, $out, $err] = $this->cms('status');
        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertStringStartsWith('Error: ', $err);
        self::assertStringNotContainsString('#0 ', $err);

        $this->debug = true;
        [$code, , $err] = $this->cms('status');
        self::assertSame(1, $code);
        self::assertStringStartsWith('Error: ', $err);
        self::assertStringContainsString('#0 ', $err);
    }

    public function test_media_push_needs_storage(): void
    {
        [$code, $out, $err] = $this->cms('media', 'push');
        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertSame("Error: Config: media.storage is not set\n", $err);
    }

    public function test_remove_local_refuses_local_driver(): void
    {
        $this->storageConfig('local', 'https://s3.example.invalid');
        [$code, $out, $err] = $this->cms('media', 'push', '--remove-local');
        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertStringStartsWith('Error: ', $err);
        self::assertStringContainsString("set media.storage.driver to 's3' first", $err);
    }

    public function test_media_push_stops_when_the_bucket_cannot_be_used(): void
    {
        $this->storageConfig('s3', 'http://127.0.0.1:1');
        foreach ([['media', 'push'], ['media', 'push', '--remove-local']] as $args) {
            [$code, $out, $err] = $this->cms(...$args);
            self::assertSame(1, $code);
            self::assertSame('', $out);
            self::assertSame("Error: the bucket cannot be used (network)\n", $err);
        }
    }

    public function test_check_includes_the_storage_checks(): void
    {
        $this->cms('init');
        $this->storageConfig('s3', 'http://127.0.0.1:1');
        [$code, $out, $err] = $this->cms('check');
        self::assertSame(1, $code, $out . $err);
        self::assertStringContainsString("FAIL s3_bucket: The bucket cannot be used (network): the endpoint does not answer\n", $out);
        self::assertStringContainsString('OK   media_base:', $out);
        self::assertStringNotContainsString('AKIAEXAMPLEACCESS1', $out . $err);
        // The storage checks come after the local ones.
        self::assertGreaterThan(strpos($out, ' pointer:'), strpos($out, ' s3_bucket:'));

        $this->storageConfig('local', 'http://127.0.0.1:1');
        [, $out] = $this->cms('check');
        self::assertStringNotContainsString('media_leftover', $out);
        self::assertStringContainsString('FAIL s3_bucket:', $out);
    }

    public function test_unknown_media_subcommand_is_usage(): void
    {
        foreach ([['media'], ['media', 'pull'], ['media', 'push', '--force'], ['media', 'push', '--remove-local', 'x']] as $args) {
            [$code, $out, $err] = $this->cms(...$args);
            self::assertSame(2, $code, implode(' ', $args));
            self::assertSame('', $out);
            self::assertStringContainsString('media push [--remove-local]', $err);
        }
    }

    public function test_backup_of_an_s3_site_leaves_the_media_out(): void
    {
        $this->cms('init');
        mkdir($this->tmpPublic . '/media/m_000000000001', 0777, true);
        file_put_contents($this->tmpPublic . '/media/m_000000000001/original.png', 'png bytes');
        $this->storageConfig('s3', 'http://127.0.0.1:1');   // the backup sends no request
        [$code, $out, $err] = $this->cms('backup');
        self::assertSame(0, $code, $err);
        self::assertSame(1, preg_match('#^Backup: (\S+/data/exports/export-[0-9-]+-[0-9a-f]{8}\.zip) \(\d+ bytes\)\n'
            . 'The uploaded media and listed downloads are in the S3 bucket and are not part of this backup\. Turn on versioning for the bucket to protect them\.\n$#D', $out, $m), $out);
        self::assertStringNotContainsString('AKIAEXAMPLEACCESS1', $out . $err);

        // Restored into a site with the media on the disk: the line says where they are.
        file_put_contents($this->site->paths->app . '/config.php', "<?php return ['base_url' => 'http://localhost:8080'];\n");
        [$code, $out, $err] = $this->cms('restore', $m[1], '--replace');
        self::assertSame(0, $code, $err);
        self::assertSame("Restored. Live release: r_0002\nTook the list of people from the backup\n"
            . "This backup was made with the media in an S3 bucket: copy them from the bucket into public_html/media/ and data/files/.\n", $out);
    }

    private function storageConfig(string $driver, string $endpoint): void
    {
        file_put_contents($this->site->paths->app . '/config.php', "<?php return ['base_url' => 'http://localhost:8080', 'media' => ['storage' => "
            . var_export(['driver' => $driver, 'endpoint' => $endpoint, 'region' => 'eu-central-1', 'bucket' => 'media-bucket',
                'access_key' => 'AKIAEXAMPLEACCESS1', 'secret_key' => 'secretExampleKey0123456789', 'path_style' => true], true) . "]];\n");
    }

    /** @return array{int, string, string} exit code, stdout, stderr */
    private function cms(string ...$args): array
    {
        $env = getenv();
        $env['CHATCMS_DATA'] = $this->tmpData;
        $env['CHATCMS_PUBLIC'] = $this->tmpPublic;
        unset($env['CHATCMS_DEBUG']);
        if ($this->debug) {
            $env['CHATCMS_DEBUG'] = '1';
        }
        $php = [PHP_BINARY];
        foreach ($this->phpOptions as $option) {
            $php[] = '-d';
            $php[] = $option;
        }
        return Process::run([...$php, $this->site->paths->app . '/bin/cms', ...$args], sys_get_temp_dir(), $env);   // any cwd works
    }
}
