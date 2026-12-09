<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Presenters\ViewEscape;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Pins the compact single-folder move hierarchy rendered by the shared dialog.
 */
final class MoveDialogViewTest extends TestCase
{
    public function testSingleFolderMoveUsesCompactModeAndAlignedPathRows(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $titlePath = '/media/Series/ANIME/Akane-banashi (2026)';
        $seasonPath = $titlePath . '/Season 01';

        $html = $renderer->render('partials/ctx-dialog-path-move.php', [
            'fileIds' => [],
            'folderPaths' => [$seasonPath],
            'prefillPath' => $titlePath,
            'noteText' => '1 folder selected.',
            'errorMessage' => '',
            'operationModeData' => [
                'mode' => 'folders',
                'options' => [
                    [
                        'value' => 'files',
                        'label' => 'Files',
                        'enabled' => true,
                        'reason' => '',
                        'help' => 'Puts each file straight into the destination, without its folders.',
                        'sourceLabel' => '1 file from 1 folder',
                        'sourceDisplay' => $seasonPath . '/episode.mkv',
                        'destination' => $titlePath,
                        'resultSuffix' => '',
                        'resultCount' => 1,
                    ],
                    [
                        'value' => 'folders',
                        'label' => 'Folders',
                        'enabled' => true,
                        'reason' => '',
                        'help' => 'Preserves each selected folder name and its subfolders.',
                        'sourceLabel' => 'Season 01',
                        'sourceDisplay' => $seasonPath,
                        'destination' => $titlePath,
                        'resultSuffix' => 'Season 01',
                        'resultCount' => 1,
                    ],
                    [
                        'value' => 'titles',
                        'label' => 'Titles',
                        'enabled' => true,
                        'reason' => '',
                        'help' => 'Takes the whole title folder each selected folder is in.',
                        'sourceLabel' => 'Akane-banashi (2026)',
                        'sourceDisplay' => $titlePath,
                        'destination' => '/media/Series/ANIME',
                        'resultSuffix' => 'Akane-banashi (2026)',
                        'resultCount' => 1,
                    ],
                ],
                'folderPaths' => [$seasonPath],
                'titlePaths' => [$titlePath],
                'movingTitle' => false,
            ],
            'csrfToken' => 'test-token',
            'affectedByMode' => [
                'files' => [
                    'affectedFiles' => [[
                        'id' => 1,
                        'filename' => 'episode.mkv',
                        'dir' => $seasonPath,
                    ]],
                    'affectedFolders' => [],
                ],
                'folders' => [
                    'affectedFiles' => [],
                    'affectedFolders' => [[
                        'path' => $seasonPath,
                        'name' => 'Season 01',
                        'fileCount' => 1,
                        'files' => ['episode.mkv'],
                    ]],
                ],
                'titles' => [
                    'affectedFiles' => [],
                    'affectedFolders' => [],
                ],
            ],
            'favoritePaths' => [],
            'askConnectionsData' => ['enabled' => true, 'names' => ['Plex']],
            'askConnectionsDefaultChecked' => true,
            'fileUseDefaultChecked' => true,
        ]);

        self::assertStringContainsString('<span class="ctx-dialog-move-mode-label">Mode</span>', $html);
        self::assertStringContainsString('class="segmented-control ctx-dialog-operation-modes"', $html);
        self::assertStringContainsString('type="hidden" name="operation_mode" value="folders"', $html);
        self::assertStringContainsString('data-operation-mode="files"', $html);
        self::assertStringContainsString('data-operation-mode="folders"', $html);
        self::assertStringContainsString('data-operation-mode="titles"', $html);
        self::assertStringContainsString('data-tooltip="Takes the whole title folder each selected folder is in."', $html);
        self::assertStringContainsString('data-path-operation-source-name', $html);
        self::assertStringContainsString('>Season 01</span>', $html);
        self::assertStringContainsString('<dl class="ctx-dialog-move-paths">', $html);
        self::assertStringContainsString('<dt>From</dt>', $html);
        self::assertStringContainsString('<dt>To</dt>', $html);
        self::assertStringContainsString('data-path-operation-source>' . ViewEscape::shownPath($seasonPath) . '</code>', $html);
        self::assertStringContainsString(
            'data-path-operation-result>' . ViewEscape::shownPath($seasonPath) . '</code>',
            $html,
        );
        self::assertStringNotContainsString('Selected folder', $html);
        self::assertStringNotContainsString('Entire title', $html);
        self::assertStringNotContainsString('ctx-dialog-move-preview', $html);
        self::assertStringNotContainsString('<dt>Result</dt>', $html);
        self::assertStringNotContainsString('class="ctx-dialog-note"', $html);
        // The fold names what the Folders button acts on.
        self::assertStringContainsString('<summary class="ctx-dialog-affected-summary">1 Folder</summary>', $html);
        self::assertStringContainsString('Ask Connections to Rescan', $html);
        self::assertStringContainsString('name="ask_connections_to_rescan"', $html);
        self::assertStringContainsString('Ask connections to rescan', $html);
    }

