<?php

declare(strict_types=1);

namespace ChatCms\Ops\Health;

use ChatCms\Actor;
use ChatCms\App;
use ChatCms\Error\Busy;
use ChatCms\Role;
use ChatCms\Store\LockFile;
use ChatCms\Store\PublishLock;

/** The checks of the files on the disk: writable folders, locking, the live pointer and the key files. */
final class FilesystemChecks
{
    public function __construct(private App $app)
    {
    }

    /** @return list<CheckResult> */
    public function run(): array
    {
        return [
            $this->writable(),
            $this->flock(),
            $this->pointer(),
            $this->keys(),
        ];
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
}
