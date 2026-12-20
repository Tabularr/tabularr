<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\TaskCatalog;
use Site\Content\TaskPages;
use Tests\Support\Site\WritesSiteContent;

/**
 * Holds the manual to one page per built-in task, each in the shape of a task page, and proves
 * the check finds each fault.
 */
final class TaskManualPagesTest extends TestCase
{
    use WritesSiteContent;

    private const string SITE = __DIR__ . '/../../../site';

    public function testEveryBuiltInTaskHasOnePageInItsGroup(): void
    {
        $catalog = TaskCatalog::fromFile(self::SITE . '/' . TaskCatalog::FILE);

        self::assertCount(181, $catalog->keys(), 'The check read too few tasks to have read the catalog.');
        self::assertSame([], (new TaskPages(self::SITE . '/content', $catalog))->check());
    }

    public function testAWholeTaskPagePasses(): void
    {
        $root = $this->writeSite([
            'manual/find-tasks/_group.md'   => self::taskGroup('find', 1),
            'manual/find-tasks/find.md'     => self::taskPage('aaaa0001', 1),
            'manual/manage-tasks/_group.md' => self::taskGroup('manage', 2),
            'manual/manage-tasks/move.md'   => self::taskPage('aaaa0002', 1, self::WRITER_UNDO),
            'manual/manage-tasks/lead.md'   => self::page('Lead', 2, "Two tasks share this.\n", "covers: [content]\n"),
        ]);

        self::assertSame([], $this->check($root, ['aaaa0001', 'aaaa0002']));
    }

    public function testAMissingHeadingAnEmptySectionAndAMissingBlockFail(): void
    {
        $body  = self::body('aaaa0001');
        $root  = $this->writeSite([
            'manual/find-tasks/_group.md'   => self::taskGroup('find', 1),
            'manual/find-tasks/a.md'        => self::taskPage('aaaa0001', 1, null, str_replace("## Pitfalls and quirks\n\nNone.\n\n", '', $body)),
        ]);

        self::assertSame(
            ['manual/find-tasks/a.md has the sections "When to use it", "What it does", "How it works", "What it needs", "Options", "What it skips", "What overrides it", "Examples", '
                . 'and a task page has "When to use it", "What it does", "How it works", "What it needs", "Options", "What it skips", "What overrides it", "Pitfalls and quirks", "Examples"'],
            $this->check($root, ['aaaa0001']),
        );

        $root = $this->writeSite([
            'manual/find-tasks/_group.md'   => self::taskGroup('find', 1),
            'manual/find-tasks/a.md'        => self::taskPage('aaaa0001', 1, null, str_replace(
                ["## Pitfalls and quirks\n\nNone.\n", "<!-- task:options aaaa0001 -->", "```text title=\"Names\"\n## Not a heading\n```"],
                ["## Pitfalls and quirks\n\n", "<!-- task:options aaaa0002 -->", "```text title=\"Names\"\n## Not a heading\n```"],
                $body,
            )),
        ]);

        self::assertSame([
            'manual/find-tasks/a.md does not open "Options" with <!-- task:options aaaa0001 -->',
            'manual/find-tasks/a.md leaves "Pitfalls and quirks" empty',
        ], $this->check($root, ['aaaa0001']));
    }

    public function testAPageOpensWithWhenToUseItAndHoldsNoTextAboveIt(): void
    {
        $root = $this->writeSite([
            'manual/find-tasks/_group.md'   => self::taskGroup('find', 1),
            'manual/find-tasks/a.md'        => self::taskPage('aaaa0001', 1, null, str_replace("## When to use it\n\n", '', self::body('aaaa0001'))),
            'manual/manage-tasks/_group.md' => self::taskGroup('manage', 2),
            'manual/manage-tasks/b.md'      => self::taskPage('aaaa0002', 1, self::WRITER_UNDO, "Use it after a move.\n\n" . self::body('aaaa0002', self::WRITER_UNDO)),
        ]);

        self::assertSame([
            'manual/find-tasks/a.md has text above its first section, and a task page opens with "## When to use it"',
            'manual/find-tasks/a.md has the sections "What it does", "How it works", "What it needs", "Options", "What it skips", "What overrides it", "Pitfalls and quirks", "Examples", '
                . 'and a task page has "When to use it", "What it does", "How it works", "What it needs", "Options", "What it skips", "What overrides it", "Pitfalls and quirks", "Examples"',
            'manual/manage-tasks/b.md has text above its first section, and a task page opens with "## When to use it"',
        ], $this->check($root, ['aaaa0001', 'aaaa0002']));
    }

