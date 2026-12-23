<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Config\Icon;
use App\Web\Presenters\TaskChoiceOptions;
use PHPUnit\Framework\TestCase;

/**
 * Pins the task types the schedule and New Preset dialogs offer on the kind picker: one per
 * category in alphabetical order, each with its catalog icon and line, holding its tasks.
 */
final class TaskChoiceOptionsTest extends TestCase
{
    public function testTasksCarryTheirLabelCategoryIconAndDescription(): void
    {
        $tasks = TaskChoiceOptions::tasks([
            $this->definition('a1', 'Remux', 'convert', 'fa-shuffle', 'Video files are remuxed.'),
            $this->definition('b2', 'Odd Task', 'convert', '', ''),
        ]);

        self::assertSame([
            'a1' => ['label' => 'Remux', 'category' => 'convert', 'icon' => 'fa-solid fa-shuffle', 'description' => 'Video files are remuxed.', 'search' => ''],
            'b2' => ['label' => 'Odd Task', 'category' => 'convert', 'icon' => Icon::TaskFallback->classes(), 'description' => '', 'search' => ''],
        ], $tasks);
    }

    public function testKindsAreTheCategoriesInOrderWithTheirTasksByLabel(): void
    {
        $kinds = TaskChoiceOptions::kinds(TaskChoiceOptions::tasks([
            $this->definition('s1', 'System Thing', 'system', 'fa-bolt', 'One.'),
            $this->definition('c2', 'remux', 'convert', 'fa-shuffle', 'Two.'),
            $this->definition('c1', 'Convert to MKV', 'convert', 'fa-file-video', 'Three.'),
        ]), 'Add Schedule');

        self::assertSame(['convert', 'system'], array_column($kinds, 'key'));
        self::assertSame(['Convert', 'Convert', 'Add Schedule', Icon::TaskCategoryConvert->classes()], [
            $kinds[0]['name'], $kinds[0]['singular'], $kinds[0]['title'], $kinds[0]['icon'],
        ]);
        self::assertStringStartsWith('Remux files', $kinds[0]['line']);
        self::assertSame([
            ['value' => 'c1', 'label' => 'Convert to MKV', 'note' => '', 'logo' => '', 'icon' => 'fa-solid fa-file-video', 'description' => 'Three.', 'search' => ''],
            ['value' => 'c2', 'label' => 'remux', 'note' => '', 'logo' => '', 'icon' => 'fa-solid fa-shuffle', 'description' => 'Two.', 'search' => ''],
        ], $kinds[0]['services']);
    }

    public function testACategoryNoTaskDeclaredBeforeGetsATagAndNoLine(): void
    {
        $kinds = TaskChoiceOptions::kinds(TaskChoiceOptions::tasks([
            $this->definition('n1', 'New Thing', 'brandnew', 'fa-bolt', ''),
        ]), 'New Preset');

        self::assertSame(['Brandnew', '', Icon::Tag->classes()], [$kinds[0]['name'], $kinds[0]['line'], $kinds[0]['icon']]);
    }

    /** A category a registered task declares and the catalog or the lines lack shows a tag and an empty card. */
    public function testEveryRegisteredCategoryHasACatalogIconAndALine(): void
    {
        $kinds = TaskChoiceOptions::kinds(TaskChoiceOptions::tasks((new TaskRegistry())->all()), 'Add Schedule');

        self::assertNotEmpty($kinds);
        foreach ($kinds as $kind) {
            self::assertNotNull(Icon::tryFrom('task-category-' . $kind['key']), "The {$kind['key']} type has no task-category icon in the catalog.");
            self::assertNotSame('', $kind['line'], "The {$kind['key']} type has no line in TaskChoiceOptions.");
        }
    }

