<?php

namespace App\Fixture\Web;

final class Queries
{
    public const string EDIT = "SELECT * FROM jobs WHERE task_key = 'aaaa1111'";

    public function url(string $name): string
    {
        return "/api/v1/hooks/sonarr/tasks/eeee5555/{$name}";
    }

    /** @return list<string> */
    public function notKeys(): array
    {
        return ['deadbeef', 'aaaa11112', 'xaaaa1111', 'AAAA1111'];
    }
}
