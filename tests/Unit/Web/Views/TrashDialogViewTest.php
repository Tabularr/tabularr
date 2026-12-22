<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Presenters\ModalArt;
use App\Web\Services\SelectionFileListing;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Pins what the Delete dialog draws, since its form posts exactly the controls it renders.
 *
 * The removal from Sonarr starts unchecked, and a checked removal keeps the Titles button off
 * until Confirm Removal is checked too. Only the active mode's fieldset is enabled, so a post
 * carries that mode's options alone. tests/js/trash-dialog.test.js drives the same hooks.
 */
final class TrashDialogViewTest extends TestCase
{
    public function testTitlesStartsWithTheRemovalUncheckedAndItsWarningHidden(): void
    {
        $html = $this->render('titles');

        self::assertMatchesRegularExpression('/<fieldset[^>]*data-trash-mode="titles">/', $html);
        self::assertMatchesRegularExpression('/<fieldset[^>]*data-trash-mode="files" hidden disabled>/', $html);
        self::assertMatchesRegularExpression('/<fieldset[^>]*data-trash-mode="folders" hidden disabled>/', $html);
        self::assertDoesNotMatchRegularExpression('/name="remove_from_media_manager"[^>]*checked/', $html);
        self::assertMatchesRegularExpression('/<div[^>]*data-trash-removal-callout[^>]*hidden/', $html);
        self::assertMatchesRegularExpression('/name="confirm_removal"[^>]*disabled/', $html);
        self::assertMatchesRegularExpression('/name="add_list_exclusion"[^>]*disabled/', $html);
        self::assertSame(1, preg_match('/name="add_list_exclusion"[^>]*aria-describedby="([^"]+)"/', $html, $reason));
        self::assertStringContainsString('id="' . ($reason[1] ?? '') . '">Check &quot;Remove from Sonarr&quot; first.', $html);
        self::assertSame(1, preg_match('/name="remove_from_media_manager"[^>]*aria-describedby="([^"]+)"/', $html, $note));
        self::assertStringContainsString('id="' . ($note[1] ?? '') . '">Deletes each series, movie, or album from the media manager that owns it.', $html);
        self::assertSame('Delete Title', $this->titlesButton($html)['label']);
        self::assertFalse($this->titlesButton($html)['disabled']);
        self::assertStringContainsString('all 3 files, 1 selected', $html);
    }

    public function testACheckedRemovalWaitsForConfirmRemoval(): void
    {
        $html = $this->render('titles', ['remove_from_media_manager' => true, 'confirm_removal' => false]);

        self::assertMatchesRegularExpression('/name="remove_from_media_manager"[^>]*checked/', $html);
        self::assertDoesNotMatchRegularExpression('/<div[^>]*data-trash-removal-callout[^>]*hidden/', $html);
        self::assertStringContainsString('Sonarr deletes this title with its download history, blocklist entries, and settings. This&nbsp;cannot be undone.', $html);
        self::assertDoesNotMatchRegularExpression('/name="confirm_removal"[^>]*(checked|disabled)/', $html);
        self::assertSame('Delete and Remove from Sonarr', $this->titlesButton($html)['label']);
        self::assertTrue($this->titlesButton($html)['disabled']);
        self::assertStringContainsString('btn--danger', $this->titlesButton($html)['tag']);
    }

    public function testAConfirmedRemovalCanSubmit(): void
    {
        $html = $this->render('titles', ['remove_from_media_manager' => true, 'confirm_removal' => true]);

        self::assertMatchesRegularExpression('/name="confirm_removal"[^>]*checked/', $html);
        self::assertFalse($this->titlesButton($html)['disabled']);
    }

    public function testARemovalNoMediaManagerCoversIsOffWithItsReason(): void
    {
        $html = $this->render('titles', ['remove_from_media_manager' => true], removal: [
            'enabled' => false, 'label' => 'Remove from Media Manager', 'reason' => 'No media manager connection covers this title.',
        ]);

        self::assertMatchesRegularExpression('/name="remove_from_media_manager"[^>]*disabled/', $html);
        self::assertStringContainsString('No media manager connection covers this title.', $html);
        self::assertSame('Delete Title', $this->titlesButton($html)['label']);
        self::assertFalse($this->titlesButton($html)['disabled']);
    }

