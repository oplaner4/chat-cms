<?php

declare(strict_types=1);

namespace ChatCms;

final readonly class Paths
{
    public function __construct(public string $app, public string $data, public string $public)
    {
    }

    /**
     * From the web root (the folder of index.php): app/ is the chat-cms app next to it when there is one, else
     * the one inside it (hosting where everything must sit under the web root); data/ sits next to that app/.
     * CHATCMS_DATA / CHATCMS_PUBLIC override data/ and the web root (empty values are ignored).
     */
    public static function fromPublic(string $publicDir): self
    {
        $publicDir = rtrim($publicDir, '/');
        $app = self::isApp(dirname($publicDir) . '/app') ? dirname($publicDir) . '/app' : $publicDir . '/app';
        return new self($app, self::env('CHATCMS_DATA', dirname($app) . '/data'), self::env('CHATCMS_PUBLIC', $publicDir));
    }

    /**
     * From a known app/ (the CLI): data/ sits next to it; the web root is public_html/ next to it, or the folder
     * app/ sits in when there is none. CHATCMS_DATA / CHATCMS_PUBLIC override (empty values are ignored).
     */
    public static function fromApp(string $appDir): self
    {
        $appDir = rtrim($appDir, '/');
        $root = dirname($appDir);
        $public = is_dir("$root/public_html") ? "$root/public_html" : $root;
        return new self($appDir, self::env('CHATCMS_DATA', "$root/data"), self::env('CHATCMS_PUBLIC', $public));
    }

    /** A chat-cms app/ folder (not some unrelated app/): its autoloader and its sources are there. index.php mirrors this. */
    public static function isApp(string $dir): bool
    {
        return is_file("$dir/vendor/autoload.php") && is_file("$dir/src/App.php");
    }

    private static function env(string $name, string $default): string
    {
        return (($v = getenv($name)) !== false && $v !== '') ? rtrim($v, '/') : $default;
    }

    public function entries(): string { return $this->data . '/entries'; }
    public function releases(): string { return $this->data . '/releases'; }
    public function locks(): string { return $this->data . '/locks'; }
    public function preview(): string { return $this->data . '/preview'; }
    public function cache(): string { return $this->data . '/cache'; }
    public function rendered(string $releaseId): string { return $this->public . '/releases/' . $releaseId; }
    public function media(): string { return $this->public . '/media'; }
    public function mediaStaging(): string { return $this->public . '/media/.staging'; }
    public function files(): string { return $this->data . '/files'; }
    public function filesStaging(): string { return $this->data . '/files/.staging'; }
    public function templates(): string { return $this->app . '/templates'; }
    public function styles(): string { return $this->app . '/styles'; }
    public function islands(): string { return $this->app . '/islands'; }
    public function schemaFile(): string { return $this->app . '/schema.php'; }
    public function seedFile(): string { return $this->app . '/seed.php'; }
}
