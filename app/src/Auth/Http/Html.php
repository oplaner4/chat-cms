<?php

declare(strict_types=1);

namespace ChatCms\Auth\Http;

use ChatCms\Paths;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class Html
{
    private Environment $twig;

    public function __construct(Paths $p)
    {
        $this->twig = new Environment(new FilesystemLoader($p->app . '/templates-system'), [
            'autoescape' => 'html',
            'strict_variables' => true,
            'cache' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $context
     * @param string|list<string>|null $formActionOrigin see SecurityHeaders::apply()
     */
    public function page(string $template, array $context, int $status = 200, string|array|null $formActionOrigin = null): ResponseInterface
    {
        $f = new Psr17Factory();
        $r = $f->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withBody($f->createStream($this->twig->render($template, $context)));
        return SecurityHeaders::apply($r, $formActionOrigin);
    }
}
