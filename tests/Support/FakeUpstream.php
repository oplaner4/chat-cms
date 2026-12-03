<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\Auth\Upstream\Identity;
use ChatCms\Auth\Upstream\UpstreamProvider;
use ChatCms\Error\UpstreamFailed;

/** An upstream sign-in provider whose next answer the test chooses: an Identity, or an exception. */
final class FakeUpstream implements UpstreamProvider
{
    public const ORIGIN = 'https://upstream.test';

    private ?Identity $next = null;
    private ?\Throwable $failure = null;

    /** @var array<string, string> state => verifier handed out */
    public array $issued = [];

    /** @var list<array{code:string, verifier:string, redirect_uri:string}> */
    public array $exchanges = [];

    public function name(): string
    {
        return 'github';
    }

    public function authorizationUrl(string $state, string $redirectUri): array
    {
        $verifier = bin2hex(random_bytes(16));
        $this->issued[$state] = $verifier;
        return [
            'url' => self::ORIGIN . '/authorize?' . http_build_query(['state' => $state, 'redirect_uri' => $redirectUri]),
            'verifier' => $verifier,
        ];
    }

    public function identity(string $code, string $verifier, string $redirectUri): Identity
    {
        $this->exchanges[] = ['code' => $code, 'verifier' => $verifier, 'redirect_uri' => $redirectUri];
        if ($this->failure !== null) {
            throw $this->failure;
        }
        return $this->next ?? throw new UpstreamFailed();
    }

    /** null: the next exchange fails with the generic UpstreamFailed. */
    public function willReturn(?Identity $who): void
    {
        $this->next = $who;
        $this->failure = null;
    }

    public function willFail(\Throwable $e): void
    {
        $this->failure = $e;
    }
}