    /**
     * Files is the checked files the table shows, which its fold names and its button counts,
     * and never a file the filters hide.
     */
    /**
     * Titles lists, under each title's name and count, the files its button trashes grouped by
     * folder, marks the ones the filters hide, and counts the files past the fold's limit.
     */
    public function testTitlesListsEachTitlesFilesByFolderUnderItsName(): void
    {
        $listing = SelectionFileListing::ofSections([
            [['path' => '/media/Film/Film.mkv', 'hidden' => false]],
            [['path' => '/media/Show/Season 01/E1.mkv', 'hidden' => false], ['path' => '/media/Show/Season 01/E2.mkv', 'hidden' => true]],
            [['path' => '/media/Zed/Zed.mkv', 'hidden' => false]],
        ], 3);
        $html = $this->render('titles', titles: [
            ['id' => 8, 'name' => 'Film', 'path' => '/media/Film', 'fileCount' => 1, 'selectedCount' => 1, 'groups' => $listing['sections'][0]],
            ['id' => 7, 'name' => 'Show', 'path' => '/media/Show', 'fileCount' => 2, 'selectedCount' => 1, 'groups' => $listing['sections'][1]],
            ['id' => 9, 'name' => 'Zed', 'path' => '/media/Zed', 'fileCount' => 1, 'selectedCount' => 0, 'groups' => $listing['sections'][2]],
        ], titlesMore: $listing['more']);
        $titles = $this->fieldset($html, 'titles');

        self::assertStringContainsString('<summary class="ctx-dialog-affected-summary">3 Titles</summary>', $titles);
        self::assertMatchesRegularExpression('~ctx-dialog-affected-title".*?Film</span>\s*<span class="ctx-dialog-affected-group-count">its file</span>.*?/media/Film.*?<bdi>Film\.mkv</bdi>~s', $titles);
        self::assertMatchesRegularExpression('~Show</span>\s*<span class="ctx-dialog-affected-group-count">all 2 files, 1 selected</span>.*?/media/Show/Season 01.*?<bdi>E1\.mkv</bdi>.*?<bdi>E2\.mkv</bdi></span>\s*<span class="ctx-dialog-affected-item-mark">Hidden by filters</span>~s', $titles);
        self::assertStringNotContainsString('Zed', $titles);
        DialogFileListingMoreLineTest::assertMoreLineFollowsTheFold($titles, '1 more file is not listed, and it moves to the trash too.');
    }

    /** Each mode counts the files its fold does not list in one sentence below the fold. */
    public function testEachModeSaysTheFilesItDoesNotListMoveToTheTrashToo(): void
    {
        foreach (['files' => '1 more file is', 'folders' => '1 more file is'] as $mode => $start) {
            DialogFileListingMoreLineTest::assertMoreLineFollowsTheFold(
                $this->fieldset($this->render($mode, listLimit: 1), $mode),
                $start . ' not listed, and it moves to the trash too.',
            );
        }
        $titles = $this->fieldset($this->render('titles', titlesMore: 301), 'titles');
        DialogFileListingMoreLineTest::assertMoreLineFollowsTheFold($titles, '301 more files are not listed, and they move to the trash too.');
    }

    /**
     * Dry Run is a button of its own beside each mode's button, so the red button always runs for
     * real and the Dry Run button always runs a dry run, and the dialog holds no Dry Run switch.
     * A dialog opened as Edit Options on a dry run opens it looks the same.
     */
    public function testADryRunButtonStandsBesideEachRedButton(): void
    {
        $tooltip = 'Lists what would go to the trash, and moves, deletes, and removes nothing.';
        foreach ([$this->render('files'), $this->render('files', ['dry_run' => true, 'ask_connections_to_rescan' => true])] as $html) {
            self::assertStringNotContainsString('type="checkbox" name="dry_run"', $html);
            self::assertStringContainsString('<button type="submit" class="btn btn--ghost" name="dry_run" value="1" data-trash-mode-for="files" data-trash-dry-run data-tooltip="' . $tooltip . '">Dry Run</button>'
                . "\n" . '                    <button type="submit" class="btn btn--danger" data-trash-mode-for="files" data-label-plain="Trash 2 Files">Trash 2 Files</button>', $html);
        }
        $titles = $this->render('titles');
        self::assertMatchesRegularExpression('/<button type="submit" class="btn btn--ghost" name="dry_run" value="1" data-trash-mode-for="titles" data-trash-dry-run data-trash-titles-dry-run data-tooltip="[^"]+"[^>]*>Dry Run<\/button>/', $titles);
        self::assertSame(1, substr_count($titles, 'data-trash-mode-for="titles" data-trash-dry-run'));
    }

