<?php

declare(strict_types=1);

namespace ChatCms\Release;

use ChatCms\Paths;
use ChatCms\Render\Renderer;
use ChatCms\Render\RenderMode;
use ChatCms\Store\Manifest;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\WriteLock;

/** Renders the current draft into the preview folder; never touches releases or the live pointer. */
final class PreviewService
{
    public function __construct(private Paths $p, private ManifestStore $m, private Renderer $r, private WriteLock $wl)
    {
    }

    /** @throws \ChatCms\Error\ContentInvalid @throws \ChatCms\Error\RenderFailed */
    public function render(): PreviewResult
    {
        /** @var Manifest $draft */
        $draft = $this->wl->run(fn (): Manifest => $this->m->draft());
        $draft->id = 'draft';
        $report = $this->r->render($draft, $this->p->preview(), RenderMode::Preview);
        return new PreviewResult($draft->revision, $report->pages);
    }
}
