<?php

declare(strict_types=1);

namespace ChatCms\Ops\Health;

use ChatCms\Actor;
use ChatCms\App;
use ChatCms\Error\Busy;
use ChatCms\Error\ContentInvalid;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\MediaUrl;
use ChatCms\Render\ContentSnapshot;
use ChatCms\Render\IslandFingerprint;
use ChatCms\Render\StyleFingerprint;
use ChatCms\Role;
use ChatCms\Schema\ContentValidator;
use ChatCms\Store\LockFile;
use ChatCms\Store\PublishLock;

/** The checks that need no HTTP request. Messages use logical names (data/auth/), never filesystem paths. */
final class LocalChecks
{
    private const array REQUIRED_EXT = ['json', 'fileinfo', 'gd', 'mbstring', 'openssl', 'curl'];

    /**
     * Functions chat-cms or its libraries call without a fallback, should a host list them in disable_functions
     * (PHP 8 then throws Error). link, symlink, fsync, curl_multi_exec and opcache_* have fallbacks.
     */
    private const array REQUIRED_FUNCTIONS = ['flock', 'getenv', 'chmod', 'umask', 'tempnam', 'curl_exec'];

    private \Closure $extLoaded;
    private \Closure $ini;
    private ?\Closure $setIni;
    private \Closure $env;

    /**
     * @param ?\Closure(string $name): bool $extLoaded
     * @param ?\Closure(string $ini): string $ini
     * @param ?\Closure(string $name): (string|false) $env
     * @param ?\Closure(string $name, string $value): bool $setIni ini_set by default (MediaLimits'); none with a replaced $ini
     */
    public function __construct(private App $app, ?\Closure $extLoaded = null, ?\Closure $ini = null, ?\Closure $env = null, ?\Closure $setIni = null)
    {
        $this->extLoaded = $extLoaded ?? static fn (string $n): bool => extension_loaded($n);
        $this->setIni = $setIni ?? ($ini === null ? null : static fn (): bool => false);
        $this->ini = $ini ?? static fn (string $n): string => (string) ini_get($n);
        $this->env = $env ?? static fn (string $n): string|false => getenv($n);
    }

    /** @return list<CheckResult> */
    public function run(): array
    {
        $limits = $this->setIni === null
            ? new MediaLimits($this->app->config)
            : new MediaLimits($this->app->config, $this->ini, null, $this->setIni);
        return [
            $this->phpVersion(),
            $this->extRequired(),
            $this->disabledFunctions(),
            $this->optionalExt('ext_zip', 'zip', 'Backups (export_site) are disabled; copy data/ (with data/files/) and public_html/media/ by FTP instead'),
            $this->gdWebp($limits),
            $this->memoryLimit($limits),
            new CheckResult('upload_limits', 'ok', 'Uploads up to ' . round($limits->maxBytes() / 1048576, 1) . ' MB are accepted'),
            ...$this->downloadExtensions($limits),
            $this->writable(),
            $this->flock(),
            $this->pointer(),
            $this->keys(),
            $this->allowSetup(),
            $this->signin(),
            $this->users(),
            $this->devAuth(),
            $this->codeChanged(),
            $this->contentValid(),
            $this->templatesRaw(),
            $this->stylesBuilt(),
            $this->islandsBuilt(),
        ];
    }

    private function phpVersion(): CheckResult
    {
        return version_compare(PHP_VERSION, '8.3.0', '>=')
            ? new CheckResult('php_version', 'ok', 'PHP ' . PHP_VERSION)
            : new CheckResult('php_version', 'fail', 'PHP 8.3 or newer is required, this is ' . PHP_VERSION);
    }

    private function extRequired(): CheckResult
    {
        $missing = array_values(array_filter(self::REQUIRED_EXT, fn (string $e): bool => !($this->extLoaded)($e)));
        return $missing === []
            ? new CheckResult('ext_required', 'ok', 'Required PHP extensions are loaded')
            : new CheckResult('ext_required', 'fail', 'Missing PHP extensions: ' . implode(', ', $missing));
    }

