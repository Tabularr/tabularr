<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Site\Content\ContentScanner;

/**
 * Holds the task tables in docs/TASK_ENGINE.md "Task identity" to the registry, with each
 * label linked to the manual page that claims the task.
 *
 * A task added, renamed or removed changes the tables, and the failure prints the tables as
 * they should read, ready to paste.
 */
final class TaskEngineTaskTableTest extends TestCase
{
    private const string DOC = __DIR__ . '/../../../../docs/TASK_ENGINE.md';

    private const string CONTENT = __DIR__ . '/../../../../site/content';

    public function testTheDocumentListsEveryTaskAsTheRegistryNamesIt(): void
    {
        $expected = self::tables(array_values((new TaskRegistry())->all()));
        $document = str_replace("\r\n", "\n", (string) file_get_contents(self::DOC));

        self::assertStringContainsString(
            $expected,
            $document,
            "Replace the task tables in docs/TASK_ENGINE.md \"Task identity\" with:\n\n" . $expected,
        );
    }

    /**
     * The user task table and the system task table, each sorted by label.
     *
     * @param list<TaskDefinition> $definitions
     */
    private static function tables(array $definitions): string
    {
        usort($definitions, static fn(TaskDefinition $a, TaskDefinition $b): int => strcasecmp($a->getLabel(), $b->getLabel()));
        $user = array_filter($definitions, static fn(TaskDefinition $definition): bool => !$definition->isSystemTask());
        $system = array_filter($definitions, static fn(TaskDefinition $definition): bool => $definition->isSystemTask());
        $pages = self::pages();

        return "### User tasks\n\n" . self::table($user, $pages) . "\n### System tasks\n\n" . self::table($system, $pages);
    }

    /**
     * The manual page of each task, by key, as a path from docs/.
     *
     * @return array<string, string>
     */
    private static function pages(): array
    {
        $pages = [];
        foreach ((new ContentScanner(self::CONTENT))->scan()['menu']['manual'] ?? [] as $group) {
            foreach ($group['pages'] as $page) {
                if (($page['task'] ?? '') !== '') {
                    $pages[$page['task'] ?? ''] = '../site/content/' . $page['file'];
                }
            }
        }

        return $pages;
    }

    /**
     * @param array<TaskDefinition> $definitions
     * @param array<string, string> $pages
     */
    private static function table(array $definitions, array $pages): string
    {
        $rows = "| Label | Handle | Key | Class |\n|---|---|---|---|\n";
        foreach ($definitions as $definition) {
            $class = $definition->getClassName();
            $page = $pages[$definition->getKey()] ?? null;
            $rows .= \sprintf(
                "| %s | `%s` | `%s` | `%s` |\n",
                $page === null ? $definition->getLabel() : '[' . $definition->getLabel() . '](' . $page . ')',
                $definition->handle(),
                $definition->getKey(),
                substr($class, (int) strrpos($class, '\\') + 1),
            );
        }

        return $rows;
    }
}
