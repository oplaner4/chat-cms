<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use PHPUnit\Framework\Assert;

/** Runs a command for a test, with stdin closed, and collects what it printed. */
final class Process
{
    /**
     * @param list<string> $cmd the program and its arguments, no shell
     * @param array<string, string> $env the whole environment of the command
     * @return array{int, string, string} exit code, stdout, stderr
     */
    public static function run(array $cmd, string $cwd, array $env): array
    {
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
        Assert::assertIsResource($proc);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), $out, $err];
    }
}
