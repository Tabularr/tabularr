<?php

declare(strict_types=1);

namespace Site\Content;

/**
 * The facts every built-in task declares, read from `site/data/tasks.json`.
 *
 * `tools/export-task-catalog.php` writes the file from the app, and `TaskCatalogExportTest`
 * fails when it is stale. A task page places what it holds through the blocks
 * {@see \Site\Markdown\TaskBlocks} renders.
 *
 * @phpstan-type CatalogArray array{category_order?: list<mixed>, run_options?: array<string, array<string, mixed>>, skips?: array<string, array<string, string>>, tasks?: array<string, array<string, mixed>>}
 */
final readonly class TaskCatalog
{
    public const string FILE = 'data/tasks.json';

    /**
     * @param CatalogArray $catalog
     */
    public function __construct(
        private array $catalog,
    ) {}

    /**
     * Reads the file. A missing or unreadable file holds no task, and every block then fails
     * the page check.
     */
    public static function fromFile(string $file): self
    {
        $json = is_file($file) ? file_get_contents($file) : false;

        return self::fromJson($json === false ? '' : $json);
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return new self([]);
        }

        $catalog = [];
        foreach (['category_order', 'run_options', 'skips', 'tasks'] as $part) {
            if (is_array($data[$part] ?? null)) {
                $catalog[$part] = $data[$part];
            }
        }

        /** @var CatalogArray $catalog */
        return new self($catalog);
    }

    /**
     * One task's entry, or null when no built-in task has the key.
     *
     * @return array<string, mixed>|null
     */
    public function task(string $key): ?array
    {
        $task = $this->catalog['tasks'][$key] ?? null;

        return is_array($task) ? $task : null;
    }

    /**
     * A run option the tasks share, by key.
     *
     * @return array<string, mixed>|null
     */
    public function runOption(string $key): ?array
    {
        $option = $this->catalog['run_options'][$key] ?? null;

        return is_array($option) ? $option : null;
    }

    /**
     * One of the engine's reasons for passing over a file, by id.
     *
     * @return array{reason: string, when: string}|null
     */
    public function skip(string $id): ?array
    {
        $skip = $this->catalog['skips'][$id] ?? null;
        if (!is_array($skip) || !is_string($skip['reason'] ?? null) || !is_string($skip['when'] ?? null)) {
            return null;
        }

        return ['reason' => $skip['reason'], 'when' => $skip['when']];
    }

    /**
     * The keys of every task.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_map('strval', array_keys($this->catalog['tasks'] ?? []));
    }

    /**
     * The categories the tasks declare, in Run Task's order: by their place in `category_order`,
     * which puts Connections right after Manage, and by name after those for one it leaves out.
     *
     * @return list<string>
     */
    public function categories(): array
    {
        $order = array_flip(array_values(array_filter($this->catalog['category_order'] ?? [], 'is_string')));
        $ranks = [];
        foreach ($this->catalog['tasks'] ?? [] as $task) {
            $category = is_array($task) ? ($task['category'] ?? null) : null;
            if (is_string($category) && $category !== '') {
                $ranks[$category] = $order[$category] ?? PHP_INT_MAX;
            }
        }
        $categories = array_map('strval', array_keys($ranks));
        usort($categories, static fn(string $a, string $b): int => [$ranks[$a], $a] <=> [$ranks[$b], $b]);

        return $categories;
    }

    /**
     * The `task:` ids whose entry differs from the one `$before` holds, with every task's id
     * when a part they share differs, since each task's page renders those parts too.
     *
     * @return list<string>
     */
    public function changedIds(self $before): array
    {
        $now  = $this->catalog['tasks'] ?? [];
        $then = $before->catalog['tasks'] ?? [];
        $sharedChanged = json_encode(self::byKey($this->catalog['run_options'] ?? [])) !== json_encode(self::byKey($before->catalog['run_options'] ?? []))
            || json_encode($this->catalog['skips'] ?? []) !== json_encode($before->catalog['skips'] ?? []);

        $changed = [];
        foreach (array_keys($now + $then) as $key) {
            if ($sharedChanged || json_encode($now[$key] ?? null) !== json_encode($then[$key] ?? null)) {
                $changed[] = 'task:' . $key;
            }
        }
        sort($changed);

        return $changed;
    }

    /**
     * The run options in the order of their keys, because every task reads them by key, so the
     * same options in another order say the same to every page.
     *
     * @return array<array-key, mixed>
     */
    private static function byKey(mixed $options): array
    {
        $options = is_array($options) ? $options : [];
        ksort($options);

        return $options;
    }

    /**
     * The `task:` ids of the tasks whose class is one of these repository paths.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function idsOfClassFiles(array $paths): array
    {
        $paths = array_flip($paths);
        $ids   = [];
        foreach ($this->catalog['tasks'] ?? [] as $key => $task) {
            $file = is_array($task) ? ($task['class_file'] ?? null) : null;
            if (is_string($file) && $file !== '' && isset($paths[$file])) {
                $ids[] = 'task:' . $key;
            }
        }
        sort($ids);

        return $ids;
    }

    /**
     * @return CatalogArray
     */
    public function toArray(): array
    {
        return $this->catalog;
    }
}
