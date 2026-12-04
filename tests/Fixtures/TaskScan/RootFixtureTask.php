<?php

declare(strict_types=1);

namespace Tests\Fixtures\TaskScan;

use App\Tasks\Contracts\Task;

/** A task at the top of the scanned directory. See `TaskClassScannerTest`. */
#[Task(key: 'fixture-root', label: 'Fixture root', writesFiles: false)]
final class RootFixtureTask {}
