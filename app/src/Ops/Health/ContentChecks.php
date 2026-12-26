<?php

declare(strict_types=1);

namespace ChatCms\Ops\Health;

use ChatCms\App;
use ChatCms\Error\ContentInvalid;
use ChatCms\Media\MediaUrl;
use ChatCms\Render\ContentSnapshot;
use ChatCms\Render\IslandFingerprint;
use ChatCms\Render\StyleFingerprint;
use ChatCms\Schema\ContentValidator;

/** The checks of the site itself: content against the schema, templates, and the built styles and islands. */
final class ContentChecks
{
    public function __construct(private App $app)
    {
    }

    /** @return list<CheckResult> */
    public function run(): array
    {
        return [
            $this->codeChanged(),
            $this->contentValid(),
            $this->templatesRaw(),
            $this->stylesBuilt(),
            $this->islandsBuilt(),
        ];
    }

    private function codeChanged(): CheckResult
    {
        return $this->app->releases->codeChanged()
            ? new CheckResult('code_changed', 'warn', 'Templates or schema changed since the live release was rendered: run the rerender tool (or cms render)')
            : new CheckResult('code_changed', 'ok', 'The live release matches the templates and schema');
    }

    private function contentValid(): CheckResult
    {
        $app = $this->app;
        $validator = new ContentValidator($app->schema);
        $liveId = $app->manifests->currentId();
        $sets = ['draft' => $app->manifests->draft()];
        if ($liveId !== null && ($live = $app->manifests->release($liveId)) !== null) {
            $sets['live'] = $live;
        }
        $bad = [];
        try {
            foreach ($sets as $label => $manifest) {
                try {
                    ContentSnapshot::load($manifest, $app->entries, $app->schema, $validator, new MediaUrl($app->config->mediaBase()));
                } catch (ContentInvalid $e) {
                    foreach ($e->byEntry as $key => $errors) {
                        $first = $errors[0];
                        $bad[(string) $key . " ($label)"] = trim(($first->path === '' ? '' : $first->path . ' ') . $first->message);
                    }
                }
            }
        } catch (\Throwable) {
            return new CheckResult('content_valid', 'fail', 'Content could not be read');
        }
        if ($bad === []) {
            return new CheckResult('content_valid', 'ok', 'Draft and live content match the schema');
        }
        $parts = [];
        foreach (array_slice($bad, 0, 10, true) as $key => $msg) {
            $parts[] = "$key: $msg";
        }
        if (count($bad) > 10) {
            $parts[] = 'and ' . (count($bad) - 10) . ' more';
        }
        return new CheckResult('content_valid', 'fail', 'Content does not match the schema: ' . implode('; ', $parts));
    }

    private function templatesRaw(): CheckResult
    {
        $root = $this->app->paths->templates();
        $found = [];
        if (is_dir($root)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (!$file->isFile() || !str_ends_with($file->getFilename(), '.twig')) {
                    continue;
                }
                $src = (string) file_get_contents($file->getPathname());
                if (preg_match_all('/\|\s*raw\b/', $src, $m, PREG_OFFSET_CAPTURE) === 0) {
                    continue;
                }
                foreach ($m[0] as [, $at]) {
                    if (preg_match('/\|\s*markdown\s*$/', substr($src, 0, (int) $at)) !== 1) {
                        $found[] = substr($file->getPathname(), strlen($root) + 1);
                        break;
                    }
                }
            }
        }
        sort($found);
        return $found === []
            ? new CheckResult('templates_raw', 'ok', 'No template uses |raw except after |markdown')
            : new CheckResult('templates_raw', 'warn', '|raw outside |markdown|raw (the content is not escaped) in: ' . implode(', ', $found));
    }

    private function stylesBuilt(): CheckResult
    {
        try {
            if (StyleFingerprint::current($this->app->paths) === null) {
                return new CheckResult('styles_built', 'ok', 'Tailwind is not used (no app/styles/site.css)');
            }
            return StyleFingerprint::isCurrent($this->app->paths)
                ? new CheckResult('styles_built', 'ok', 'The stylesheet matches the templates')
                : new CheckResult('styles_built', 'fail', 'app/templates/site.css is out of date or was built by scripts/css --watch: run scripts/css and upload app/styles/ and app/templates/');
        } catch (\RuntimeException $e) {
            return new CheckResult('styles_built', 'fail', $e->getMessage());
        }
    }

    private function islandsBuilt(): CheckResult
    {
        try {
            if (IslandFingerprint::src($this->app->paths) === null) {
                return new CheckResult('islands_built', 'ok', 'Islands are not used (no app/islands/)');
            }
            return IslandFingerprint::isCurrent($this->app->paths)
                ? new CheckResult('islands_built', 'ok', 'The islands bundle matches app/islands/')
                : new CheckResult('islands_built', 'fail', 'app/templates/islands.js or islands.css is out of date or was built by scripts/js --watch: run scripts/js and upload app/islands/ and app/templates/ together');
        } catch (\RuntimeException $e) {
            return new CheckResult('islands_built', 'fail', $e->getMessage());
        }
    }
}
