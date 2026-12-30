<?php

declare(strict_types=1);

namespace ChatCms;

use ChatCms\Draft\DraftService;
use ChatCms\Error\SchemaError;
use ChatCms\Install\Installer;
use ChatCms\Auth\SafeFetcher;
use ChatCms\Media\BothStores;
use ChatCms\Media\LocalStore;
use ChatCms\Media\MediaImporter;
use ChatCms\Media\MediaLibrary;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\MediaProcessor;
use ChatCms\Media\MediaReferences;
use ChatCms\Media\MediaUrl;
use ChatCms\Media\S3\AsyncAwsBucket;
use ChatCms\Media\S3\Bucket;
use ChatCms\Media\S3\S3Store;
use ChatCms\Media\S3\StorageError;
use ChatCms\Auth\AuthApp;
use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Http\Cookies;
use ChatCms\Auth\Sessions\BrowserSessions;
use ChatCms\Auth\TokenFamilies;
use ChatCms\Auth\UserRevocation;
use ChatCms\Auth\OAuthTokenValidator;
use ChatCms\Mcp\Auth\CompositeTokenValidator;
use ChatCms\Mcp\Auth\DevTokenValidator;
use ChatCms\Mcp\McpEndpoint;
use ChatCms\Ops\Cleanup;
use ChatCms\Ops\DailyRerender;
use ChatCms\Ops\Export\SiteExporter;
use ChatCms\Ops\Export\SiteRestorer;
use ChatCms\Ops\Health\HealthCheck;
use ChatCms\Ops\Health\HttpProbes;
use ChatCms\Ops\Health\LocalChecks;
use ChatCms\Ops\Health\StorageChecks;
use ChatCms\Ops\MediaPush;
use ChatCms\Ops\Setup;
use ChatCms\Release\LiveSwitch;
use ChatCms\Release\PreviewService;
use ChatCms\Release\ReleaseService;
use ChatCms\Release\Retention;
use ChatCms\Render\AssetRoutes;
use ChatCms\Render\FixedRoutes;
use ChatCms\Render\PageRoutes;
use ChatCms\Render\Renderer;
use ChatCms\Render\TwigFactory;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Store\AuditLog;
use ChatCms\Store\EntryStore;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\PublishLock;
use ChatCms\Store\WriteLock;
use ChatCms\Users\UserStore;

/** Wires every service. The schema is read once, at boot. */
final class App
{
    private ?Cleanup $cleanup = null;

    private function __construct(
        public readonly Paths $paths,
        public readonly Config $config,
        public readonly SchemaRegistry $schema,
        public readonly DraftService $draft,
        public readonly ReleaseService $releases,
        public readonly PreviewService $preview,
        public readonly ManifestStore $manifests,
        public readonly EntryStore $entries,
        public readonly AuditLog $audit,
        public readonly LiveSwitch $live,
        public readonly Installer $installer,
        public readonly Clock $clock,
        public readonly MediaLibrary $media,
        public readonly MediaImporter $mediaImporter,
        public readonly UserStore $users,
        /** The bucket of media.storage (either driver), null without that section. */
        public readonly ?S3Store $s3,
    ) {
    }

