<?php

declare(strict_types=1);

namespace ChatCms\Tools;

/**
 * The release bundle (development tooling, never shipped): picks what goes onto FTP-only hosting out of a clean
 * export of the repository and writes the zip. Used by scripts/release through tools/release-bundle.php.
 *
 * Shipped: app/ (without config.php), public_html/index.php and the two .htaccess files, README.md, LICENSE and
 * the top-level docs/*.md files (the webmaster guide; a source without docs/ still builds). app/ includes
 * app/islands/ and the built app/templates/islands.js and islands.css; the build tooling (node_modules/,
 * package.json, pnpm-lock.yaml) lives at the repo root, outside app/, and never ships.
 * Never: data/, tests/, scripts/, CONTRIBUTING.md, docs/superpowers/ or any other docs/ subfolder, releases or
 * media, or a dotfile other than .htaccess.
 */
final class ReleaseBundle
{
    /** Single files copied from the source as they are (relative paths). */
    private const array FILES = ['public_html/index.php', 'public_html/.htaccess', 'public_html/media/.htaccess', 'README.md', 'LICENSE'];

    /** Copies what ships from $src (an export with app/vendor installed) into the empty folder $out. */
    public static function assemble(string $src, string $out): void
    {
        if (!is_dir("$src/app")) {
            throw new \RuntimeException('Missing in the release source: app/');
        }
        foreach (self::FILES as $rel) {
            if (!is_file("$src/$rel") || is_link("$src/$rel")) {
                throw new \RuntimeException("Missing in the release source: $rel");
            }
        }
        self::copyTree($src, $out, 'app');
        @unlink("$out/app/config.php");
        foreach (self::FILES as $rel) {
            self::copyFile("$src/$rel", "$out/$rel");
        }
        foreach (glob("$src/docs/*.md") ?: [] as $doc) {
            if (is_link($doc)) {
                throw new \RuntimeException('Symlink in the bundle: docs/' . basename($doc));
            }
            if (is_file($doc)) {
                self::copyFile($doc, "$out/docs/" . basename($doc));
            }
        }
    }

    /** Writes $dir into a new zip $file (never overwrites): entries sorted, Unix modes kept, symlinks refused. */
    public static function zip(string $dir, string $file): void
    {
        $entries = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            $rel = substr($f->getPathname(), strlen($dir) + 1);
            if ($f->isLink()) {
                throw new \RuntimeException("Symlink in the bundle: $rel");
            }
            $entries[$rel] = $f;
        }
        ksort($entries, SORT_STRING);

        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new \RuntimeException("Cannot create $file");
        }
        foreach ($entries as $rel => $f) {
            $name = $f->isDir() ? "$rel/" : $rel;
            $f->isDir() ? $zip->addEmptyDir($rel) : $zip->addFile($f->getPathname(), $rel);
            // app/bin/cms stays executable, everything else is readable.
            $mode = $f->isDir() ? 040755 : ($f->isExecutable() ? 0100755 : 0100644);
            $zip->setExternalAttributesName($name, \ZipArchive::OPSYS_UNIX, $mode << 16);
        }
        if (!$zip->close()) {
            @unlink($file);
            throw new \RuntimeException("Cannot write $file");
        }
    }

    /** Copies $src/$rel into $out/$rel, skipping dot names except .htaccess; a symlink stops the build. */
    private static function copyTree(string $src, string $out, string $rel): void
    {
        $from = "$src/$rel";
        if (is_link($from)) {
            throw new \RuntimeException("Symlink in the bundle: $rel");
        }
        if (!is_dir($from)) {
            self::copyFile($from, "$out/$rel");
            return;
        }
        if (!is_dir("$out/$rel") && !mkdir("$out/$rel", 0755, true)) {
            throw new \RuntimeException("Cannot create $out/$rel");
        }
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..' || ($name[0] === '.' && $name !== '.htaccess')) {
                continue;
            }
            self::copyTree($src, $out, "$rel/$name");
        }
    }

    private static function copyFile(string $from, string $to): void
    {
        if (!is_dir(dirname($to)) && !mkdir(dirname($to), 0755, true)) {
            throw new \RuntimeException('Cannot create ' . dirname($to));
        }
        if (!copy($from, $to)) {
            throw new \RuntimeException("Cannot copy $from");
        }
        chmod($to, is_executable($from) ? 0755 : 0644);
    }
}
