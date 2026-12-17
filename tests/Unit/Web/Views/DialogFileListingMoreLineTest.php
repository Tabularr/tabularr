<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Services\SelectionFileListing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Delete, Move, and Copy dialogs list the first thousand files a button acts on, and count the
 * rest in one sentence below the list and outside its fold, in the warning color with the warning
 * icon, so it shows whether the fold is open or closed and needs no scrolling. TrashDialogViewTest
 * checks the same line in each mode of Delete.
 */
final class DialogFileListingMoreLineTest extends TestCase
{
    public function testTheDialogsListAThousandFilesBeforeTheyCountTheRest(): void
    {
        self::assertSame(1000, SelectionFileListing::LIMIT);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function dialogs(): iterable
    {
        yield 'Copy, many' => ['partials/ctx-dialog-path-copy.php', 301, '301 more files are not listed, and they are copied too.'];
        yield 'Copy, one' => ['partials/ctx-dialog-path-copy.php', 1, '1 more file is not listed, and it is copied too.'];
        yield 'Move, many' => ['partials/ctx-dialog-path-move.php', 301, '301 more files are not listed, and they are moved too.'];
        yield 'Move, one' => ['partials/ctx-dialog-path-move.php', 1, '1 more file is not listed, and it is moved too.'];
    }

    #[DataProvider('dialogs')]
    public function testMoveAndCopySayTheFilesTheyDoNotListAreMovedOrCopiedToo(string $view, int $more, string $sentence): void
    {
        $html = $this->renderPathDialog($view, $more);

        self::assertMoreLineFollowsTheFold($html, $sentence);
    }

    /** Folders mode counts the files its folders hold past the names it lists, in the same line. */
    #[DataProvider('folderDialogs')]
    public function testFoldersCountsTheFilesItsFoldersHoldPastTheNamesItLists(string $view, string $sentence): void
    {
        $html = $this->renderPathDialog($view, 0, 'folders');

        self::assertMoreLineFollowsTheFold($html, $sentence);
        self::assertStringNotContainsString(' more\n', $html);
    }

    /** @return iterable<string, array{string, string}> */
    public static function folderDialogs(): iterable
    {
        yield 'Move' => ['partials/ctx-dialog-path-move.php', '1,203 more files are not listed, and they are moved too.'];
        yield 'Copy' => ['partials/ctx-dialog-path-copy.php', '1,203 more files are not listed, and they are copied too.'];
    }

    public function testAListThatNamesEveryFileHasNoMoreLine(): void
    {
        self::assertStringNotContainsString('ctx-dialog-affected-more', $this->renderPathDialog('partials/ctx-dialog-path-move.php', 0));
    }

    /** The sentence stands right after the fold, once, with the warning icon, and the fold holds no count. */
    public static function assertMoreLineFollowsTheFold(string $html, string $sentence): void
    {
        self::assertMatchesRegularExpression(
            '~</details>\s*<div class="inline-status inline-status--warning ctx-dialog-affected-more"><i class="[^"]*inline-status__icon" aria-hidden="true"></i><span class="inline-status__text"><strong>' . preg_quote($sentence, '~') . '</strong></span></div>~',
            $html,
        );
        self::assertSame(1, substr_count($html, 'ctx-dialog-affected-more'));
        self::assertDoesNotMatchRegularExpression('~<details[^>]*>(?:(?!</details>).)*ctx-dialog-affected-more~s', $html, 'The line is outside the fold.');
        self::assertStringNotContainsString('>and ', $html);
    }

    private function renderPathDialog(string $view, int $more, string $openMode = 'files'): string
    {
        $mode = static fn(string $value, bool $enabled): array => [
            'value' => $value, 'label' => ucfirst($value), 'enabled' => $enabled, 'reason' => $enabled ? '' : 'Not here.', 'help' => '',
            'sourceLabel' => '1 file', 'sourceDisplay' => '/media/Series/Show/episode.mkv', 'destination' => '/media/Archive', 'resultSuffix' => '', 'resultCount' => 1,
        ];

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($view, [
            'fileIds' => [7],
            'folderPaths' => [],
            'prefillPath' => '/media/Archive',
            'noteText' => '',
            'errorMessage' => '',
            'operationModeData' => [
                'mode' => $openMode,
                'options' => [$mode('files', true), $mode('folders', $openMode === 'folders'), $mode('titles', false)],
                'folderPaths' => [],
                'titlePaths' => [],
                'movingTitle' => false,
            ],
            'csrfToken' => 'test-token',
            'affectedByMode' => [
                'files' => [
                    'listing' => ['groups' => [['folder' => '/media/Series/Show', 'files' => [['name' => 'episode.mkv', 'hidden' => false]]]], 'more' => $more],
                    'summary' => '1 File',
                ],
                'folders' => $openMode === 'folders' ? ['affectedFiles' => [], 'affectedFileTotal' => 0, 'affectedFolders' => [
                    ['path' => '/media/Series/Show', 'name' => 'Show', 'fileCount' => 1200, 'files' => ['E1.mkv'], 'hidden' => []],
                    ['path' => '/media/Series/Other', 'name' => 'Other', 'fileCount' => 5, 'files' => ['F1.mkv'], 'hidden' => []],
                ]] : ['affectedFiles' => [], 'affectedFolders' => []],
                'titles' => ['affectedFiles' => [], 'affectedFolders' => []],
            ],
            'favoritePaths' => [],
            'askConnectionsData' => ['enabled' => true, 'names' => ['Jellyfin']],
            'askConnectionsDefaultChecked' => true,
            'fileUseDefaultChecked' => true,
        ]);
    }
}