    public function testCopyDialogUsesTheSameExplicitOperationModes(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $sourcePath = '/media/Series/Show/episode.mkv';

        $html = $renderer->render('partials/ctx-dialog-path-copy.php', [
            'fileIds' => [7],
            'folderPaths' => [],
            'prefillPath' => '/media/Archive',
            'noteText' => '1 file selected.',
            'errorMessage' => '',
            'operationModeData' => [
                'mode' => 'files',
                'options' => [
                    [
                        'value' => 'files',
                        'label' => 'Files',
                        'enabled' => true,
                        'reason' => '',
                        'help' => 'Puts each file straight into the destination, without its folders.',
                        'sourceLabel' => '1 file',
                        'sourceDisplay' => $sourcePath,
                        'destination' => '/media/Archive',
                        'resultSuffix' => '',
                        'resultCount' => 1,
                    ],
                    [
                        'value' => 'folders',
                        'label' => 'Folders',
                        'enabled' => false,
                        'reason' => 'Folders works on a selection of folders alone.',
                        'help' => 'Preserves each selected folder name and its subfolders.',
                        'sourceLabel' => '0 folders',
                        'sourceDisplay' => '0 folders',
                        'destination' => '',
                        'resultSuffix' => '',
                        'resultCount' => 0,
                    ],
                    [
                        'value' => 'titles',
                        'label' => 'Titles',
                        'enabled' => false,
                        'reason' => 'Titles works on a selection of folders alone.',
                        'help' => 'Takes the whole title folder each selected folder is in.',
                        'sourceLabel' => '0 titles',
                        'sourceDisplay' => '0 titles',
                        'destination' => '',
                        'resultSuffix' => '',
                        'resultCount' => 0,
                    ],
                ],
                'folderPaths' => [],
                'titlePaths' => [],
                'movingTitle' => false,
            ],
            'csrfToken' => 'test-token',
            'affectedByMode' => [
                'files' => [
                    'affectedFiles' => [[
                        'id' => 7,
                        'filename' => 'episode.mkv',
                        'dir' => '/media/Series/Show',
                    ]],
                    'affectedFolders' => [],
                ],
                'folders' => ['affectedFiles' => [], 'affectedFolders' => []],
                'titles' => ['affectedFiles' => [], 'affectedFolders' => []],
            ],
            'favoritePaths' => [],
            'askConnectionsData' => ['enabled' => true, 'names' => ['Jellyfin']],
            'askConnectionsDefaultChecked' => true,
            'fileUseDefaultChecked' => true,
        ]);

        self::assertStringContainsString('data-path-operation="copy"', $html);
        self::assertStringContainsString('type="hidden" name="operation_mode" value="files"', $html);
        self::assertStringContainsString('data-operation-mode="files"', $html);
        self::assertStringContainsString('data-operation-mode="folders"', $html);
        self::assertStringContainsString('data-operation-mode="titles"', $html);
        self::assertStringContainsString('data-path-operation-source>' . ViewEscape::shownPath($sourcePath) . '</code>', $html);
        self::assertStringContainsString('data-path-operation-result>' . ViewEscape::shownPath('/media/Archive') . '</code>', $html);
        self::assertStringNotContainsString('class="ctx-dialog-note"', $html);
        self::assertStringContainsString('name="ask_connections_to_rescan"', $html);
    }
    /** A selection with no file of the library says there is nothing to do and draws no button that acts. */
    public function testMoveAndCopyWithNothingToDoSaySoAndDrawNoButtonThatActs(): void
    {
        foreach (['move' => 'There is nothing to move.', 'copy' => 'There is nothing to copy.'] as $dialog => $title) {
            $html = $this->renderZero($dialog, [false, false, false]);

            self::assertStringContainsString('<p class="empty-state__title">' . $title . '</p>', $html, $dialog);
            self::assertStringContainsString('<p class="empty-state__hint">The library holds no file in this folder.</p>', $html, $dialog);
            self::assertDoesNotMatchRegularExpression('/<button[^>]*type="submit"/', $html, $dialog);
            self::assertStringNotContainsString('name="destination_path"', $html, $dialog);
            self::assertStringNotContainsString('name="ask_connections_to_rescan"', $html, $dialog);
            self::assertStringNotContainsString('modal-footer', $html, $dialog);
            self::assertStringContainsString('data-action="ctx.dismiss"', $html, $dialog);
        }
    }

