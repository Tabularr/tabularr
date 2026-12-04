<?php

declare(strict_types=1);

namespace Tests\Fixtures\TaskScan\Nested\Deeper;

use App\Tasks\Contracts\Task;

/** A task two folders deep, which the scan does not read. See `TaskClassScannerTest`. */
#[Task(key: 'fixture-deeper', label: 'Fixture deeper', writesFiles: false)]
final class DeeperFixtureTask {}
