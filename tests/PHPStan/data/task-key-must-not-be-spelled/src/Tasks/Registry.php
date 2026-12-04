<?php

namespace App\Fixture\Tasks;

use App\Tasks\Execution\Models\TaskDefinition;

final class Registry
{
    /** @return list<object> */
    public function definitions(string $class): array
    {
        return [
            new TaskDefinition('bbbb2222', $class),
            new TaskDefinition(key: 'dddd4444', className: $class),
            new TaskDefinition($class, 'bbbb2222'),
        ];
    }
}
