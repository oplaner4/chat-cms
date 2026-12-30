<?php

declare(strict_types=1);

namespace ChatCms\Ops\Health;

use ChatCms\App;
use ChatCms\Media\MediaLimits;
use ChatCms\Role;

/** The checks that need no HTTP request. Messages use logical names (data/auth/), never filesystem paths. */
final class LocalChecks
{
    private EnvironmentChecks $environment;
    private \Closure $env;

    /**
     * @param ?\Closure(string $name): bool $extLoaded
     * @param ?\Closure(string $ini): string $ini
     * @param ?\Closure(string $name): (string|false) $env
     * @param ?\Closure(string $name, string $value): bool $setIni ini_set by default (MediaLimits'); none with a replaced $ini
     */
    public function __construct(private App $app, ?\Closure $extLoaded = null, ?\Closure $ini = null, ?\Closure $env = null, ?\Closure $setIni = null)
    {
        $this->environment = new EnvironmentChecks($app, $extLoaded, $ini, $setIni);
        $this->env = $env ?? static fn (string $n): string|false => getenv($n);
    }

    /** @return list<CheckResult> */
    public function run(): array
    {
        return [
            ...$this->environment->run(),
            ...(new FilesystemChecks($this->app))->run(),
            $this->allowSetup(),
            $this->signin(),
            $this->users(),
            $this->devAuth(),
            ...(new ContentChecks($this->app))->run(),
            (new DailyRerenderCheck($this->app))->run(),
        ];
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
}
