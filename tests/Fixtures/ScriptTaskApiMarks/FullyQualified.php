<?php

declare(strict_types=1);

namespace Tests\Fixtures\ScriptTaskApiMarks;

/** Carries the mark by its fully qualified name, which a text search for the short name misses. */
#[\App\Core\ScriptTaskApi('A fixture marked by its fully qualified name.')]
final class FullyQualified {}