    public function testFilesNamesTheFilesTheTableShowsAndItsButtonCountsThem(): void
    {
        $html = $this->render('files', hidden: 1);
        $files = $this->fieldset($html, 'files');

        self::assertStringContainsString('Move 1 file to the trash?', $files);
        self::assertStringContainsString('<summary class="ctx-dialog-affected-summary">1 File</summary>', $files);
        self::assertStringContainsString('E1.mkv', $files);
        self::assertStringNotContainsString('E2.mkv', $files);
        self::assertStringNotContainsString('Hidden by filters', $files);
        self::assertStringContainsString('name="files_hash" value="' . str_repeat('b', 64) . '"', $files);
        self::assertMatchesRegularExpression('/<button type="submit" class="btn btn--danger" data-trash-mode-for="files" data-label-plain="Trash 1 File">Trash 1 File</', $html);
        self::assertMatchesRegularExpression('/<button type="submit" class="btn btn--danger" data-trash-mode-for="folders" data-label-plain="Trash 1 Folder \(2 Files\)" hidden disabled>Trash 1 Folder \(2 Files\)</', $html);
        self::assertStringNotContainsString('Trash Selected', $html);
        self::assertStringNotContainsString('Trash All', $html);
        self::assertMatchesRegularExpression('/data-trash-titles-submit[^>]*disabled\s*hidden>/', $html);
    }

    /** Folders takes every file of its folders, marks the ones the filters hide, and says their kinds. */
    public function testFoldersMarksTheFilesTheFiltersHideAndSaysWhatKindTheyAre(): void
    {
        $html = $this->render('folders', hidden: 1);
        $folders = $this->fieldset($html, 'folders');

        self::assertStringContainsString('Move 2 files in Show to the trash?', $folders);
        self::assertStringContainsString('The folder also holds 1 file the filters hide, a video.', $folders);
        self::assertStringContainsString('<summary class="ctx-dialog-affected-summary">1 Folder</summary>', $folders);
        self::assertMatchesRegularExpression('~<div class="ctx-dialog-affected-item"><bdi>E1\.mkv</bdi></div>~', $folders);
        self::assertMatchesRegularExpression('~ctx-dialog-affected-item--hidden">\s*<span class="ctx-dialog-affected-item-name"><bdi>E2\.mkv</bdi></span>\s*<span class="ctx-dialog-affected-item-mark">Hidden by filters</span>~', $folders);
        self::assertStringContainsString('name="folders_hash" value="' . str_repeat('a', 64) . '"', $folders);
        self::assertMatchesRegularExpression('/<button type="submit" class="btn btn--danger" data-trash-mode-for="folders" data-label-plain="Trash 1 Folder \(2 Files\)">Trash 1 Folder \(2 Files\)</', $html);
    }

    /** A folder whose files resolve to nothing says there is nothing to do and draws no button that acts. */
    public function testASelectionWithNothingToTrashSaysSoAndDrawsNoButtonThatActs(): void
    {
        foreach (['files', 'folders', 'titles'] as $mode) {
            $html = $this->render($mode, empty: true);

            self::assertStringNotContainsString('Move 0 files', $html, $mode);
            self::assertStringNotContainsString('to the trash?', $html, $mode);
            self::assertDoesNotMatchRegularExpression('/<button[^>]*type="submit"/', $html, $mode);
            self::assertStringContainsString('<p class="empty-state__title">There is nothing to delete.</p>', $html, $mode);
            self::assertStringContainsString('<p class="empty-state__hint">No file in this folder is in the library.</p>', $html, $mode);
            self::assertStringContainsString('<p class="empty-state__hint">No file in this selection belongs to a title.</p>', $html, $mode);
            self::assertStringNotContainsString('modal-footer', $html, $mode);
            self::assertStringContainsString('data-action="ctx.dismiss"', $html, $mode);
            self::assertStringNotContainsString('s_hash"', $html, $mode);
            self::assertStringNotContainsString('data-path-operation-mode', $html, $mode);
        }
    }

