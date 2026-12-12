<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Config;
use ChatCms\Mcp\ErrorPresenter;
use ChatCms\Mcp\ToolRunner;
use ChatCms\Mcp\Tools\ToolCatalog;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use ChatCms\Auth\FetchResult;
use ChatCms\Auth\Http\Html;
use ChatCms\Auth\SafeFetcher;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\UploadController;
use ChatCms\Media\UploadTickets;
use ChatCms\Media\S3\StorageError;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Paths;
use ChatCms\Role;
use ChatCms\Tests\Support\ImageFixtures;
use ChatCms\Tests\Support\McpHarness;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;

final class MediaToolsTest extends TestCase
{
    private const TOOLS = ['request_upload', 'check_upload', 'import_media_from_url', 'list_media', 'get_media', 'update_media', 'delete_media', 'purge_media'];

    private McpHarness $h;

    protected function setUp(): void
    {
        $this->h = McpHarness::create();
    }

    protected function tearDown(): void
    {
        $this->h->destroy();
    }

    /** POSTs raw bytes to /upload?t=<ticket> through the real controller; returns the HTTP status. */
    private function upload(string $url, string $bytes, ?string $fileName = null): int
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $ticket = (string) $q['t'];
        $app = $this->h->app;
        $controller = new UploadController(
            new UploadTickets(new AuthStore($app->paths, $app->clock), $app->clock),
            new ActorResolver($app->config, $app->users),
            $app->media,
            new MediaLimits($app->config),
            new Html(new Paths(dirname(__DIR__, 3) . '/app', '/nonexistent', '/nonexistent')),
        );
        $f = new Psr17Factory();
        $req = $f->createServerRequest('POST', $url)->withQueryParams(['t' => $ticket])
            ->withHeader('Content-Type', 'application/octet-stream')->withBody($f->createStream($bytes));
        if ($fileName !== null) {
            $req = $req->withHeader('X-File-Name', rawurlencode($fileName));
        }
        return $controller->receive($req)->getStatusCode();
    }

    /** Adds an image through request_upload + the upload link; returns its media id. */
    private function uploaded(string $alt = 'A red and blue square'): string
    {
        $r = $this->h->call('request_upload', ['alt' => $alt, 'purpose' => 'hero image'])['structured'];
        self::assertSame(201, $this->upload($r['url'], ImageFixtures::png(40, 30)));
        return $this->h->call('check_upload', ['upload_id' => $r['upload_id']])['structured']['media_id'];
    }

    public function test_tools_are_listed_with_roles(): void
    {
        $names = array_map(static fn ($d) => $d->name, $this->h->definitions());
        foreach (self::TOOLS as $t) {
            self::assertContains($t, $names);
            self::assertSame(['type' => 'object'], array_intersect_key($this->h->definition($t)->inputSchema, ['type' => 1]));
        }
        self::assertSame(Role::Publisher, $this->h->definition('purge_media')->minRole);
        foreach (array_diff(self::TOOLS, ['purge_media']) as $t) {
            self::assertSame(Role::Editor, $this->h->definition($t)->minRole, $t);
        }
        self::assertTrue($this->h->definition('delete_media')->annotations['destructive'] ?? false);
        self::assertTrue($this->h->definition('purge_media')->annotations['destructive'] ?? false);
        self::assertTrue($this->h->definition('update_media')->annotations['idempotent'] ?? false);
        foreach (['check_upload', 'list_media', 'get_media'] as $t) {
            self::assertTrue($this->h->definition($t)->annotations['read_only'] ?? false, $t);
        }
        self::assertSame([], $this->h->definition('request_upload')->annotations);
        self::assertSame([], $this->h->definition('import_media_from_url')->annotations);
        foreach (['request_upload', 'import_media_from_url'] as $t) {
            self::assertStringContainsString('An identical file already in the library keeps its existing alt text; use update_media to change it.', $this->h->definition($t)->description, $t);
        }
        self::assertStringContainsString('used_in_draft', $this->h->definition('purge_media')->description);
        // The same description serves every storage mode: how to send the file is in upload_hint.
        $upload = $this->h->definition('request_upload')->description;
        self::assertStringContainsString('follow upload_hint', $upload);
        self::assertStringNotContainsString('POST its bytes', $upload);
        self::assertStringNotContainsString('X-File-Name', $upload);
    }

    public function test_import_into_a_refusing_bucket_is_a_tool_error(): void
    {
        $png = ImageFixtures::png(20, 10);
        $bucket = new FakeBucket();
        $bucket->failOn = static fn (string $method): ?StorageError => $method === 'put' ? new StorageError('NoSuchBucket') : null;
        $storage = ['driver' => 's3', 'endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'media-bucket', 'access_key' => 'AKIAEXAMPLEKEY', 'secret_key' => 'secretExampleValue'];
        $h = McpHarness::create(
            new SafeFetcher(static fn (string $host): array => ['93.184.216.34'], static fn (): FetchResult => new FetchResult(200, ['content-type' => 'image/png'], $png)),
            ['media' => ['storage' => $storage]],
            $bucket,
        );
        try {
            $r = $h->call('import_media_from_url', ['url' => 'https://images.example.com/a.png', 'alt' => 'A square'], 'bob');
            self::assertTrue($r['is_error']);
            self::assertStringContainsString("The media storage refused the file (NoSuchBucket). Ask the site's developer to run the health check.", $r['text']);
            self::assertStringNotContainsString('AKIAEXAMPLEKEY', $r['text']);
            self::assertStringNotContainsString('secretExampleValue', $r['text']);
            self::assertSame([], $bucket->objects);
        } finally {
            $h->destroy();
        }
    }

    public function test_purge_during_a_bucket_outage_is_a_tool_error_without_keys(): void
    {
        $png = ImageFixtures::png(20, 10);
        $bucket = new FakeBucket();
        $storage = ['driver' => 's3', 'endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'media-bucket', 'access_key' => 'AKIAEXAMPLEKEY', 'secret_key' => 'secretExampleValue'];
        $h = McpHarness::create(
            new SafeFetcher(static fn (string $host): array => ['93.184.216.34'], static fn (): FetchResult => new FetchResult(200, ['content-type' => 'image/png'], $png)),
            ['media' => ['storage' => $storage]],
            $bucket,
        );
        try {
            $id = $h->call('import_media_from_url', ['url' => 'https://images.example.com/a.png', 'alt' => 'A square'])['structured']['media_id'];
            self::assertFalse($h->call('delete_media', ['media_id' => $id])['is_error']);
            $bucket->failOn = static fn (string $method): ?StorageError => $method === 'delete' ? new StorageError('ServiceUnavailable') : null;
            $r = $h->call('purge_media', ['media_id' => $id, 'confirm' => true]);
            self::assertTrue($r['is_error']);
            self::assertSame('MediaRejected', $r['structured']['error']);
            self::assertSame('storage_error', $r['structured']['details']['reason'] ?? null);
            self::assertStringContainsString('(ServiceUnavailable)', $r['text']);
            self::assertStringNotContainsString('AKIAEXAMPLEKEY', json_encode($r) ?: '');
            self::assertStringNotContainsString('secretExampleValue', json_encode($r) ?: '');
        } finally {
            $h->destroy();
        }
    }

    public function test_media_urls_are_not_prefixed_twice(): void
    {
        $png = ImageFixtures::png(20, 10);
        $storage = ['driver' => 's3', 'endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'media-bucket',
            'access_key' => 'AKIAEXAMPLEKEY', 'secret_key' => 'secretExampleValue', 'public_url' => 'https://cdn.example.net/site-a'];
        $h = McpHarness::create(
            new SafeFetcher(static fn (string $host): array => ['93.184.216.34'], static fn (): FetchResult => new FetchResult(200, ['content-type' => 'image/png'], $png)),
            ['media' => ['storage' => $storage, 'download_extensions' => ['ifc']]],
            new FakeBucket(),
        );
        $this->h->destroy();
        $this->h = $h;
        $id = $h->call('import_media_from_url', ['url' => 'https://images.example.com/a.png', 'alt' => 'A square'], 'bob')['structured']['media_id'];
        $got = $h->call('get_media', ['media_id' => $id], 'bob')['structured'];
        self::assertSame("https://cdn.example.net/site-a/media/$id/original.png", $got['url']);
        foreach ($got['variants'] as $u) {
            self::assertStringStartsWith("https://cdn.example.net/site-a/media/$id/", $u);
        }
        self::assertStringStartsWith('https://cdn.example.net/site-a/media/', $h->call('list_media', [], 'bob')['structured']['media'][0]['url']);

        $r = $h->call('request_upload', ['alt' => 'Model', 'purpose' => 'download'], 'bob')['structured'];
        self::assertSame(201, $this->upload($r['url'], 'IFC data', 'Model.ifc'));
        $listed = $h->call('check_upload', ['upload_id' => $r['upload_id']], 'bob')['structured']['media'];
        self::assertSame('http://localhost:8080/_files/' . $listed['id'] . '/model.ifc', $listed['url']);
    }

    public function test_request_upload_reports_the_configured_types(): void
    {
        $h = McpHarness::create(null, ['media' => ['types' => ['pdf']]]);
        self::assertSame(['pdf'], $h->call('request_upload', ['alt' => 'Price list', 'purpose' => 'download'], 'bob')['structured']['types']);
    }

    public function test_request_upload_reports_download_extensions(): void
    {
        $h = McpHarness::create(null, ['media' => ['download_extensions' => ['ifc', 'dwg']]]);
        $r = $h->call('request_upload', ['alt' => 'Model', 'purpose' => 'download'], 'bob')['structured'];
        self::assertSame(['ifc', 'dwg'], $r['download_extensions']);
        self::assertStringContainsString('Always send X-File-Name: files ending in .ifc or .dwg are accepted by their name only.', $r['upload_hint']);

        $none = $this->h->call('request_upload', ['alt' => 'Price list', 'purpose' => 'download'])['structured'];
        self::assertSame([], $none['download_extensions']);
        self::assertStringNotContainsString('accepted by their name only', $none['upload_hint']);
    }

    public function test_agent_upload_by_post_completes(): void
    {
        $h = McpHarness::create(null, ['media' => ['types' => ['png', 'pdf']]]);
        $this->h->destroy();
        $this->h = $h;
        $r = $h->call('request_upload', ['alt' => 'Price list', 'purpose' => 'download'], 'bob')['structured'];
        self::assertSame(201, $this->upload($r['url'], ImageFixtures::pdf(), 'Price List 2026.pdf'));
        $c = $h->call('check_upload', ['upload_id' => $r['upload_id']], 'bob')['structured'];
        self::assertSame('done', $c['status']);
        self::assertStringEndsWith('/price-list-2026.pdf', $c['media']['url']);
    }

    public function test_request_upload_then_check(): void
    {
        $r = $this->h->call('request_upload', ['alt' => 'A red and blue square', 'purpose' => 'hero image'], 'bob');
        self::assertFalse($r['is_error'], $r['text']);
        $s = $r['structured'];
        self::assertStringStartsWith('http://localhost:8080/upload?t=', $s['url']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $s['upload_id']);
        self::assertSame('2026-12-03T10:15:00Z', $s['expires_at']);
        self::assertSame((new MediaLimits($this->h->app->config))->maxBytes(), $s['max_bytes']);
        self::assertSame(['jpeg', 'png', 'webp', 'gif', 'pdf'], $s['types']);
        self::assertStringNotContainsString($s['upload_id'], $s['url']);
        self::assertStringContainsString('curl -T <file> -X POST', $s['upload_hint']);
        self::assertStringNotContainsString('--data-binary', $s['upload_hint']);
        self::assertStringContainsString('call check_upload', $s['upload_hint']);
        self::assertStringContainsString('X-File-Name', $s['upload_hint']);
        self::assertStringContainsString('-H "Content-Type: application/octet-stream"', $s['upload_hint']);
        self::assertStringContainsString('"' . $s['url'] . '"', $s['upload_hint']);

        $c = $this->h->call('check_upload', ['upload_id' => $s['upload_id']], 'bob')['structured'];
        self::assertSame('waiting', $c['status']);

        self::assertSame(201, $this->upload($s['url'], ImageFixtures::png(40, 30)));
        $c = $this->h->call('check_upload', ['upload_id' => $s['upload_id']], 'bob')['structured'];
        self::assertSame('done', $c['status']);
        self::assertMatchesRegularExpression('/^m_[0-9a-f]{12}$/', $c['media_id']);
        self::assertSame($c['media_id'], $c['media']['id']);
        self::assertStringStartsWith('http://localhost:8080/media/' . $c['media_id'] . '/original.', $c['media']['url']);
        self::assertSame('A red and blue square', $c['media']['alt']);
        self::assertSame('bob', $this->h->call('list_entries', ['type' => 'media'])['structured']['entries'][0]['last_by']);
    }

    public function test_check_upload_after_rejection_can_retry(): void
    {
        $s = $this->h->call('request_upload', ['alt' => 'x', 'purpose' => 'p'])['structured'];
        self::assertSame(422, $this->upload($s['url'], 'not an image at all'));
        $c = $this->h->call('check_upload', ['upload_id' => $s['upload_id']])['structured'];
        self::assertSame('rejected', $c['status']);
        self::assertSame(2, $c['attempts_left']);
        self::assertTrue($c['can_retry']);
        self::assertSame('unsupported_type', $c['reason']);
        self::assertStringContainsString('same link', $c['message']);
        self::assertArrayNotHasKey('media', $c);
    }

    public function test_request_upload_uses_claims(): void
    {
        $site = TempSite::createDemo();
        try {
            $users = [['provider' => 'my:idp', 'id' => 'u:1', 'name' => 'colon', 'role' => 'editor']];
            file_put_contents($site->paths->app . '/config.php', '<?php return ' . var_export(['base_url' => 'http://localhost:8080', 'users' => $users], true) . ';');
            $clock = new FixedClock('2026-12-03T10:00:00Z');
            $app = App::boot($site->paths, Config::fromFile($site->paths->app . '/config.php'), $clock);
            $app->installer->install();
            $runner = new ToolRunner(new ActorResolver($app->config, $app->users), new ErrorPresenter($app->paths, $clock));
            $tool = null;
            foreach (ToolCatalog::definitions($app, $app->healthCheck(), $app->exporter()) as $d) {
                $tool = $d->name === 'request_upload' ? $d : $tool;
            }
            $claims = ['provider' => 'my:idp', 'uid' => 'u:1', 'client' => 'some client'];
            $r = $runner->call($tool, ['alt' => 'x', 'purpose' => 'p'], $claims);
            self::assertFalse($r['is_error'], $r['text']);
            $tickets = new UploadTickets(new AuthStore($app->paths, $clock), $clock);
            self::assertSame($claims, $tickets->claims($r['structured']['upload_id']));
        } finally {
            $site->destroy();
        }
    }

    public function test_check_upload_explains_a_removed_user(): void
    {
        $s = $this->h->call('request_upload', ['alt' => 'x', 'purpose' => 'p'], 'bob')['structured'];
        parse_str((string) parse_url($s['url'], PHP_URL_QUERY), $q);
        $app = $this->h->app;
        $withoutBob = new Config('http://localhost:8080', false, 20, [['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher']]);
        $controller = new UploadController(
            new UploadTickets(new AuthStore($app->paths, $app->clock), $app->clock),
            new ActorResolver($withoutBob, $app->users),
            $app->media,
            new MediaLimits($app->config),
            new Html(new Paths(dirname(__DIR__, 3) . '/app', '/nonexistent', '/nonexistent')),
        );
        $f = new Psr17Factory();
        $req = $f->createServerRequest('POST', $s['url'])->withQueryParams(['t' => (string) $q['t']])
            ->withHeader('Content-Type', 'application/octet-stream')->withBody($f->createStream(ImageFixtures::png(10, 10)));
        self::assertSame(403, $controller->receive($req)->getStatusCode());

        $c = $this->h->call('check_upload', ['upload_id' => $s['upload_id']], 'bob')['structured'];
        self::assertSame('rejected', $c['status']);
        self::assertSame('not_allowed', $c['reason']);
        self::assertSame(0, $c['attempts_left']);
        self::assertFalse($c['can_retry']);
        self::assertStringContainsString('no longer allowed', $c['message']);
    }

    public function test_check_upload_unknown_and_malformed(): void
    {
        $c = $this->h->call('check_upload', ['upload_id' => str_repeat('a', 32)])['structured'];
        self::assertSame('expired', $c['status']);
        self::assertFalse($c['can_retry']);
        $bad = $this->h->call('check_upload', ['upload_id' => '../x']);
        self::assertTrue($bad['is_error']);
        self::assertSame('ValidationFailed', $bad['structured']['error']);
    }

    public function test_request_upload_validates_alt_and_purpose(): void
    {
        $r = $this->h->call('request_upload', ['alt' => '   ', 'purpose' => str_repeat('p', 201)]);
        self::assertTrue($r['is_error']);
        self::assertSame('ValidationFailed', $r['structured']['error']);
        self::assertSame(['/alt', '/purpose'], array_column($r['structured']['details']['errors'], 'path'));
        $r = $this->h->call('request_upload', ['alt' => str_repeat('a', 501), 'purpose' => ' ']);
        self::assertSame(['/alt', '/purpose'], array_column($r['structured']['details']['errors'], 'path'));
        // Nothing was issued for the refused requests.
        self::assertSame([], glob($this->h->app->paths->data . '/auth/upload_tickets/*.json') ?: []);
        self::assertFalse($this->h->call('request_upload', ['alt' => str_repeat('é', 500), 'purpose' => str_repeat('p', 200)])['is_error']);
        self::assertCount(1, glob($this->h->app->paths->data . '/auth/upload_tickets/*.json') ?: []);
    }

    public function test_media_tool_flow(): void
    {
        $id = $this->uploaded();

        $list = $this->h->call('list_media', [], 'bob')['structured'];
        self::assertSame(1, $list['total']);
        self::assertSame($id, $list['media'][0]['id']);
        self::assertStringStartsWith('http://localhost:8080/media/', $list['media'][0]['url']);
        self::assertSame([], $this->h->call('list_media', ['offset' => 1])['structured']['media']);
        self::assertTrue($this->h->call('list_media', ['limit' => 0])['is_error']);
        self::assertTrue($this->h->call('list_media', ['limit' => 201])['is_error']);

        // Use it in a page.
        $page = $this->h->call('get_entry', ['type' => 'page', 'id' => 'about'])['structured'];
        $data = $page['data'];
        $data['blocks'] = [['type' => 'hero', 'title' => 'Hi', 'image' => $id]];
        $saved = $this->h->call('save_entry', ['type' => 'page', 'id' => 'about', 'data' => $data, 'base_version' => $page['version']]);
        self::assertFalse($saved['is_error'], $saved['text']);

        $m = $this->h->call('get_media', ['media_id' => $id], 'bob')['structured'];
        self::assertSame(['page/about'], $m['used_in_draft']);
        self::assertSame([], $m['used_live']);
        foreach ($m['variants'] as $url) {
            self::assertStringStartsWith('http://localhost:8080/media/', $url);
        }

        $u = $this->h->call('update_media', ['media_id' => $id, 'base_version' => $m['version'], 'alt' => 'Two colours'], 'bob');
        self::assertFalse($u['is_error'], $u['text']);
        self::assertSame(['media_id' => $id, 'version' => $m['version'] + 1], $u['structured']);
        self::assertSame('Two colours', $this->h->call('get_media', ['media_id' => $id])['structured']['alt']);
        $stale = $this->h->call('update_media', ['media_id' => $id, 'base_version' => $m['version'], 'caption' => 'c']);
        self::assertSame('Conflict', $stale['structured']['error']);
        $none = $this->h->call('update_media', ['media_id' => $id, 'base_version' => $m['version'] + 1]);
        self::assertSame('ValidationFailed', $none['structured']['error']);

        $del = $this->h->call('delete_media', ['media_id' => $id], 'bob');
        self::assertTrue($del['is_error']);
        self::assertSame('MediaInUse', $del['structured']['error']);
        self::assertSame(['media_id' => $id, 'used_by' => ['page/about']], $del['structured']['details']);

        $forbidden = $this->h->call('purge_media', ['media_id' => $id, 'confirm' => true], 'bob');
        self::assertSame('Forbidden', $forbidden['structured']['error']);
        $impact = $this->h->call('purge_media', ['media_id' => $id]);
        self::assertFalse($impact['is_error'], $impact['text']);
        self::assertSame(['purged' => false, 'live_affected' => false, 'releases' => [], 'versions' => ['page/about@v2'], 'used_in_draft' => ['page/about']], $impact['structured']);
        self::assertFileExists($this->h->app->paths->media() . "/$id/" . basename($m['url']));

        // Not used any more: delete hides it from the draft.
        $page = $this->h->call('get_entry', ['type' => 'page', 'id' => 'about'])['structured'];
        $data = $page['data'];
        $data['blocks'] = [];
        $this->h->call('save_entry', ['type' => 'page', 'id' => 'about', 'data' => $data, 'base_version' => $page['version']]);
        self::assertSame(['media_id' => $id, 'deleted' => true], $this->h->call('delete_media', ['media_id' => $id], 'bob')['structured']);
        self::assertSame(0, $this->h->call('list_media')['structured']['total']);
        self::assertSame('NotFound', $this->h->call('get_media', ['media_id' => $id])['structured']['error']);
        self::assertSame('InvalidId', $this->h->call('get_media', ['media_id' => 'nope'])['structured']['error']);
    }

    public function test_import_from_url(): void
    {
        $png = ImageFixtures::png(20, 10);
        $h = McpHarness::create(new SafeFetcher(static fn (string $host): array => ['93.184.216.34'], static fn (): FetchResult => new FetchResult(200, ['content-type' => 'image/png'], $png)));
        try {
            $r = $h->call('import_media_from_url', ['url' => 'https://images.example.com/a.png', 'alt' => 'A square', 'caption' => 'Caption'], 'bob');
            self::assertFalse($r['is_error'], $r['text']);
            $s = $r['structured'];
            self::assertMatchesRegularExpression('/^m_[0-9a-f]{12}$/', $s['media_id']);
            self::assertFalse($s['deduplicated']);
            self::assertIsArray($s['warnings']);
            self::assertSame('Caption', $s['media']['caption']);
            self::assertStringStartsWith('http://localhost:8080/media/', $s['media']['url']);
            $again = $h->call('import_media_from_url', ['url' => 'https://images.example.com/a.png', 'alt' => 'A square'])['structured'];
            self::assertTrue($again['deduplicated']);
            self::assertSame($s['media_id'], $again['media_id']);
        } finally {
            $h->destroy();
        }
    }

    public function test_import_error_shape(): void
    {
        $h = McpHarness::create(new SafeFetcher(static fn (string $host): array => ['127.0.0.1'], static fn (): FetchResult => throw new \LogicException('must not connect')));
        try {
            $r = $h->call('import_media_from_url', ['url' => 'https://internal.example.com/x.png', 'alt' => 'x']);
            self::assertTrue($r['is_error']);
            self::assertSame('FetchRefused', $r['structured']['error']);
            self::assertStringStartsWith('Fetch refused: ', $r['structured']['message']);
            self::assertStringNotContainsString($h->app->paths->data, $r['text']);
            self::assertStringNotContainsString('/var/', $r['text']);
            self::assertStringNotContainsString('/tmp/', $r['text']);
        } finally {
            $h->destroy();
        }
    }

    public function test_check_upload_processing(): void
    {
        $s = $this->h->call('request_upload', ['alt' => 'x', 'purpose' => 'p'])['structured'];
        parse_str((string) parse_url($s['url'], PHP_URL_QUERY), $q);
        $app = $this->h->app;
        (new UploadTickets(new AuthStore($app->paths, $app->clock), $app->clock))->claim((string) $q['t']);
        $c = $this->h->call('check_upload', ['upload_id' => $s['upload_id']])['structured'];
        self::assertSame('processing', $c['status']);
        self::assertFalse($c['can_retry']);
        self::assertSame('The file has arrived and is being checked. Call check_upload again shortly.', $c['message']);
    }

    public function test_the_direct_hint_lists_three_steps(): void
    {
        $storage = ['driver' => 's3', 'endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'media-bucket',
            'access_key' => 'AKIAEXAMPLEKEY', 'secret_key' => 'secretExampleValue', 'public_url' => 'https://cdn.example.net', 'access' => 'direct'];
        $h = McpHarness::create(null, ['media' => ['storage' => $storage, 'max_bytes' => 2_000_000_000, 'download_extensions' => ['ifc']]], new FakeBucket());
        try {
            $s = $h->call('request_upload', ['alt' => 'Model', 'purpose' => 'download'], 'bob')['structured'];
            parse_str((string) parse_url($s['url'], PHP_URL_QUERY), $q);
            $t = $q['t'];
            self::assertSame(
                'If you can read the file yourself, three steps: 1) curl -X POST -H "X-File-Size: <bytes>" -H "X-File-Name: <the file\'s name, percent-encoded>" '
                . "\"http://localhost:8080/upload/direct?t=$t\" answers JSON with put_url; 2) curl -T <file> -H \"Content-Type: application/octet-stream\" \"<put_url>\"; "
                . "3) curl -X POST \"http://localhost:8080/upload/complete?t=$t\" answers JSON with the media id or a reason. If step 3's connection drops, call check_upload. "
                . 'Otherwise give the user the url. Always send X-File-Name: files ending in .ifc are accepted by their name only.',
                $s['upload_hint'],
            );
            self::assertStringContainsString('/upload/direct?t=', $s['upload_hint']);
            self::assertStringContainsString('curl -T', $s['upload_hint']);
            self::assertStringContainsString('/upload/complete?t=', $s['upload_hint']);
            self::assertStringNotContainsString('-X POST -T', $s['upload_hint']);
            self::assertStringNotContainsString('secretExampleValue', $s['upload_hint']);
            self::assertSame(2_000_000_000, $s['max_bytes'], 'the direct limit, not PHP\'s');
            self::assertSame("http://localhost:8080/upload?t=$t", $s['url']);
        } finally {
            $h->destroy();
        }
    }

    public function test_the_hint_is_unchanged_without_direct(): void
    {
        $server = ['driver' => 's3', 'endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'media-bucket',
            'access_key' => 'AKIAEXAMPLEKEY', 'secret_key' => 'secretExampleValue'];
        $local = ['driver' => 'local', 'access' => 'direct', 'public_url' => 'https://cdn.example.net'] + $server;
        foreach (['no storage' => null, 'server mode' => $server, 'local storage, direct access' => $local] as $label => $storage) {
            $h = $storage === null ? McpHarness::create() : McpHarness::create(null, ['media' => ['storage' => $storage]], new FakeBucket());
            try {
                $s = $h->call('request_upload', ['alt' => 'A square', 'purpose' => 'hero image'], 'bob')['structured'];
                self::assertSame(
                    'If you can read the file yourself: curl -T <file> -X POST -H "Content-Type: application/octet-stream" -H "X-File-Name: <the file\'s name, percent-encoded>" "'
                    . $s['url'] . '". The answer is JSON; if the connection drops, call check_upload. Otherwise give the user the url.',
                    $s['upload_hint'],
                    $label,
                );
                self::assertSame((new MediaLimits($h->app->config))->maxBytes(), $s['max_bytes'], $label);
            } finally {
                $h->destroy();
            }
        }
    }
}
