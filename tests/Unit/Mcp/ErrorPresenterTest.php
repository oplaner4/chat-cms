<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Mcp;

use ChatCms\Draft\Change;
use ChatCms\Error\Conflict;
use ChatCms\Error\DraftHasChanges;
use ChatCms\Error\EntryInUse;
use ChatCms\Error\FetchRefused;
use ChatCms\Error\Forbidden;
use ChatCms\Error\MediaInUse;
use ChatCms\Error\MediaRejected;
use ChatCms\Error\NotAllowed;
use ChatCms\Error\StaleDraft;
use ChatCms\Error\ValidationFailed;
use ChatCms\Mcp\ErrorPresenter;
use ChatCms\Role;
use ChatCms\Schema\FieldError;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class ErrorPresenterTest extends TestCase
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

    private function p(): ErrorPresenter
    {
        return new ErrorPresenter($this->site->paths, new FixedClock('2026-12-03T10:00:00Z'));
    }

    public function test_conflict_payload(): void
    {
        self::assertSame(['error' => 'Conflict', 'message' => (new Conflict(3, 'ann', '2026-12-03T10:00:00Z'))->getMessage(),
            'details' => ['current_version' => 3, 'by' => 'ann', 'at' => '2026-12-03T10:00:00Z']], $this->p()->present(new Conflict(3, 'ann', '2026-12-03T10:00:00Z')));
    }

    public function test_error_payloads_carry_recovery_data(): void
    {
        $ch = new Change('page/a', 'modified', 'ann', '2026-12-03T10:00:00Z');
        self::assertSame(['current_revision' => 9, 'changes_since' => [['key' => 'page/a', 'kind' => 'modified', 'by' => 'ann', 'at' => '2026-12-03T10:00:00Z']]], $this->p()->present(new StaleDraft(9, [$ch]))['details']);
        self::assertSame(9, $this->p()->present(new DraftHasChanges([$ch], 9))['details']['draft_revision']);
        self::assertSame(['errors' => [['path' => '/title', 'message' => 'is required']]], $this->p()->present(new ValidationFailed([new FieldError('/title', 'is required')]))['details']);
        self::assertSame(['required_role' => 'publisher'], $this->p()->present(new Forbidden(Role::Publisher))['details']);
    }

    public function test_error_details(): void
    {
        $r = $this->p()->present(new MediaRejected('too_large', 'This file is too large; the limit is 10 MB.'));
        self::assertSame(['error' => 'MediaRejected', 'message' => 'This file is too large; the limit is 10 MB.', 'details' => ['reason' => 'too_large']], $r);
        $r = $this->p()->present(new MediaInUse('m_0123456789ab', ['page/about', 'page/home']));
        self::assertSame('MediaInUse', $r['error']);
        self::assertSame(['media_id' => 'm_0123456789ab', 'used_by' => ['page/about', 'page/home']], $r['details']);
        $r = $this->p()->present(new EntryInUse('venue/hall', ['event/a', 'event/b']));
        self::assertSame([
            'error' => 'EntryInUse',
            'message' => 'Entry venue/hall is still referenced in the draft by: event/a, event/b',
            'details' => ['entry' => 'venue/hall', 'used_by' => ['event/a', 'event/b']],
        ], $r);
        $r = $this->p()->present(new FetchRefused('address is not public'));
        self::assertSame(['error' => 'FetchRefused', 'message' => 'Fetch refused: address is not public', 'details' => []], $r);
    }

    public function test_other_domain_errors(): void
    {
        $r = $this->p()->present(new NotAllowed('nope'));
        self::assertSame(['error' => 'NotAllowed', 'message' => 'Not allowed: nope', 'details' => []], $r);
    }

    public function test_unexpected_exception_is_generic_and_logged(): void
    {
        $r = $this->p()->present(new \RuntimeException('disk full at /secret/path'));
        self::assertSame('InternalError', $r['error']);
        self::assertStringNotContainsString('/secret/path', json_encode($r));
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $r['details']['incident']);
        self::assertSame("Something went wrong on the server (incident {$r['details']['incident']}).", $r['message']);
        $line = json_decode(trim(file_get_contents($this->site->paths->data . '/logs/mcp-errors.log')), true);
        self::assertSame($r['details']['incident'], $line['incident']);
        self::assertSame('disk full at /secret/path', $line['message']);
        self::assertSame(['at', 'incident', 'class', 'message', 'file', 'line', 'trace'], array_keys($line));
        self::assertSame('2026-12-03T10:00:00Z', $line['at']);
    }

    public function test_logging_failure_does_not_throw(): void
    {
        file_put_contents($this->site->paths->data . '/logs', 'a file, so the directory cannot be created');
        $r = $this->p()->present(new \RuntimeException('x'));
        self::assertSame('InternalError', $r['error']);
    }
}
