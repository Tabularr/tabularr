<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

/** Where one of the app's own folders lies among the library and work folder paths. */
final readonly class AppFolderPlace
{
    /**
     * @param list<string> $inside the folder as each path that holds it spells it
     * @param list<string> $same the paths the folder is
     * @param list<string> $holds the paths the folder holds
     */
    public function __construct(
        public array $inside = [],
        public array $same = [],
        public array $holds = [],
    ) {}
}
