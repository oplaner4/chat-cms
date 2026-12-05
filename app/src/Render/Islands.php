<?php

declare(strict_types=1);

namespace ChatCms\Render;

use Twig\Error\RuntimeError;

/**
 * Template support for React islands: island() opens a mount point, end_island() closes it and emits the props
 * as an inert JSON data element, islands_script() links the stylesheet and bundle once per page. One instance
 * serves all pages of a render in sequence, so script() resets the per-page state.
 */
final class Islands
{
    private const PROPS_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;

    private int $count = 0;
    private ?string $open = null;
    private ?string $openName = null;
    private ?string $openProps = null;
    private bool $used = false;

    public function __construct(private ?string $scriptPath, private ?string $stylesheetPath = null)
    {
    }

    /** @throws RuntimeError */
    public function open(string $name, mixed $props): string
    {
        if (preg_match('/^[A-Z][A-Za-z0-9]*$/D', $name) !== 1) {
            throw new RuntimeError("island: '$name' is not an island name like Lightbox");
        }
        if ($this->open !== null) {
            throw new RuntimeError("island: '$name' can't be opened inside the island '$this->openName'");
        }
        if (!is_array($props)) {
            throw new RuntimeError("island: the props of '$name' must be a mapping");
        }
        try {
            $json = json_encode($props === [] ? new \stdClass() : $props, self::PROPS_FLAGS);
        } catch (\JsonException $e) {
            throw new RuntimeError("island: the props of '$name' can't be encoded as JSON: " . $e->getMessage());
        }
        $this->count++;
        $this->used = true;
        $this->open = "i$this->count";
        $this->openName = $name;
        $this->openProps = $json;
        return "<div data-island=\"$name\" data-island-id=\"$this->open\">";
    }

    /** @throws RuntimeError */
    public function close(): string
    {
        if ($this->open === null) {
            throw new RuntimeError('end_island: no island is open');
        }
        $html = "</div><script type=\"application/json\" id=\"$this->open\">$this->openProps</script>";
        $this->open = null;
        $this->openName = null;
        $this->openProps = null;
        return $html;
    }

    /**
     * The stylesheet link (when there is one) and bundle script when this page opened an island, else '';
     * starts the next page afresh.
     *
     * @throws RuntimeError when an island is still open (state is reset first)
     */
    public function script(): string
    {
        $unclosed = $this->openName;
        $this->open = null;
        $this->openName = null;
        $this->openProps = null;
        if ($unclosed !== null) {
            $this->used = false;
            $this->count = 0;
            throw new RuntimeError("island '$unclosed' was not closed with end_island()");
        }
        $used = $this->used;
        $this->used = false;
        $this->count = 0;
        if (!$used || $this->scriptPath === null) {
            return '';
        }
        $link = $this->stylesheetPath === null ? ''
            : '<link rel="stylesheet" href="' . htmlspecialchars($this->stylesheetPath, ENT_QUOTES) . '">';
        return $link . '<script type="module" src="' . htmlspecialchars($this->scriptPath, ENT_QUOTES) . '"></script>';
    }
}