    /** A mode that cannot run says why and draws no button, while a mode that can keeps its own. */
    public function testOnlyTheModesThatCanRunDrawAButton(): void
    {
        $html = $this->render('files', foldersReason: 'A selected item sits above a title folder, so a folder would hold other titles.');

        self::assertMatchesRegularExpression('/<button type="submit"[^>]*data-trash-mode-for="files"[^>]*>Trash 2 Files</', $html);
        self::assertDoesNotMatchRegularExpression('/<button type="submit"[^>]*data-trash-mode-for="folders"/', $html);
        self::assertStringContainsString('<p class="empty-state__hint">A selected item sits above a title folder, so a folder would hold other titles.</p>', $html);
        self::assertMatchesRegularExpression('/data-action="ctx.dismiss">Cancel</', $html);
    }

    public function testThePostCarriesTheSelectionAndTheFilters(): void
    {
        $html = $this->render('files');

        self::assertStringContainsString('hx-post="/partials/ctx-dialog/trash?filter=active"', $html);
        self::assertStringContainsString('<input type="hidden" name="files[]" value="1">', $html);
        self::assertStringContainsString('<input type="hidden" name="titles[]" value="7">', $html);
        self::assertStringContainsString('<input type="hidden" name="operation_mode" value="files">', $html);
    }

    public function testADialogAboutOneTitleDrawsItsArtHeader(): void
    {
        $html = $this->render('titles', art: $this->art(2007));

        self::assertStringContainsString('<div class="modal-header modal-art">', $html);
        self::assertStringContainsString('<p class="modal-art__name"><bdi>Show</bdi></p>', $html);
        self::assertStringContainsString('data-action="ctx.dismiss"', $html);
    }

    /** Two of a title's three files are selected, so Files counts two and Titles counts three. */
    public function testTheArtHeaderCountsWhatTheModeCovers(): void
    {
        $meta = function (string $mode, int $year): string {
            preg_match('~<p class="modal-art__meta[^"]*">(.*?)</p>~s', $this->render($mode, art: $this->art($year)), $match);

            // Each part of the line is a span of its own, so a space stands in for the gap between them.
            return trim((string) preg_replace('~\s+~', ' ', strip_tags(str_replace('</span>', ' </span>', preg_replace('~<span[^>]* hidden>.*?</span>~', '', $match[1] ?? '') ?? ''))));
        };

        self::assertSame(['2007 2 files', '2007 2 files', '2007 3 files', '3 files'], [$meta('files', 2007), $meta('folders', 2007), $meta('titles', 2007), $meta('titles', 0)]);
    }

    private function art(int $year): ?ModalArt
    {
        return ModalArt::fromArtwork(['fanart' => '/media/7/artwork?type=fanart', 'poster' => '/media/7/artwork?type=poster', 'release_year' => $year], 'Show', []);
    }

    public function testADialogWithNoArtKeepsThePlainHeader(): void
    {
        $html = $this->render('titles');

        self::assertStringNotContainsString('modal-art', $html);
        self::assertStringContainsString('<div class="modal-header">', $html);
    }

    /** A refusal stands above the files, so a short window shows it without scrolling. */
    public function testARefusalStandsAboveTheSelection(): void
    {
        $html = $this->render('titles', error: 'The titles changed.');

        self::assertLessThan(strpos($html, 'name="files[]"'), strpos($html, 'The titles changed.'));
        self::assertSame(1, substr_count($html, 'The titles changed.'));
    }

    public function testATitleNameIsEscaped(): void
    {
        $html = $this->render('titles', name: '<b>Show</b>');

        self::assertStringNotContainsString('<b>Show</b>', $html);
        self::assertStringContainsString('&lt;b&gt;Show&lt;/b&gt;', $html);
    }