    /**
     * @param ?Bucket $bucket the bucket of media.storage (tests); by default the S3 client, built only when the section is set
     * @param ?Bucket $privateBucket its private_bucket (tests); by default the S3 client, built only when that is set
     */
    public static function boot(Paths $p, Config $c, ?Clock $clock = null, ?SafeFetcher $fetcher = null, ?Bucket $bucket = null, ?Bucket $privateBucket = null): self
    {
        $clock ??= new SystemClock();
        $schema = SchemaRegistry::fromFile($p->schemaFile());
        $validator = new ContentValidator($schema);
        $entries = new EntryStore($p);
        $manifests = new ManifestStore($p);
        $writeLock = new WriteLock($p);
        $publishLock = new PublishLock($p);
        $audit = new AuditLog($p, $clock);
        $draft = new DraftService($schema, $validator, $entries, $manifests, $writeLock, $audit, $clock);
        $mediaUrls = new MediaUrl($c->mediaBase());
        $renderer = new Renderer($p, $schema, $validator, $entries, new TwigFactory($p), [new PageRoutes(), new FixedRoutes($c->siteCspOrigins()), new AssetRoutes($p)], $c->baseUrl, $mediaUrls, $c->timezone);
        $live = new LiveSwitch($p, $manifests);
        $retention = new Retention($p, $manifests, $live);
        $releases = new ReleaseService($p, $manifests, $draft, $renderer, $live, $retention, $writeLock, $publishLock, $audit, $clock, $c->retention, $c->mediaBase());
        $preview = new PreviewService($p, $manifests, $renderer, $writeLock);
        $installer = new Installer($draft, $releases, $manifests, $p, $clock, $validator);
        $limits = new MediaLimits($c);
        // Local disk alone without media.storage; with it, new media goes to the driver's store and removal clears both.
        $s3 = null;
        $store = new LocalStore($p);
        if ($c->storage !== null) {
            $private = $c->storage->privateBucket === null ? null : $privateBucket ?? new AsyncAwsBucket($c->storage, bucket: $c->storage->privateBucket);
            $s3 = new S3Store($bucket ?? new AsyncAwsBucket($c->storage), $c->storage->prefix, $private);
            $store = $c->storage->isS3() ? new BothStores($s3, $store, true) : new BothStores($store, $s3, false);
        }
        $media = new MediaLibrary(
            $p, $store, $mediaUrls, new MediaProcessor($limits), $draft, $manifests, $entries,
            new MediaReferences($p, $entries, $manifests), $writeLock, $audit, $clock,
            direct: $c->storage?->isDirect() === true ? $s3 : null,
        );
        return new self($p, $c, $schema, $draft, $releases, $preview, $manifests, $entries, $audit, $live, $installer, $clock, $media,
            new MediaImporter($fetcher ?? new SafeFetcher(), $media, $limits, $c), new UserStore($p, $writeLock), $s3);
    }

    /** The hourly clean-up (no OAuth server is booted, so it never creates keys). */
    public function cleanup(): Cleanup
    {
        return $this->cleanup ??= new Cleanup($this, $this->clock);
    }

    /** The daily run of 'daily_rerender'. */
    public function dailyRerender(): DailyRerender
    {
        return new DailyRerender($this->paths, $this->config, $this->manifests, $this->releases, $this->clock);
    }

    /** Backups: export_site, GET /export and cms backup. */
    public function exporter(): SiteExporter
    {
        return new SiteExporter($this->paths, $this->config, $this->manifests, new AuthStore($this->paths, $this->clock), $this->clock);
    }

    /** The install gate: /setup and cms init. */
    public function setup(): Setup
    {
        return new Setup($this->config, $this->installer, $this->paths, $this->clock);
    }

    /**
     * cms media push.
     * @throws SchemaError without media.storage
     */
    public function mediaPush(): MediaPush
    {
        if ($this->s3 === null) {
            throw new SchemaError('Config: media.storage is not set');
        }
        return new MediaPush($this->paths, $this->s3, $this->entries, $this->manifests, $this->config->storage?->isS3() === true);
    }

    /** The store direct uploads go to: only with media.storage.driver 's3' and access 'direct', else null. */
    public function directStore(): ?S3Store
    {
        return $this->config->storage?->isDirect() === true ? $this->s3 : null;
    }

    /** cms restore: with media.storage.driver 's3' the backup's media go to the bucket. */
    public function restorer(): SiteRestorer
    {
        return new SiteRestorer($this->paths, null, $this->config->storage?->isS3() === true ? $this->s3 : null);
    }

    /** The local checks, the storage checks and the HTTP self-probes (the site requests itself at base_url or CHATCMS_PROBE_BASE). */
    public function healthCheck(): HealthCheck
    {
        $direct = $this->config->storage?->isDirect() === true;
        $http = new HttpProbes(
            $this->config, null, null, fn (): ?string => $this->live->liveId(), $this->privateFileProbe(), $this->publicMediaProbe(),
            $direct ? $this->incomingProbe() : null, $direct ? $this->listedDownloadProbe() : null,
        );
        return new HealthCheck($this->localChecks(), $http, $this->storageChecks());
    }

    /** The checks of media.storage, null when it is not set. */
    public function storageChecks(): ?StorageChecks
    {
        return $this->s3 === null ? null : new StorageChecks($this->config, $this->s3, $this->paths, $this->manifests);
    }

