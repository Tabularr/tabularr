<?php

declare(strict_types=1);

namespace Tests\Fixtures\ScriptTaskApiMarks;

/**
 * Names the mark only in this comment, #[ScriptTaskApi('Not a mark.')], and in a string, so it
 * is not in the set.
 */
final class NamedInACommentOnly
{
    public const string TEXT = "#[ScriptTaskApi('Not a mark either.')]";
}
