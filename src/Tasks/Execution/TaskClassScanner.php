<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Tasks\Contracts\Task;
use ReflectionClass;

class TaskClassScanner
{
    /**
     * Scan a directory and its immediate subdirectories for the classes carrying #[Task].
     *
     * User tasks sit one folder deep, in a folder per category, so a subdirectory's classes
     * live in the matching child namespace. Deeper directories are not read.
     *
     * @param string $directory Absolute path to the directory to scan.
     * @param string $namespace Base namespace for classes in that directory.
     * @return class-string[]
     */
    public function scan(string $directory, string $namespace): array
    {
        $directory = rtrim($directory, '/\\');
        $namespace = rtrim($namespace, '\\');

        $classes = $this->scanOneDirectory($directory, $namespace);
        foreach (glob($directory . '/*', GLOB_ONLYDIR) ?: [] as $subdirectory) {
            $classes = [...$classes, ...$this->scanOneDirectory($subdirectory, $namespace . '\\' . basename($subdirectory))];
        }

        return $classes;
    }

    /** @return class-string[] */
    private function scanOneDirectory(string $directory, string $namespace): array
    {
        $classes = [];

        foreach (glob($directory . '/*.php') ?: [] as $file) {
            $className = $namespace . '\\' . basename($file, '.php');

            if (!class_exists($className)) {
                continue;
            }

            $ref = new ReflectionClass($className);
            if ($ref->getAttributes(Task::class) !== []) {
                $classes[] = $className;
            }
        }

        return $classes;
    }

    /**
     * Read a class's #[Task] attribute instance.
     */
    public function getAttribute(string $className): ?Task
    {
        if (!class_exists($className)) {
            return null;
        }

        $attrs = (new ReflectionClass($className))->getAttributes(Task::class);
        if ($attrs === []) {
            return null;
        }

        return $attrs[0]->newInstance();
    }
}