    private function disabledFunctions(): CheckResult
    {
        $raw = strtolower(($this->ini)('disable_functions'));
        $disabled = array_flip(preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $off = static fn (string $f): bool => isset($disabled[$f]);

        $missing = array_values(array_filter(self::REQUIRED_FUNCTIONS, $off));
        if ($off('dns_get_record') && $off('gethostbynamel')) {
            $missing[] = 'dns_get_record';
        }
        if ($missing !== []) {
            return new CheckResult('disabled_functions', 'fail', 'disable_functions turns off what chat-cms needs: '
                . implode(', ', $missing) . '. Ask the host to allow them, or pick a PHP setting without them');
        }
        $warnings = [];
        if ($off('dns_get_record')) {
            $warnings[] = 'dns_get_record is disabled: fetching client metadata and media by URL resolves IPv4 addresses only';
        }
        if ($off('ini_set')) {
            $warnings[] = 'ini_set is disabled: a template with a decimal number in it cannot be compiled';
        }
        return $warnings === []
            ? new CheckResult('disabled_functions', 'ok', 'No PHP function chat-cms needs is disabled')
            : new CheckResult('disabled_functions', 'warn', implode('; ', $warnings));
    }

    private function optionalExt(string $id, string $ext, string $consequence): CheckResult
    {
        return ($this->extLoaded)($ext)
            ? new CheckResult($id, 'ok', "The $ext extension is loaded")
            : new CheckResult($id, 'warn', "The $ext extension is missing. $consequence");
    }

    private function gdWebp(MediaLimits $limits): CheckResult
    {
        return $limits->webp()
            ? new CheckResult('gd_webp', 'ok', 'GD can write WebP')
            : new CheckResult('gd_webp', 'warn', 'GD cannot write WebP: image variants are made in the original format');
    }

    private function memoryLimit(MediaLimits $limits): CheckResult
    {
        $raw = ($this->ini)('memory_limit');
        $mem = MediaLimits::iniBytes($raw);
        $mp = round($limits->maxPixels() / 1_000_000, 1);   // may raise memory_limit for this request
        $mpText = rtrim(rtrim(number_format($mp, 1, '.', ''), '0'), '.');
        if (($this->ini)('memory_limit') !== $raw) {
            return new CheckResult('memory_limit', 'ok', "memory_limit is $raw and is raised while images are processed: images up to about $mpText megapixels can be processed");
        }
        if ($mem > 0 && $mem < 256 * 1048576) {
            return new CheckResult('memory_limit', 'warn', "memory_limit is $raw (256M or more is recommended, and chat-cms could not raise it): images up to about $mpText megapixels can be processed");
        }
        return new CheckResult('memory_limit', 'ok', 'memory_limit is ' . ($mem > 0 ? $raw : 'unlimited') . ": images up to about $mpText megapixels can be processed");
    }

    /** @return list<CheckResult> none when no download extension is listed */
    private function downloadExtensions(MediaLimits $limits): array
    {
        $downloads = $limits->downloads();
        if ($downloads->isEmpty()) {
            return [];
        }
        $dotted = static fn (array $list): string => implode(', ', array_map(static fn (string $e): string => '.' . $e, $list));
        $programs = $downloads->visitorRun();
        return [$programs === []
            ? new CheckResult('download_extensions', 'ok', 'Unchecked downloads: ' . $dotted($downloads->list()))
            : new CheckResult('download_extensions', 'warn', 'Downloads of programs (' . $dotted($programs) . ") are allowed: offering them from the site's domain can get it flagged as unsafe")];
    }

    private function writable(): CheckResult
    {
        $p = $this->app->paths;
        $dirs = ['data/' => $p->data, 'data/auth/' => $p->data . '/auth', 'public_html/media/' => $p->media(), 'public_html/releases/' => $p->public . '/releases'];
        $bad = [];
        foreach ($dirs as $name => $dir) {
            // a folder that does not exist yet is created on first use: its nearest existing parent must be writable
            $probe = $dir;
            while (!file_exists($probe) && dirname($probe) !== $probe) {
                $probe = dirname($probe);
            }
            if (!is_dir($probe) || !is_writable($probe)) {
                $bad[] = $name;
            }
        }
        return $bad === []
            ? new CheckResult('writable', 'ok', 'data/ and public_html/ folders are writable')
            : new CheckResult('writable', 'fail', 'Not writable: ' . implode(', ', $bad));
    }

    private function flock(): CheckResult
    {
        $file = $this->app->paths->locks() . '/health.lock';
        $a = $b = null;
        try {
            $a = LockFile::open($file);
            $b = LockFile::open($file);
            $first = flock($a, LOCK_EX | LOCK_NB);
            $second = flock($b, LOCK_EX | LOCK_NB);
            if ($first) {
                flock($a, LOCK_UN);
            }
            $third = flock($b, LOCK_EX | LOCK_NB);
            if ($first && !$second && $third) {
                return new CheckResult('flock', 'ok', 'File locking works');
            }
            return new CheckResult('flock', 'fail', 'File locking does not work on this hosting: concurrent writes are not safe');
        } catch (\Throwable) {
            return new CheckResult('flock', 'fail', 'File locking cannot be tested: data/locks/ is not writable');
        } finally {
            foreach ([$a, $b] as $h) {
                if (is_resource($h)) {
                    fclose($h);
                }
            }
        }
    }

    private function pointer(): CheckResult
    {
        $live = $this->app->live;
        $mode = $live->mode();
        if ($this->app->manifests->currentId() === null) {
            return new CheckResult('pointer', 'fail', 'There is no live release');
        }
        $marker = $this->app->paths->public . '/releases/.live';
        $hadMarker = is_file($marker);
        $outdated = $live->pointerFileOutdated();
        try {
            // Repairing writes the pointer: only under the publish lock, and never while a publish runs.
            $repaired = (new PublishLock($this->app->paths))->run(function () use ($live): bool {
                $repaired = $live->repair();
                if ($repaired) {
                    $this->app->audit->append(new Actor('system', 'Health check', Role::Publisher, 'health'), 'release.repair', ['release' => $this->app->manifests->currentId()]);
                }
                return $repaired;
            });
        } catch (Busy) {
            return new CheckResult('pointer', 'ok', 'A publish is running; the pointer was not checked');
        } catch (\Throwable) {
            return new CheckResult('pointer', 'fail', "The live release cannot be switched on ($mode mode); publish or roll back to repair it");
        }
        if ($repaired) {
            return new CheckResult('pointer', 'warn', "The live pointer did not match the current release and was repaired ($mode mode)");
        }
        if ($outdated) {
            return new CheckResult('pointer', 'warn', "The live pointer file was outdated and was refreshed ($mode mode)");
        }
        if (!$hadMarker && is_file($marker)) {
            return new CheckResult('pointer', 'warn', "The live marker was missing and was restored ($mode mode)");
        }
        return new CheckResult('pointer', 'ok', "The live pointer matches the current release ($mode mode)");
    }

    private function keys(): CheckResult
    {
        $dir = $this->app->paths->data . '/auth/keys';
        if (!is_dir($dir)) {
            return new CheckResult('keys', 'ok', 'No sign-in keys have been created yet');
        }
        $bad = [];
        if ((fileperms($dir) & 0077) !== 0) {
            $bad[] = 'data/auth/keys/ (needs 0700)';
        }
        foreach (scandir($dir) ?: [] as $f) {
            // public.pem is public (Keys writes it 0644); the folder's 0700 keeps outsiders away from it anyway.
            if ($f === '.' || $f === '..' || $f === 'public.pem') {
                continue;
            }
            if (is_file("$dir/$f") && (fileperms("$dir/$f") & 0077) !== 0) {
                $bad[] = "data/auth/keys/$f (needs 0600)";
            }
        }
        return $bad === []
            ? new CheckResult('keys', 'ok', 'Key files are private')
            : new CheckResult('keys', 'fail', 'Key permissions are too wide: ' . implode(', ', $bad));
    }

    private function allowSetup(): CheckResult
    {
        return $this->app->config->allowSetup && $this->app->installer->isInstalled()
            ? new CheckResult('allow_setup', 'warn', "allow_setup is still true in config.php although the site is installed; set it to false")
            : new CheckResult('allow_setup', 'ok', 'Setup is closed');
    }

    private function signin(): CheckResult
    {
        return $this->app->config->signin === null
            ? new CheckResult('signin', 'warn', 'No sign-in is configured: only dev tokens can sign in')
            : new CheckResult('signin', 'ok', 'Sign-in is configured (' . $this->app->config->signin['provider'] . ')');
    }

    private function users(): CheckResult
    {
        $config = $this->app->config->users;
        try {
            $managed = $this->app->users->all();
        } catch (\RuntimeException $e) {
            return new CheckResult('users', 'fail', 'data/users.json cannot be read: ' . $e->getMessage());
        }
        $problems = [];
        if (array_filter($config, static fn (array $u): bool => $u['role'] === Role::Admin->value) === []) {
            $problems[] = 'No admin in config.php: nobody is guaranteed admin access; add one there';
        }
        $both = [];
        foreach ($managed as $m) {
            foreach ($config as $c) {
                if (!$m->pending() && $m->id() === $c['provider'] . ':' . $c['id']) {
                    $both[] = $c['name'] !== '' ? $c['name'] : (string) $m->id();
                }
            }
        }
        if ($both !== []) {
            $problems[] = 'In both config.php and the chat list: ' . implode(', ', $both) . '; config.php decides their role';
        }
        return $problems === []
            ? new CheckResult('users', 'ok', 'The list of people is readable and an admin is set in config.php')
            : new CheckResult('users', 'warn', implode('. ', $problems));
    }

    private function devAuth(): CheckResult
    {
        $c = $this->app->config;
        if (preg_match('#^http://localhost([:/]|$)#', $c->baseUrl) === 1) {
            return new CheckResult('dev_auth', 'ok', 'Development sign-in is only possible on localhost');
        }
        $on = [];
        if (($this->env)('CHATCMS_DEV_AUTH') === '1') {
            $on[] = 'CHATCMS_DEV_AUTH=1';
        }
        if ($c->devTokens !== []) {
            $on[] = 'dev_tokens in config.php';
        }
        if (($c->signin['provider'] ?? null) === 'dev') {
            $on[] = "signin.provider 'dev'";
        }
        return $on === []
            ? new CheckResult('dev_auth', 'ok', 'No development sign-in is enabled')
            : new CheckResult('dev_auth', 'fail', 'Development sign-in is enabled on a public base_url (' . implode(', ', $on) . '): anyone may be able to edit the site');
    }

    private function codeChanged(): CheckResult
    {
        return $this->app->releases->codeChanged()
            ? new CheckResult('code_changed', 'warn', 'Templates or schema changed since the live release was rendered: run the rerender tool (or cms render)')
            : new CheckResult('code_changed', 'ok', 'The live release matches the templates and schema');
    }

    private function contentValid(): CheckResult
    {
        $app = $this->app;
        $validator = new ContentValidator($app->schema);
        $liveId = $app->manifests->currentId();
        $sets = ['draft' => $app->manifests->draft()];
        if ($liveId !== null && ($live = $app->manifests->release($liveId)) !== null) {
            $sets['live'] = $live;
        }
        $bad = [];
        try {
            foreach ($sets as $label => $manifest) {
                try {
                    ContentSnapshot::load($manifest, $app->entries, $app->schema, $validator, new MediaUrl($app->config->mediaBase()));
                } catch (ContentInvalid $e) {
                    foreach ($e->byEntry as $key => $errors) {
                        $first = $errors[0];
                        $bad[(string) $key . " ($label)"] = trim(($first->path === '' ? '' : $first->path . ' ') . $first->message);
                    }
                }
            }
        } catch (\Throwable) {
            return new CheckResult('content_valid', 'fail', 'Content could not be read');
        }
        if ($bad === []) {
            return new CheckResult('content_valid', 'ok', 'Draft and live content match the schema');
        }
        $parts = [];
        foreach (array_slice($bad, 0, 10, true) as $key => $msg) {
            $parts[] = "$key: $msg";
        }
        if (count($bad) > 10) {
            $parts[] = 'and ' . (count($bad) - 10) . ' more';
        }
        return new CheckResult('content_valid', 'fail', 'Content does not match the schema: ' . implode('; ', $parts));
    }

    private function templatesRaw(): CheckResult
    {
        $root = $this->app->paths->templates();
        $found = [];
        if (is_dir($root)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (!$file->isFile() || !str_ends_with($file->getFilename(), '.twig')) {
                    continue;
                }
                $src = (string) file_get_contents($file->getPathname());
                if (preg_match_all('/\|\s*raw\b/', $src, $m, PREG_OFFSET_CAPTURE) === 0) {
                    continue;
                }
                foreach ($m[0] as [, $at]) {
                    if (preg_match('/\|\s*markdown\s*$/', substr($src, 0, (int) $at)) !== 1) {
                        $found[] = substr($file->getPathname(), strlen($root) + 1);
                        break;
                    }
                }
            }
        }
        sort($found);
        return $found === []
            ? new CheckResult('templates_raw', 'ok', 'No template uses |raw except after |markdown')
            : new CheckResult('templates_raw', 'warn', '|raw outside |markdown|raw (the content is not escaped) in: ' . implode(', ', $found));
    }

