<?php

declare(strict_types=1);

namespace Tests\Fixtures\TaskScan\Nested;

use App\Tasks\Contracts\Task;

/** A task one folder deep, where the user task categories sit. See `TaskClassScannerTest`. */
#[Task(key: 'fixture-nested', label: 'Fixture nested', writesFiles: false)]
final class NestedFixtureTask {}
