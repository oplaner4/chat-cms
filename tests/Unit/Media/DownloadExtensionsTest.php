<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Media\DownloadExtensions;
use PHPUnit\Framework\TestCase;

final class DownloadExtensionsTest extends TestCase
{
    public function test_listed_extension_of_name(): void
    {
        $d = new DownloadExtensions(['ifc', 'gz']);
        self::assertSame('ifc', $d->listedExtensionOf('Model.v2.IFC'));
        self::assertSame('gz', $d->listedExtensionOf('archive.tar.gz'));
        foreach (['model', 'model.', 'x.dwg', null] as $name) {
            self::assertNull($d->listedExtensionOf($name));
        }
        self::assertFalse($d->isEmpty());
        self::assertSame(['ifc', 'gz'], $d->list());
        self::assertTrue((new DownloadExtensions([]))->isEmpty());
    }

    public function test_config_errors(): void
    {
        self::assertNull(DownloadExtensions::configError(['ifc', 'dwg']));
        self::assertNull(DownloadExtensions::configError(['exe', 'svg', 'html']));
        self::assertNull(DownloadExtensions::configError([]));
        foreach (['ifc', ['a' => 'ifc'], ['ifc', 'ifc'], [1]] as $raw) {
            self::assertStringStartsWith('media.download_extensions must be', (string) DownloadExtensions::configError($raw));
        }
        self::assertStringContainsString('lowercase', (string) DownloadExtensions::configError(['IFC']));
        self::assertStringContainsString('lowercase', (string) DownloadExtensions::configError(['.ifc']));
        self::assertStringContainsString('media.types', (string) DownloadExtensions::configError(['pdf']));
        self::assertStringContainsString('media.types', (string) DownloadExtensions::configError(['jpeg']));
        foreach (['php', 'php7', 'htaccess', 'cfm', 'cfc', 'jspx', 'lua', 'asa', 'cer', 'ashx', 'asmx'] as $blocked) {
            $e = (string) DownloadExtensions::configError([$blocked]);
            self::assertStringContainsString("'$blocked'", $e);
            self::assertStringContainsString('run by the web server', $e);
        }
        self::assertNotNull(DownloadExtensions::configError(['abcdefghijk']));
        self::assertNotNull(DownloadExtensions::configError(["ifc\n"]));
    }

    public function test_visitor_run(): void
    {
        self::assertSame(['exe', 'dmg'], (new DownloadExtensions(['ifc', 'exe', 'dmg']))->visitorRun());
    }

    public function test_servable_name_accepts_catalogue_extensions_but_not_server_run_ones(): void
    {
        foreach (['model.ifc', 'a.pdf', 'b.png'] as $ok) {
            self::assertTrue(DownloadExtensions::servableName($ok), $ok);
        }
        foreach (['x.php', 'x.cfm', 'Model.ifc', '../x.ifc', 'x.ifc.php', "model.ifc\n"] as $bad) {
            self::assertFalse(DownloadExtensions::servableName($bad), $bad);
        }
    }

    public function test_stored_name_allowed(): void
    {
        foreach (['model.ifc', 'file.step', 'price-list-2026.dwg'] as $ok) {
            self::assertTrue(DownloadExtensions::storedNameAllowed($ok), $ok);
        }
        foreach (['x.php', 'x.cfm', 'x.pdf', 'Model.ifc', '../x.ifc', 'x', '.ifc', 'x.ifc.php', 'a b.ifc', "model.ifc\n"] as $bad) {
            self::assertFalse(DownloadExtensions::storedNameAllowed($bad), $bad);
        }
    }
}
