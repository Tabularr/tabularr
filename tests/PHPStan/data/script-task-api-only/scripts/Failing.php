<?php

declare(strict_types=1);

namespace Tabularr\ScriptTasks;

use App\Core\Utils\RowCast;
use PhpParser\Node\Name;

final class Failing
{
    public function read(mixed $value): string
    {
        $name = new Name('x');

        return RowCast::string($value) . $name->toString() . \DI\string('x');
    }
}
