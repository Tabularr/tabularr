<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

/** What became of the details of renamed files that a run left to be given back to their media manager, for one title. */
final readonly class StoppedFileRecord
{
    /**
     * @param string $manager The connection as a person knows it, such as Lab Sonarr.
     * @param string $title The title folder's name.
     * @param int $count How many renamed files it is about.
     * @param string|null $why Why they are still to be given back, as it reads after "because", or null when they are.
     * @param bool $isNews Whether nobody was told yet.
     */
    public function __construct(
        public string $manager,
        public string $title,
        public int $count,
        public ?string $why,
        public bool $isNews,
    ) {}
}
