<?php

declare(strict_types=1);

namespace Site\Markdown\Ports;

/**
 * Renders a screenshot written as `![alt](shot:name "Caption")`.
 *
 * A shot whose file is not taken yet renders a neutral frame holding its alt text.
 */
interface ShotFrames
{
    /**
     * The shot's whole figure, with its caption when it has one.
     */
    public function html(string $name, string $alt, string $caption, bool $narrow): string;
}
