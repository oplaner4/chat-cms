<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Render;

use ChatCms\Render\CodeHash;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class CodeHashTest extends TestCase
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

    public function test_changes_when_template_or_schema_changes(): void
    {
        $p = $this->site->paths;
        $a = CodeHash::current($p);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $a);
        self::assertSame($a, CodeHash::current($p));
        $this->site->writeTemplate('blocks/text.html.twig', 'changed');
        $b = CodeHash::current($p);
        self::assertNotSame($a, $b);
        $this->site->writeSchema(['types' => [], 'blocks' => []]);
        self::assertNotSame($b, CodeHash::current($p));
    }

    public function test_new_template_file_changes_hash_and_dotfiles_are_ignored(): void
    {
        $p = $this->site->paths;
        $a = CodeHash::current($p);
        $this->site->writeTemplate('.editor-swap', 'x');
        $this->site->writeTemplate('blocks/.DS_Store', 'x');
        self::assertSame($a, CodeHash::current($p));
        $this->site->writeTemplate('blocks/extra.html.twig', '');
        self::assertNotSame($a, CodeHash::current($p));
    }

    public function test_renaming_a_template_changes_hash(): void
    {
        $p = $this->site->paths;
        $a = CodeHash::current($p);
        rename($p->templates() . '/404.html.twig', $p->templates() . '/405.html.twig');
        self::assertNotSame($a, CodeHash::current($p));
    }
}
