<?php

declare(strict_types=1);

namespace ChatCms\Ops\Health;

use ChatCms\App;
use ChatCms\Media\MediaLimits;

/** The checks of the PHP it runs on: version, extensions, disabled functions, memory and upload limits. */
final class EnvironmentChecks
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

    /** The parameters are those of LocalChecks. */
    public function __construct(private App $app, ?\Closure $extLoaded = null, ?\Closure $ini = null, ?\Closure $setIni = null)
    {
        $this->extLoaded = $extLoaded ?? static fn (string $n): bool => extension_loaded($n);
        $this->setIni = $setIni ?? ($ini === null ? null : static fn (): bool => false);
        $this->ini = $ini ?? static fn (string $n): string => (string) ini_get($n);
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
}
