<?php

declare(strict_types=1);

namespace Tests\Fixtures\ScriptTaskApiMarks;

use App\Core\ScriptTaskApi;

/** Carries the mark through an import. */
#[ScriptTaskApi('A fixture marked through an import.')]
final class Imported {}