    public function testUndoMustBeThereAndAWriterMustLinkWhereItsChangesCanBeTakenBack(): void
    {
        $root = $this->writeSite([
            'manual/find-tasks/_group.md'   => self::taskGroup('find', 1),
            'manual/find-tasks/a.md'        => self::taskPage('aaaa0001', 1, null, str_replace("### Undo\n\nIt changes no file.\n", '', self::body('aaaa0001'))),
            'manual/manage-tasks/_group.md' => self::taskGroup('manage', 2),
            'manual/manage-tasks/b.md'      => self::taskPage('aaaa0002', 1, 'The old file goes to [the trash](/manual/tasks/trash#restore-a-file).'),
        ]);

        self::assertSame([
            'manual/find-tasks/a.md has no "### Undo" in "How it works"',
            'manual/manage-tasks/b.md does not link to staged-files in "### Undo", and the task sets stages_output',
            'manual/manage-tasks/b.md does not link to file-history in "### Undo", and the task sets writes_files',
        ], $this->check($root, ['aaaa0001', 'aaaa0002']));
    }

    public function testEachTaskHasOnePageInTheGroupOfItsCategory(): void
    {
        $root = $this->writeSite([
            'manual/find-tasks/_group.md'   => self::taskGroup('find', 1),
            'manual/find-tasks/a.md'        => self::taskPage('aaaa0001', 1),
            'manual/find-tasks/b.md'        => self::taskPage('aaaa0001', 2),
            'manual/find-tasks/c.md'        => self::page('Two', 3, '', "covers: [task:aaaa0001, task:aaaa0002]\n"),
            'manual/find-tasks/d.md'        => self::taskPage('ffff9999', 4),
            'manual/find-tasks/e.md'        => self::taskPage('aaaa0002', 5, self::WRITER_UNDO),
            'manual/tasks/_group.md'        => self::group('Tasks', 3),
            'manual/tasks/elsewhere.md'     => self::page('Elsewhere', 1, '', "covers: [task:aaaa0003]\n"),
        ]);

        self::assertSame([
            'The category manage has no task group in the manual',
            'The category system has no task group in the manual',
            'manual/find-tasks/b.md claims task:aaaa0001, which manual/find-tasks/a.md already claims',
            'manual/find-tasks/c.md claims 2 tasks, and a task page claims one',
            'manual/find-tasks/d.md claims task:ffff9999, which no built-in task has',
            'manual/find-tasks/e.md claims a task of the category manage, which the group find-tasks does not hold',
            'task:aaaa0003 has no page in a task group',
        ], $this->check($root, ['aaaa0001', 'aaaa0002', 'aaaa0003']));
    }

    public function testATaskPageClaimsItsTasksHelpTopicAndNoOtherPageDoes(): void
    {
        $root = $this->writeSite([
            'manual/find-tasks/_group.md'   => self::taskGroup('find', 1),
            'manual/find-tasks/a.md'        => self::page('A', 1, self::body('aaaa0001'), "covers: [task:aaaa0001]\n"),
            'manual/tasks/_group.md'        => self::group('Tasks', 3),
            'manual/tasks/b.md'             => self::page('B', 1, '', "help:\n  - task:aaaa0001#undo\n  - task:aaaa0003\n"),
        ]);

        self::assertSame([
            'manual/find-tasks/a.md does not claim the help topic task:aaaa0001, which Tabularr links its task to',
            'manual/tasks/b.md claims the help topic task:aaaa0001, and manual/find-tasks/a.md is the page of that task',
            'manual/tasks/b.md claims the help topic task:aaaa0003, and no page in a task group claims that task',
        ], $this->check($root, ['aaaa0001']));
    }

    public function testEachCategoryHasOneGroupNamedAndDrawnAsRunTaskShowsIt(): void
    {
        $root = $this->writeSite([
            'manual/find-tasks/_group.md'   => self::taskGroup('find', 1),
            'manual/finders/_group.md'      => "---\ntitle: Finders\norder: 2\nicon: task-category-search\ncategory: find\n---\n",
            'manual/old-tasks/_group.md'    => self::taskGroup('legacy', 3),
            'manual/tasks/_group.md'        => self::group('Tasks', 4),
            'manual/system-tasks/_group.md' => self::taskGroup('system', 5),
        ]);

        self::assertSame([
            'manual/finders/_group.md holds the category find, which manual/find-tasks already holds',
            'manual/finders/_group.md has the title "Finders", and Run Task names the category "Find"',
            'manual/finders/_group.md has the icon "task-category-search", and Run Task draws the category with task-category-find',
            'manual/old-tasks/_group.md holds the category legacy, which no built-in task declares',
            'The category manage has no task group in the manual',
            'The task groups stand together in the order Run Task lists their categories, find, system, legacy, '
                . 'and the menu has find-tasks, finders, old-tasks, tasks, system-tasks',
            'task:aaaa0002 has no page in a task group',
            'task:aaaa0003 has no page in a task group',
            'task:aaaa0004 has no page in a task group',
        ], $this->check($root, ['aaaa0002', 'aaaa0003', 'aaaa0004']));
    }

