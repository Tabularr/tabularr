<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\ScriptTaskApiOnly;

use App\Core\Utils\RowCast;

final class Outside
{
    public function read(mixed $value): string
    {
        return RowCast::string($value);
    }
}