    /**
     * @param array<string, bool> $choices
     * @param array{enabled: bool, label: string, reason: string}|null $removal
     * @param list<array<string, mixed>>|null $titles The Titles mode's rows, else one title named `$name`.
     */
    private function render(string $mode, array $choices = [], ?array $removal = null, int $hidden = 0, string $name = 'Show', ?ModalArt $art = null, string $error = '', bool $empty = false, string $foldersReason = '', ?array $titles = null, int $titlesMore = 0, int $listLimit = SelectionFileListing::LIMIT): string
    {
        $answer = ['enabled' => true, 'label' => 'Unmonitor in Sonarr', 'reason' => ''];
        $ask = ['enabled' => true, 'label' => 'Ask Connections to Rescan', 'reason' => '', 'names' => ['Sonarr']];
        $resolution = [
            'all' => ['count' => 2, 'hash' => str_repeat('a', 64), 'ids' => [1, 2]],
            'shown' => ['count' => 2 - $hidden, 'hash' => str_repeat('b', 64)],
            'hidden' => ['count' => $hidden, 'paths' => $hidden > 0 ? ['/media/Show/E2.mkv'] : []],
            'untracked' => ['checked' => true, 'count' => 0, 'complete' => true],
            'paths' => ['/media/Show/E1.mkv', '/media/Show/E2.mkv'],
            'entries' => [['path' => '/media/Show/E1.mkv', 'hidden' => false], ['path' => '/media/Show/E2.mkv', 'hidden' => $hidden > 0]],
        ];
        if ($empty) {
            $resolution = [
                'all' => ['count' => 0, 'hash' => str_repeat('a', 64), 'ids' => []],
                'shown' => ['count' => 0, 'hash' => str_repeat('b', 64)],
                'hidden' => ['count' => 0, 'paths' => []],
                'untracked' => ['checked' => true, 'count' => 2, 'complete' => true],
                'paths' => [],
                'entries' => [],
            ];
        }
        $description = [
            'mode' => $mode,
            'files' => [
                'resolution' => $resolution,
                'listing' => SelectionFileListing::of(array_values(array_filter($resolution['entries'], static fn(array $entry): bool => !$entry['hidden'])), $listLimit),
                'reason' => $empty ? 'No file in this selection is in the library.' : '',
                'ask' => $ask,
                'unmonitor' => $answer,
            ],
            'folders' => [
                'folders' => ['/media/Show'],
                'resolution' => $foldersReason === '' ? $resolution : null,
                'listing' => SelectionFileListing::of($resolution['entries'], $listLimit),
                'hiddenNote' => SelectionFileListing::hiddenSentence(1, SelectionFileListing::kindCounts($resolution['hidden']['paths'])),
                'reason' => $empty ? 'No file in this folder is in the library.' : $foldersReason,
                'ask' => $ask,
                'unmonitor' => $answer,
            ],
            'titles' => [
                'titles' => $empty ? [] : ($titles ?? [['id' => 7, 'name' => $name, 'path' => '/media/Show', 'fileCount' => 3, 'selectedCount' => 1, 'groups' => SelectionFileListing::of($resolution['entries'])['groups']]]),
                'fileIds' => $empty ? [] : [1, 2, 3],
                'more' => $titlesMore,
                'hash' => str_repeat('c', 64),
                'outside' => 0,
                'reason' => $empty ? 'No file in this selection belongs to a title.' : '',
                'removal' => $removal ?? ['enabled' => true, 'label' => 'Remove from Sonarr', 'reason' => ''],
                'ask' => ['enabled' => false, 'label' => 'Ask Connections to Rescan', 'reason' => 'No media server.', 'names' => [], 'summary' => ''],
            ],
        ];
        $option = static fn(string $value, string $label): array => [
            'value' => $value, 'label' => $label, 'enabled' => true, 'reason' => '', 'help' => '', 'sourceLabel' => $label,
        ];

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/ctx-dialog-trash.php', [
            'selection' => ['files' => [1], 'folders' => [], 'titles' => [7]],
            'description' => $description,
            'operationModeData' => ['mode' => $mode, 'options' => [$option('files', 'Files'), $option('folders', 'Folders'), $option('titles', 'Titles')]],
            'filterQuery' => 'filter=active',
            'choices' => $choices,
            'errorMessage' => $error,
            'csrfToken' => 'token',
            'art' => $art,
        ]);
    }

    /** The markup of one mode's fieldset. */
    private function fieldset(string $html, string $mode): string
    {
        if (preg_match('~<fieldset[^>]*data-trash-mode="' . $mode . '"[^>]*>(.*?)</fieldset>~s', $html, $match) !== 1) {
            self::fail('The dialog draws no ' . $mode . ' fieldset.');
        }

        return $match[1];
    }

    /** @return array{tag: string, label: string, disabled: bool} */
    private function titlesButton(string $html): array
    {
        if (preg_match('/(<button[^>]*data-trash-titles-submit[^>]*>)([^<]*)</s', $html, $match) !== 1) {
            self::fail('The dialog draws no Titles button.');
        }

        return [
            'tag' => $match[1],
            'label' => trim($match[2]),
            'disabled' => preg_match('/\sdisabled[\s>]/', $match[1]) === 1,
        ];
    }
}
