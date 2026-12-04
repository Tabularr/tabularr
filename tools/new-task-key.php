<?php

declare(strict_types=1);

/**
 * Mints a task key, records it in `tools/task-keys.json`, and prints it.
 *
 * Usage:
 *   php tools/new-task-key.php <task name>
 *
 * The name is a note for a person reading the lock, and nothing reads it back. A new task
 * declares the printed key in its `#[Task]` attribute. See docs/TASK_ENGINE.md "Task identity".
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/task-keys-lock.php';

$name = trim(implode(' ', array_slice($argv, 1)));
if ($name === '' || str_starts_with($name, '-')) {
    fwrite(STDERR, "Usage: php tools/new-task-key.php <task name>\n");
    exit(2);
}

$lock = TaskKeysLock::read();
$key = $lock->mint();
$lock->issue($key, $name)->write();

echo $key, "\n";
