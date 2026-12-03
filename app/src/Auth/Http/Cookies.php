<?php

declare(strict_types=1);

namespace ChatCms\Auth\Http;

use ChatCms\Config;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class Cookies
{
    private bool $local;

    public function __construct(Config $c)
    {
        $p = parse_url($c->baseUrl);
        $this->local = ($p['scheme'] ?? '') === 'http' && in_array($p['host'] ?? '', ['localhost', '127.0.0.1'], true);
    }

    public function name(string $base): string
    {
        return $this->local ? $base : '__Host-' . $base;
    }

    public function set(ResponseInterface $r, string $base, string $value, int $maxAge): ResponseInterface
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/D', $value) !== 1) {
            throw new \InvalidArgumentException('Cookie value has unsupported characters');
        }
        $line = $this->name($base) . '=' . $value . '; Max-Age=' . max(0, $maxAge) . '; Path=/; HttpOnly; SameSite=Lax';
        if (!$this->local) {
            $line .= '; Secure';
        }
        return $r->withAddedHeader('Set-Cookie', $line);
    }

    public function clear(ResponseInterface $r, string $base): ResponseInterface
    {
        return $this->set($r, $base, '', 0);
    }

    public function read(ServerRequestInterface $r, string $base): ?string
    {
        $want = $this->name($base);
        foreach ($r->getHeader('Cookie') as $header) {
            foreach (explode(';', $header) as $pair) {
                $pair = trim($pair);
                $eq = strpos($pair, '=');
                if ($eq === false || substr($pair, 0, $eq) !== $want) {
                    continue;
                }
                $v = substr($pair, $eq + 1);
                return preg_match('/^[A-Za-z0-9_-]+$/D', $v) === 1 ? $v : null;
            }
        }
        return null;
    }
}
