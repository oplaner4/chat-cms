<?php

declare(strict_types=1);

namespace ChatCms\Media;

/**
 * The file name extensions this site serves without checking the content (media.download_extensions): CAD, BIM and
 * other formats the catalogue cannot verify. The list is the site owner's; the rules here keep an entry from being
 * something the web server would run, or something the catalogue already handles with a content check.
 */
final class DownloadExtensions
{
    /** Run by the web server or read as its configuration: never allowed, whatever the owner lists. */
    private const array SERVER_RUN = [
        'php', 'phtml', 'phar', 'pht', 'phps', 'cgi', 'fcgi', 'pl', 'py', 'rb', 'sh', 'asp', 'aspx', 'jsp',
        'shtml', 'shtm', 'htaccess', 'htpasswd', 'ini', 'cfm', 'cfc', 'jspx', 'lua', 'asa', 'cer', 'ashx', 'asmx',
    ];

    /** Run by the visitor who opens them: allowed, but site_health warns. */
    private const array VISITOR_RUN = [
        'exe', 'msi', 'msix', 'dll', 'com', 'scr', 'bat', 'cmd', 'ps1', 'vbs', 'vbe', 'jse', 'wsf', 'wsh', 'lnk',
        'reg', 'jar', 'apk', 'app', 'dmg', 'pkg', 'deb', 'rpm', 'appimage',
    ];

    private const string RULE = '/^[a-z0-9]{1,10}$/D';

    /** @param list<string> $extensions already checked by Config */
    public function __construct(private readonly array $extensions)
    {
    }

    /** @return list<string> */
    public function list(): array
    {
        return $this->extensions;
    }

    public function isEmpty(): bool
    {
        return $this->extensions === [];
    }

    /** The lowercased part of the name after its last dot, when the list has it. */
    public function listedExtensionOf(?string $fileName): ?string
    {
        if ($fileName === null || ($dot = strrpos($fileName, '.')) === false) {
            return null;
        }
        $ext = strtolower(substr($fileName, $dot + 1));
        return in_array($ext, $this->extensions, true) ? $ext : null;
    }

    /** @return list<string> the listed extensions a visitor's computer would run */
    public function visitorRun(): array
    {
        return array_values(array_intersect($this->extensions, self::VISITOR_RUN));
    }

    /** Null when the value is a valid media.download_extensions, otherwise the message (without the "Config: " prefix). */
    public static function configError(mixed $raw): ?string
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return 'media.download_extensions must be a list of file name extensions, such as [\'ifc\', \'dwg\']';
        }
        if (count(array_unique($raw, SORT_REGULAR)) !== count($raw)) {
            return 'media.download_extensions must be a list of distinct extensions';
        }
        $catalogue = self::catalogue();
        foreach ($raw as $ext) {
            if (!is_string($ext) || preg_match(self::RULE, $ext) !== 1) {
                $shown = is_string($ext) ? "'$ext'" : 'a value that is not text';
                return "media.download_extensions must be lowercase letters and digits only, 1 to 10 long, without a dot: $shown";
            }
            if (in_array($ext, $catalogue, true)) {
                return "media.download_extensions: '$ext' is a file type the library checks; list its name in media.types instead";
            }
            if (self::blocked($ext)) {
                return "media.download_extensions: '$ext' would be run by the web server, so it cannot be offered as a download";
            }
        }
        return null;
    }

    /**
     * A file name the library stores a listed download under: a slug, one dot and an extension the server never runs.
     * Catalogue extensions pass: a private file stays served and backed up if a later release adds its type to the
     * catalogue. Config and restore are stricter, see storedNameAllowed().
     */
    public static function servableName(string $name): bool
    {
        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*\.([a-z0-9]{1,10})$/D', $name, $m) === 1 && !self::blocked($m[1]);
    }

    /** A servable name that a site could list today: its extension is not one the catalogue checks. Restore uses this. */
    public static function storedNameAllowed(string $name): bool
    {
        return self::servableName($name) && !in_array(substr($name, (int) strrpos($name, '.') + 1), self::catalogue(), true);
    }

    private static function blocked(string $ext): bool
    {
        return in_array($ext, self::SERVER_RUN, true) || preg_match('/^php\d+$/D', $ext) === 1;
    }

    /** @return list<string> */
    private static function catalogue(): array
    {
        return MediaTypes::catalogueExtensions();
    }
}
