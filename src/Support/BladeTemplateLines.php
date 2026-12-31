<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Support;

use Illuminate\Foundation\Exceptions\Renderer\Mappers\BladeMapper;

/**
 * Laravel's own compiled-line to template-line mapping, the one behind its
 * exception page, made callable for one template at a time.
 *
 * {@see BladeMapper::detectLineNumber()} cannot be called as it is: it reads
 * the template on every call, and it reports a compile failure through
 * `report()`. From inside the capture path that report sends a second error,
 * whose own trace can hold the same compiled frame and so fail and report
 * again. {@see sourceMap()} runs the same steps as its `compileSourcemap()` and
 * lets a failure reach the caller instead.
 *
 * @internal
 */
final class BladeTemplateLines extends BladeMapper
{
    /**
     * The template compiled with a line marker before every echo, directive,
     * component tag and Livewire tag, so each compiled line carries the template line it
     * came from.
     */
    public function sourceMap(string $template): string
    {
        $value = $this->addEchoLineNumbers($template);
        $value = $this->addStatementLineNumbers($value);
        $value = $this->addBladeComponentLineNumbers($value);
        $value = $this->addLivewireTagLineNumbers($value);

        return $this->trimEmptyLines($this->bladeCompiler->compileString($value));
    }

    /**
     * The template line of the nearest marker at or above the compiled line.
     */
    public function templateLine(string $sourceMap, int $compiledLine): int
    {
        return $this->findClosestLineNumberMapping($sourceMap, $compiledLine);
    }

    /**
     * Laravel's mapper marks `<x-...>` tags alone, so an error out of a
     * `<livewire:...>` tag would read as the marker above it. Works the way
     * {@see BladeMapper::addBladeComponentLineNumbers()} does.
     */
    private function addLivewireTagLineNumbers(string $value): string
    {
        preg_match_all('/<\s*livewire[-:][\w\-:.]*/', $value, $matches, PREG_OFFSET_CAPTURE);

        foreach (array_reverse($matches[0]) as [, $offset]) {
            // The offset counts bytes and the position characters.
            $value = $this->insertLineNumberAtPosition(mb_strlen(mb_strcut($value, 0, $offset, 'UTF-8'), 'UTF-8'), $value);
        }

        return $value;
    }
}
