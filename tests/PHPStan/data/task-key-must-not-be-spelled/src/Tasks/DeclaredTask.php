<?php

namespace App\Fixture\Tasks;

use App\Tasks\Contracts\Task;

#[Task(key: 'aaaa1111', label: 'Declared Task')]
final class DeclaredTask
{
    public function isMine(string $key): bool
    {
        return $key === 'aaaa1111';
    }
}

#[Task('cccc3333', 'Positional Task')]
final class PositionalTask
{
}

#[\App\Fixture\Other\Task(key: 'bbbb2222')]
final class OtherAttribute
{
}
