<?php

declare(strict_types=1);

namespace ChatCms\Ops;

use ChatCms\Auth\Http\Html;
use ChatCms\Error\AlreadyInstalled;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /setup shows an Install button, POST /setup installs (so link previewers and prefetchers never install).
 * Whenever setup is not allowed (allow_setup off, already installed, a release exists) both answer 404.
 */
final class SetupController
{
    public function __construct(private Setup $setup, private Html $html)
    {
    }

    public function show(ServerRequestInterface $r): ResponseInterface
    {
        if (!$this->setup->allowed()) {
            return $this->notFound();
        }
        return $this->html->page('setup.html.twig', [])->withHeader('Cache-Control', 'no-store');
    }

    public function install(ServerRequestInterface $r): ResponseInterface
    {
        if (!$this->setup->allowed()) {
            return $this->notFound();
        }
        try {
            $this->setup->run();
        } catch (AlreadyInstalled) {
            return $this->notFound(); // another request installed it meanwhile
        } catch (SetupFailed $e) {
            return $this->failed($e->incident);   // already logged
        } catch (\Throwable $e) {
            return $this->failed($this->setup->logFailure($e));   // lock trouble, not allowed any more, ...
        }
        return $this->html->page('setup-done.html.twig', [])->withHeader('Cache-Control', 'no-store');
    }

    private function failed(string $incident): ResponseInterface
    {
        return $this->html->page('error.html.twig', [
            'title' => 'Setup failed',
            'message' => 'The site could not be installed. The details are in the setup log.',
            'incident_id' => $incident,
        ], 500)->withHeader('Cache-Control', 'no-store');
    }

    private function notFound(): ResponseInterface
    {
        $f = new Psr17Factory();
        return $f->createResponse(404)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withBody($f->createStream('Not found'));
    }
}
