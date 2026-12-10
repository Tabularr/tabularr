<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every task's icon follows docs/STYLE_GUIDELINES.md "Task icons": it is a glyph of the bundled
 * Font Awesome Free solid set, no two tasks of one kind share it, and no two tasks a person can
 * run share it, because a person reads a row's status chip by its icon and two tasks with one
 * icon cannot be told apart there. A task's kind is the category the task picker groups it under,
 * and a task a person can run is one the task picker offers.
 */
final class TaskIconRuleTest extends TestCase
{
    private const string CATALOG = __DIR__ . '/../../../web/assets/js/app/font-awesome-solid-catalog.js';

    /** @return array<string, TaskDefinition> */
    private static function tasks(): array
    {
        return (new TaskRegistry())->builtIn();
    }

    public function testEveryTaskIconIsAGlyphOfTheBundledSolidSet(): void
    {
        $catalog = file_get_contents(self::CATALOG);
        self::assertNotFalse($catalog);
        preg_match_all('/"(fa-[a-z0-9-]+)"/', $catalog, $names);
        $glyphs = array_flip($names[1]);

        $outside = [];
        foreach (self::tasks() as $task) {
            if (!isset($glyphs[$task->getIcon()])) {
                $outside[] = $task->getLabel() . ': ' . $task->getIcon();
            }
        }

        self::assertSame([], $outside, 'These tasks declare an icon the bundled Font Awesome solid set does not draw.');
    }

    public function testNoTwoTasksOfOneKindShareAnIcon(): void
    {
        $byKind = [];
        foreach (self::tasks() as $task) {
            $byKind[$task->getCategory() . ' ' . $task->getIcon()][] = $task->getLabel();
        }

        self::assertSame([], self::shared($byKind), 'Tasks of one kind share an icon. Give each its own glyph in the kind\'s family.');
    }

    public function testNoTwoTasksAPersonCanRunShareAnIcon(): void
    {
        $byIcon = [];
        foreach (self::tasks() as $task) {
            if ($task->isTaskPickerEligible()) {
                $byIcon[$task->getIcon()][] = $task->getLabel();
            }
        }

        self::assertSame([], self::shared($byIcon), 'Tasks a person can run share an icon, so a status chip cannot tell them apart.');
    }

    /**
     * The rule reads the registry, so a declaration it judges must reach it. Rename from
     * MediaInfo is a task a person can run, beside Add Release Group Tags, whose icon is the tag.
     *
     * @return iterable<string, array{string}>
     */
    public static function runnableTasks(): iterable
    {
        yield 'Rename from MediaInfo' => ['Rename from MediaInfo'];
        yield 'Add Release Group Tags' => ['Add Release Group Tags'];
    }

    #[DataProvider('runnableTasks')]
    public function testTheRuleSeesTheTasksItJudges(string $label): void
    {
        $found = array_values(array_filter(self::tasks(), static fn(TaskDefinition $task): bool => $task->getLabel() === $label));

        self::assertCount(1, $found);
        self::assertTrue($found[0]->isTaskPickerEligible());
    }

    /**
     * The groups of more than one label, each as "key: label, label".
     *
     * @param array<string, list<string>> $groups
     * @return list<string>
     */
    private static function shared(array $groups): array
    {
        $shared = [];
        foreach ($groups as $key => $labels) {
            if (count($labels) > 1) {
                $shared[] = $key . ': ' . implode(', ', $labels);
            }
        }

        return $shared;
    }
}
