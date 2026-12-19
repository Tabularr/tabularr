<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\NameMark;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * A control Read Only turned off says so where the user meets it and links to the switch.
 *
 * Each case renders a partial that disables something under Read Only, once with the install
 * read only and once read and write, and expects the notice and its link only in the first.
 * The schedule list, the task dashboard and the Edit Title dialog have their own tests.
 *
 * Mirrors: src/Web/Views/partials/history-file-table.php, src/Web/Views/partials/ctx-dialog-upload.php,
 * src/Web/Views/partials/settings/trash/section-trashed-files.php
 */
final class ReadOnlyRefusalsLinkToTheSwitchTest extends TestCase
{
    private const string LINK = 'href="/settings/general?setting=library_read_only#safety"';

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function refusals(): iterable
    {
        yield 'History restore' => ['partials/history-file-table.php', [
            'history_rows' => [['is_live' => false, 'filename' => 'a.mkv', 'show_restore' => true, 'can_restore' => false, 'tasks' => []]],
            'scope_path' => '/media/a.mkv',
        ], 'Restore is off.'];
        yield 'Trash' => ['partials/settings/trash/section-trashed-files.php', [
            'sectionHead' => static fn(string $id): string => '<header>' . $id . '</header>',
            'search' => '', 'state' => '', 'source' => '', 'task' => '', 'taskOptions' => [],
            'entries' => [], 'total' => 0,
        ], 'Restore and Empty Trash are off.'];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('refusals')]
    public function testTheNoticeShowsOnlyWhileTheInstallIsReadOnly(string $view, array $data, string $consequence): void
    {
        $readOnly = $this->render($view, $data, true);
        self::assertStringContainsString(NameMark::fromStars('*Library Access* is read only, so ') . $consequence, strip_tags($readOnly));
        self::assertStringContainsString(self::LINK, $readOnly);

        $writable = $this->render($view, $data, false);
        self::assertStringNotContainsString(NameMark::fromStars('*Library Access* is read only'), $writable);
        self::assertStringNotContainsString(self::LINK, $writable);
    }

    /** The upload dialog draws the refusal as the notice rather than as a red error line. */
    public function testTheUploadDialogLinksARefusalByLibraryAccess(): void
    {
        $html = $this->render('partials/ctx-dialog-upload.php', [
            'folderPath' => '/media/Shows',
            'refusal' => 'Library Access is read only. Change it in Settings → General to allow file changes.',
            'refusedByLibraryAccess' => true,
            'maxFiles' => 10,
        ], true);

        self::assertStringContainsString(NameMark::fromStars('*Library Access* is read only, so uploading files is off.'), strip_tags($html));
        self::assertStringContainsString(self::LINK, $html);
        self::assertStringNotContainsString('allow file changes', $html);

        $other = $this->render('partials/ctx-dialog-upload.php', [
            'folderPath' => '/media/Shows',
            'refusal' => 'The app cannot write to /media/Shows.',
            'refusedByLibraryAccess' => false,
            'maxFiles' => 10,
        ], false);
        self::assertStringContainsString('The app cannot write to /media/Shows.', $other);
        self::assertStringNotContainsString(self::LINK, $other);
    }

    /** @param array<string, mixed> $data */
    private function render(string $view, array $data, bool $readOnly): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('libraryReadOnly', $readOnly);

        return $renderer->render($view, $data);
    }
}