    /**
     * The URL and content type of the newest public media entry (a listed download is no public file), null when none.
     *
     * @return \Closure(): ?array{url: string, mime: string}
     */
    public function publicMediaProbe(): \Closure
    {
        return fn (): ?array => $this->newestMedia(static fn (array $m): ?array => str_starts_with($m['url'], '/_files/') ? null : ['url' => $m['url'], 'mime' => $m['mime']]);
    }

    /**
     * Where the newest listed download would be under media.storage.public_url (`files/<id>/<name>`), null when none.
     *
     * @return \Closure(): ?string
     */
    public function listedDownloadProbe(): \Closure
    {
        return fn (): ?string => $this->newestMedia(static fn (array $m): ?string => str_starts_with($m['url'], '/_files/') ? 'files/' . substr($m['url'], 8) : null);
    }

    /**
     * Writes a probe object under `incoming/` of the incoming bucket, calls the check with its path below the prefix
     * (`incoming/.probe-<16 hex>`) and returns what the check returns; the probe is deleted in every case. When the
     * probe cannot be written: the S3 error code instead. Only with media.storage set.
     *
     * @return \Closure(\Closure(string): mixed): mixed
     */
    public function incomingProbe(): \Closure
    {
        return function (\Closure $check): mixed {
            if ($this->s3 === null) {
                throw new \LogicException('No media storage');
            }
            try {
                return $this->s3->withIncomingProbe($check);
            } catch (StorageError $e) {
                return $e->s3Code;
            }
        };
    }

    /**
     * The first non-null answer of `$pick` for the media entries, newest first.
     *
     * @template T
     * @param \Closure(array<string, mixed>): ?T $pick
     * @return ?T
     */
    private function newestMedia(\Closure $pick): mixed
    {
        for ($offset = 0; ($page = $this->media->list(100, $offset)) !== []; $offset += 100) {
            foreach ($page as $m) {
                $found = $pick($m);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * The URL path of one stored download, when data/ is inside the web root (so it could be fetched directly), else null.
     *
     * @return \Closure(): ?string
     */
    public function privateFileProbe(): \Closure
    {
        return function (): ?string {
            $p = $this->paths;
            if (!str_starts_with($p->data, $p->public . '/')) {
                return null;
            }
            $files = $p->files();
            foreach (@scandir($files) ?: [] as $dir) {
                if ($dir[0] === '.' || !is_dir("$files/$dir")) {
                    continue;
                }
                foreach (@scandir("$files/$dir") ?: [] as $name) {
                    if ($name[0] !== '.' && is_file("$files/$dir/$name")) {
                        return substr($p->data, strlen($p->public)) . "/files/$dir/" . rawurlencode($name);
                    }
                }
            }
            return null;
        };
    }

    /** The local health checks with the real PHP environment. */
    public function localChecks(): LocalChecks
    {
        return new LocalChecks($this);
    }

    /**
     * The /mcp endpoint for one request. Development tokens count only when $devAuth (CHATCMS_DEV_AUTH=1);
     * OAuth access tokens only when sign-in is configured.
     */
    public function mcp(bool $devAuth): McpEndpoint
    {
        $validators = [];
        if ($devAuth) {
            $validators[] = new DevTokenValidator($this->config, true);
        }
        if (($oauth = $this->oauthTokens($devAuth)) !== null) {
            $validators[] = $oauth;
        }
        return new McpEndpoint($this, new CompositeTokenValidator(...$validators));
    }

    /**
     * Ends every token family and browser session of "provider:id" (audit 'user.revoked'). Needs no signin
     * section: without one there is simply nothing to end.
     *
     * @return array{families:int, sessions:int}
     */
    public function revokeUser(string $user): array
    {
        $store = new AuthStore($this->paths, $this->clock);
        $families = new TokenFamilies($store, $this->clock, $this->audit);
        $sessions = new BrowserSessions($store, new Cookies($this->config), $this->clock);
        return (new UserRevocation($families, $sessions, $this->audit))->revoke($user);
    }

    /** Null without a signin section: then no token was ever issued. The key path is resolved only when a token is checked. */
    private function oauthTokens(bool $devAuth): ?OAuthTokenValidator
    {
        if ($this->config->signin === null) {
            return null;
        }
        $auth = AuthApp::boot($this, $devAuth);
        $server = $auth->server;
        return new OAuthTokenValidator(static fn (): string => $server->publicKeyPath(), $auth->families, $this->config, $this->clock, $this->users);
    }
}
