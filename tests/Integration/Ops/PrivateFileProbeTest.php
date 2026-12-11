<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Ops;

use ChatCms\App;
use ChatCms\Config;
use ChatCms\Paths;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

/** App::privateFileProbe(): the URL path of one stored download, only when data/ could be fetched directly. */
final class PrivateFileProbeTest extends TestCase
{
    private TempSite $site;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function probe(string $data): ?string
    {
        $p = $this->site->paths;
        $app = App::boot(new Paths($p->app, $data, $p->public), new Config('https://example.com', false, 20, [], []));
        return ($app->privateFileProbe())();
    }

    private function store(string $data, string $folder, string $name): void
    {
        mkdir("$data/files/$folder", 0770, true);
        file_put_contents("$data/files/$folder/$name", 'x');
    }

    public function test_data_inside_the_web_root_gives_the_url_of_a_stored_file(): void
    {
        $data = $this->site->paths->public . '/data';
        $this->store($data, 'm_0000000000aa', 'my model.ifc');

        self::assertSame('/data/files/m_0000000000aa/my%20model.ifc', $this->probe($data));
    }

    public function test_data_outside_the_web_root_gives_null(): void
    {
        $data = $this->site->paths->data;
        $this->store($data, 'm_0000000000aa', 'model.ifc');

        self::assertNull($this->probe($data));
    }

    public function test_only_the_staging_folder_gives_null(): void
    {
        $data = $this->site->paths->public . '/data';
        $this->store($data, '.staging', 'half.ifc');

        self::assertNull($this->probe($data));
    }

    public function test_no_stored_file_gives_null(): void
    {
        $data = $this->site->paths->public . '/data';
        mkdir("$data/files/m_0000000000aa", 0770, true);

        self::assertNull($this->probe($data));
    }
}