    /** An opening mode that covers no file keeps its button off until another mode is chosen. */
    public function testAnOpeningModeThatCoversNoFileKeepsTheButtonOff(): void
    {
        foreach (['move' => 'Move', 'copy' => 'Copy'] as $dialog => $label) {
            $html = $this->renderZero($dialog, [false, false, true]);

            self::assertMatchesRegularExpression('/<button type="submit"[^>]*data-path-operation-submit\s+disabled\s*>' . $label . '</', $html, $dialog);
            self::assertStringContainsString('The library holds no file in this folder.', $html, $dialog);
            self::assertStringContainsString('name="destination_path"', $html, $dialog);
            self::assertMatchesRegularExpression('/data-action="ctx.dismiss">Cancel</', $html, $dialog);
        }
    }

    /** @param array{bool, bool, bool} $enabled Files, Folders and Titles. */
    private function renderZero(string $dialog, array $enabled): string
    {
        $folder = '/media/Series/Show/Extras';
        $reasons = ['The library holds no file of this selection.', 'The library holds no file in this folder.', $enabled[2] ? '' : 'The library holds no file in this title.'];
        $options = [];
        foreach (['files', 'folders', 'titles'] as $i => $value) {
            $options[] = [
                'value' => $value, 'label' => ucfirst($value), 'enabled' => $enabled[$i], 'reason' => $reasons[$i], 'help' => '',
                'sourceLabel' => $value === 'files' ? '0 files from 1 folder' : 'Extras', 'sourceDisplay' => $folder,
                'destination' => '/media/Series/Show', 'resultSuffix' => '', 'resultCount' => $value === 'files' ? 0 : 1,
            ];
        }

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/ctx-dialog-path-' . $dialog . '.php', [
            'fileIds' => [],
            'folderPaths' => [$folder],
            'prefillPath' => '',
            'noteText' => '',
            'errorMessage' => '',
            'operationModeData' => ['mode' => 'folders', 'options' => $options, 'folderPaths' => [$folder], 'titlePaths' => ['/media/Series/Show'], 'movingTitle' => false],
            'csrfToken' => 'test-token',
            'affectedByMode' => [
                'files' => ['affectedFiles' => [], 'affectedFileTotal' => 0, 'affectedFolders' => []],
                'folders' => ['affectedFiles' => [], 'affectedFileTotal' => 0, 'affectedFolders' => [['path' => $folder, 'name' => 'Extras', 'fileCount' => 0, 'files' => []]]],
                'titles' => ['affectedFiles' => [], 'affectedFileTotal' => 0, 'affectedFolders' => []],
            ],
            'favoritePaths' => [],
            'askConnectionsData' => ['enabled' => true, 'names' => ['Plex']],
            'askConnectionsDefaultChecked' => true,
            'fileUseDefaultChecked' => true,
        ]);
    }
}
