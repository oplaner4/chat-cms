<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Auth;

/** Turns a bearer token into identity claims, or null when the token is not accepted. */
interface TokenValidator
{
    /** @return array{provider:string, uid:string, client:string}|null */
    public function validate(string $bearer): ?array;
}
