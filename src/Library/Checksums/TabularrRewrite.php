<?php

declare(strict_types=1);

namespace App\Library\Checksums;

/**
 * The run of a task of Tabularr that wrote the version of a file a check finds, after the version
 * its checksum was read from: the task's key, or an empty string when the run kept none, and when
 * the run wrote it.
 */
final readonly class TabularrRewrite
{
    public function __construct(
        public string $taskKey,
        public string $rewrittenAt,
    ) {}
}
