<?php

declare(strict_types=1);

namespace ChatCms\Tools;

/**
 * Whether a PHP can run this repository's tests and lint (development tooling, never shipped). scripts/test and
 * scripts/lint ask it through tools/dev-php-check.php before they use the local PHP instead of the dev container.
 */
final class DevPhpCheck
{
    // Untyped constants and no other PHP 8.3+ syntax in this file: an older PHP must parse it to say it is too old.
    public const MIN_VERSION_ID = 80300;

    /** The app's extensions, zip (export, restore, release bundle) and what PHPUnit and phpcs need. */
    public const REQUIRED = ['json', 'mbstring', 'openssl', 'curl', 'gd', 'fileinfo', 'zip', 'dom', 'xmlwriter', 'tokenizer'];

    /**
     * What keeps this PHP from running the tests; empty when nothing does.
     *
     * @param callable(string): bool $loaded whether an extension is loaded
     * @param array<string, mixed> $gdInfo gd_info() of this PHP, empty without gd
     * @return list<string>
     */
    public static function problems(int $versionId, string $version, callable $loaded, array $gdInfo): array
    {
        if ($versionId < self::MIN_VERSION_ID) {
            return ["PHP $version is older than 8.3"];
        }
        $problems = [];
        $missing = array_values(array_filter(self::REQUIRED, fn(string $ext) => !$loaded($ext)));
        if ($missing !== []) {
            $problems[] = "PHP $version lacks the extensions " . implode(', ', $missing);
        }
        if (!in_array('gd', $missing, true)) {
            $formats = array_keys(array_filter(
                ['JPEG' => 'JPEG Support', 'WebP' => 'WebP Support'],
                fn(string $key) => ($gdInfo[$key] ?? false) !== true,
            ));
            if ($formats !== []) {
                $problems[] = "PHP $version has gd without " . implode(' and ', $formats) . ' support';
            }
        }
        return $problems;
    }
}
