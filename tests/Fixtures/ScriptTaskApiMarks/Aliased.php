<?php

declare(strict_types=1);

namespace Tests\Fixtures\ScriptTaskApiMarks;

use App\Core\ScriptTaskApi as Api;

/** Carries the mark under an alias. */
#[Api('A fixture marked under an alias.')]
final class Aliased {}