    private function stylesBuilt(): CheckResult
    {
        try {
            if (StyleFingerprint::current($this->app->paths) === null) {
                return new CheckResult('styles_built', 'ok', 'Tailwind is not used (no app/styles/site.css)');
            }
            return StyleFingerprint::isCurrent($this->app->paths)
                ? new CheckResult('styles_built', 'ok', 'The stylesheet matches the templates')
                : new CheckResult('styles_built', 'fail', 'app/templates/site.css is out of date or was built by scripts/css --watch: run scripts/css and upload app/styles/ and app/templates/');
        } catch (\RuntimeException $e) {
            return new CheckResult('styles_built', 'fail', $e->getMessage());
        }
    }

    private function islandsBuilt(): CheckResult
    {
        try {
            if (IslandFingerprint::src($this->app->paths) === null) {
                return new CheckResult('islands_built', 'ok', 'Islands are not used (no app/islands/)');
            }
            return IslandFingerprint::isCurrent($this->app->paths)
                ? new CheckResult('islands_built', 'ok', 'The islands bundle matches app/islands/')
                : new CheckResult('islands_built', 'fail', 'app/templates/islands.js or islands.css is out of date or was built by scripts/js --watch: run scripts/js and upload app/islands/ and app/templates/ together');
        } catch (\RuntimeException $e) {
            return new CheckResult('islands_built', 'fail', $e->getMessage());
        }
    }
}
