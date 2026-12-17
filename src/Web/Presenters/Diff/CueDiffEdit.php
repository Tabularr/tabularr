<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

/**
 * The cue a row lets a person edit by hand: the identity of its source cue, the text the editor
 * opens on, one line of the text per line of the cue, and whether the person already edited it.
 */
final readonly class CueDiffEdit
{
    public function __construct(
        public string $identity,
        public string $text,
        public bool $edited,
    ) {}
}
