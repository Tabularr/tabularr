<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\TaskSkip;

use App\Tasks\Batch\Results\SkipReason;

final class DeclaredElsewhere
{
    #[SkipReason(when: 'Never.')]
    public const string REASON = 'Elsewhere';
}
