<?php

declare(strict_types=1);

namespace ChatCms\Ops;

use ChatCms\App;
use ChatCms\Clock;
use ChatCms\Error\AlreadyInstalled;
use ChatCms\Store\LockFile;
use ChatCms\Store\Manifest;

/**
 * The gated first setup: seeds and publishes the site only while config.php allows it and data/ has neither the
 * installed marker nor a release that went live. One run at a time (data/locks/setup.lock).
 */
final class Setup
{
    public function __construct(private App $app, private Clock $clock)
    {
    }

    public function allowed(): bool
    {
        return $this->app->config->allowSetup && !$this->blocked();
    }

    /** Installer::isInstalled() is the truth; public_html/releases/.live only steers the web server. */
    public function installed(): bool
    {
        return $this->app->installer->isInstalled();
    }

    /**
     * Re-checks the gate under the lock, so two concurrent runs install once. $fromShell (cms init) skips the
     * allow_setup check: whoever has a shell can install anyway. A failure is logged to data/setup.log.
     *
     * @throws AlreadyInstalled when installed (or a release went live)
     * @throws SetupFailed when seeding or the first publish fails
     * @throws \RuntimeException when setup is not allowed or the lock cannot be taken
     */
    public function run(bool $fromShell = false): Manifest
    {
        $h = LockFile::open($this->app->paths->locks() . '/setup.lock');
        try {
            if (!flock($h, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock setup');
            }
            try {
                if ($this->blocked()) {
                    throw new AlreadyInstalled();
                }
                if (!$fromShell && !$this->app->config->allowSetup) {
                    throw new \RuntimeException('Setup is not allowed');
                }
                try {
                    return $this->app->installer->install();
                } catch (AlreadyInstalled $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    throw new SetupFailed($this->logFailure($e), $e);
                }
            } finally {
                flock($h, LOCK_UN);
            }
        } finally {
            fclose($h);
        }
    }

    private function blocked(): bool
    {
        return $this->installed() || $this->app->installer->hasReadyRelease();
    }

    /** One JSON line {at, incident, class, message} in data/setup.log; never throws. @return string the incident id */
    public function logFailure(\Throwable $e): string
    {
        $incident = bin2hex(random_bytes(6));
        try {
            $line = json_encode([
                'at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'incident' => $incident,
                'class' => get_class($e),
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            @file_put_contents($this->app->paths->data . '/setup.log', $line . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // logging must never hide the failure
        }
        return $incident;
    }
}