    public function testAPageThatNamesAToolItsNeedsListLeavesOutFails(): void
    {
        $body = str_replace(
            '1. It reads each file.',
            '1. It reads each track with mkvmerge, and {setting:tools.ffprobe_path} reads an MP4. The mkvmerge cache keeps the answer.',
            self::body('aaaa0001'),
        );
        $root = $this->writeSite([
            'manual/find-tasks/_group.md'   => self::taskGroup('find', 1),
            'manual/find-tasks/a.md'        => self::taskPage('aaaa0001', 1, null, $body),
            'manual/manage-tasks/_group.md' => self::taskGroup('manage', 2),
            'manual/manage-tasks/b.md'      => self::taskPage('aaaa0002', 1, self::WRITER_UNDO, str_replace(
                '1. It reads each file.',
                '1. It writes the file with FFmpeg, and the MediaInfo program reads it.',
                self::body('aaaa0002', self::WRITER_UNDO),
            )),
        ]);

        self::assertSame([
            'manual/find-tasks/a.md names ffprobe in "How it works" or "What it needs", and the task declares no use of it, so its needs list leaves it out',
            'manual/find-tasks/a.md names mkvmerge in "How it works" or "What it needs", and the task declares no use of it, so its needs list leaves it out',
        ], $this->check($root, ['aaaa0001', 'aaaa0002']));
    }

    /** The Undo part of a task that writes and stages, linking every place it names. */
    private const string WRITER_UNDO = 'With *Finished Output* set to Always Wait, [Staged Files](/manual/tasks/staged-files) holds the new file. '
        . 'After, [the trash](/manual/tasks/trash) keeps the old one and [File History](../tasks/file-history.md#restore-a-version) restores it.';

    /**
     * @param list<string> $keys The built-in tasks of this case, each of which needs a page.
     * @return list<string>
     */
    private function check(string $root, array $keys): array
    {
        return (new TaskPages($root . '/content', self::catalog($keys)))->check();
    }

    /**
     * The group of a task category, titled and drawn as Run Task's sidebar shows it.
     */
    private static function taskGroup(string $category, int $order): string
    {
        return "---\ntitle: " . ucfirst($category) . "\norder: {$order}\nicon: task-category-{$category}\ncategory: {$category}\n---\n";
    }

    private static function taskPage(string $key, int $order, ?string $undo = null, ?string $body = null): string
    {
        return self::page('Task ' . $key, $order, $body ?? self::body($key, $undo), "covers: [task:{$key}]\nhelp: task:{$key}\n");
    }

    private static function body(string $key, ?string $undo = null): string
    {
        $undo ??= 'It changes no file.';

        return <<<MD
            ## When to use it

            Who reaches for it.

            ## What it does

            A problem.

            ## How it works

            <!-- task:summary {$key} -->

            1. It reads each file.

            ### Undo

            {$undo}

            ### After the run

            The results list.

            ## What it needs

            <!-- task:needs {$key} -->

            ## Options

            <!-- task:options {$key} -->

            ## What it skips

            <!-- task:skips {$key} -->

            ## What overrides it

            <!-- task:overrides {$key} -->

            ## Pitfalls and quirks

            None.

            ## Examples

            ```text title="Names"
            ## Not a heading
            ```

            MD;
    }

    /** @param list<string> $keys */
    private static function catalog(array $keys): TaskCatalog
    {
        $task = static fn(string $category, bool $writes): array => [
            'label'    => 'Task',
            'category' => $category,
            'scope'    => 'user',
            'changes'  => ['writes_files' => $writes, 'mutates_files' => $writes, 'stages_output' => $writes],
        ];

        $tasks = [
            'aaaa0001' => $task('find', false),
            'aaaa0002' => $task('manage', true) + ['needs' => ['tools_for' => [['files' => 'An MP4', 'tools' => [['name' => 'FFmpeg', 'setting' => 'tools.ffmpeg_path']]]]]],
            'aaaa0003' => $task('system', false),
            'aaaa0004' => $task('find', false),
        ];

        return new TaskCatalog(['tasks' => array_intersect_key($tasks, array_flip($keys))]);
    }
}
