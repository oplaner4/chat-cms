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
    private string $dir;

    public function __construct(Paths $p)
    {
        $this->dir = $p->app . '/templates-system';
        $this->twig = new Environment(new FilesystemLoader($this->dir), [
            'autoescape' => 'html',
            'strict_variables' => true,
            'cache' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $context
     * @param string|list<string>|null $formActionOrigin see SecurityHeaders::apply()
     * @param list<string> $scripts script files in templates-system/ (e.g. upload.js), inlined at the end of the
     *                              page and the only scripts its CSP lets run
     * @param list<string> $connect origins those scripts may connect to besides this site (SecurityHeaders::apply())
     */
    public function page(string $template, array $context, int $status = 200, string|array|null $formActionOrigin = null, array $scripts = [], array $connect = []): ResponseInterface
    {
        $inline = array_map($this->script(...), $scripts);
        $context = ['system_css' => $this->stylesheet(), 'inline_scripts' => $inline] + $context;
        $f = new Psr17Factory();
        $r = $f->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withBody($f->createStream($this->twig->render($template, $context)));
        return SecurityHeaders::apply($r, $formActionOrigin, $inline, $connect);
    }

    /** The built stylesheet of these pages (scripts/css), inlined; without it the pages are plain but work. */
    private function stylesheet(): string
    {
        $css = is_file($this->dir . '/system.css') ? file_get_contents($this->dir . '/system.css') : false;
        if ($css === false || stripos($css, '</style') !== false) {
            return '';
        }
        return $css;
    }

    private function script(string $name): string
    {
        if (preg_match('/^[a-z0-9-]+\.js$/D', $name) !== 1) {
            throw new \InvalidArgumentException("Invalid script name $name");
        }
        $js = file_get_contents($this->dir . '/' . $name);
        if ($js === false) {
            throw new \RuntimeException("Cannot read the script $name");
        }
        // The text is inlined as it is, so its hash in the CSP matches; it must not be able to end the element.
        if (stripos($js, '</script') !== false || stripos($js, '<!--') !== false) {
            throw new \RuntimeException("The script $name must not contain </script or <!--");
        }
        return $js;
    }
}