    /** The Export type holds the tasks that save a file the user keeps, and no Report task makes one. */
    public function testTheExportTypeHoldsTheTasksThatSaveAFile(): void
    {
        $kinds = TaskChoiceOptions::kinds(TaskChoiceOptions::tasks((new TaskRegistry())->all()), 'Run Task');
        $byKey = array_column($kinds, null, 'key');

        self::assertArrayHasKey('export', $byKey);
        self::assertSame(['Export Table View as CSV'], array_column($byKey['export']['services'], 'label'));
        self::assertSame(Icon::TaskCategoryExport->classes(), $byKey['export']['icon']);
        self::assertStringStartsWith('Save the media table', $byKey['export']['line']);
        self::assertNotContains('Write Artwork Files', array_column($byKey['manage']['services'], 'label'));
    }

    /**
     * A type's line names no action that none of its tasks takes, in the New Preset dialog and
     * in the Add Schedule dialog, because a line that promises moving or trashing files above a
     * list without such a task sends a person looking for a task that is not there. Each action
     * word of a line has to appear in the label of one of the type's tasks.
     *
     * @return iterable<string, array{0: string, 1: array<string, string>, 2: \Closure(TaskDefinition): bool}>
     */
    public static function dialogs(): iterable
    {
        yield 'New Preset' => ['New Preset', [], static fn(TaskDefinition $definition): bool => $definition->takesPresets()];
        yield 'Add Schedule' => ['Add Schedule', TaskChoiceOptions::SCHEDULE_LINES, static fn(TaskDefinition $definition): bool => $definition->scheduleRefusal() === null];
    }

    /**
     * @param array<string, string> $lines
     * @param \Closure(TaskDefinition): bool $offers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('dialogs')]
    public function testEveryActionALineNamesIsATaskOfItsType(string $title, array $lines, \Closure $offers): void
    {
        $tasks = TaskChoiceOptions::tasks(array_filter((new TaskRegistry())->all(), $offers));
        $kinds = $lines === [] ? TaskChoiceOptions::kinds($tasks, $title) : TaskChoiceOptions::kinds($tasks, $title, $lines);

        $wrong = [];
        foreach ($kinds as $kind) {
            $labels = strtolower(implode(' | ', array_column($kind['services'], 'label')));
            foreach (['move', 'copy', 'rename', 'trash', 'artwork', 'extract', 'remux', 'embed', 'join', 'split'] as $action) {
                if (preg_match('/\b' . $action . '/i', $kind['line']) === 1 && !str_contains($labels, $action)) {
                    $wrong[] = $kind['name'] . ' says "' . $action . '": ' . $kind['line'];
                }
            }
        }

        self::assertSame([], $wrong, 'A type line in ' . $title . ' names an action none of its tasks takes.');
    }

    /**
     * The Convert type also holds the two tasks for Dolby Vision, so a person who looks for one finds
     * the type by its line. A schedule can run neither Remux nor Extract Video, so its line names
     * what is left.
     */
    public function testTheConvertTypeNamesWhatItsDolbyVisionTasksDo(): void
    {
        $lines = [];
        foreach (self::dialogs() as $name => [$title, $given, $offers]) {
            $tasks = TaskChoiceOptions::tasks(array_filter((new TaskRegistry())->all(), $offers));
            $kinds = $given === [] ? TaskChoiceOptions::kinds($tasks, $title) : TaskChoiceOptions::kinds($tasks, $title, $given);
            $lines[$name] = array_column($kinds, 'line', 'key')['convert'] ?? '';
        }

        self::assertSame([
            'New Preset'   => 'Remux files, change their container, convert or remove their Dolby Vision, or pull their video into a file of its own.',
            'Add Schedule' => 'Change the container of video files to MKV or MP4, and convert or remove their Dolby Vision.',
        ], $lines);
    }

    private function definition(string $key, string $label, string $category, string $icon, string $description): TaskDefinition
    {
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getKey')->willReturn($key);
        $definition->method('getLabel')->willReturn($label);
        $definition->method('getCategory')->willReturn($category);
        $definition->method('getIcon')->willReturn($icon);
        $definition->method('getDescription')->willReturn($description);

        return $definition;
    }
}
