<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Setup\FolderCheck;
use App\Web\Setup\FolderState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * One folder's line in Setup's Libraries step: its mark, then its file count or what is wrong. A
 * count that ran out of time before it reached a file, as on a network drive that is waking up,
 * says so with a warning rather than "More than 0 files" with a green check, because a green check
 * means every check ran.
 */
final class SetupFolderCheckViewTest extends TestCase
{
    /** @return iterable<string, array{FolderCheck, string, string}> */
    public static function lines(): iterable
    {
        yield 'counted' => [new FolderCheck(FolderState::Found, 79, true), 'is-ok', '79 files'];
        yield 'stopped after some files' => [new FolderCheck(FolderState::Found, 930, false), 'is-ok', 'More than 930 files'];
        yield 'stopped before any file' => [new FolderCheck(FolderState::Found, 0, false), 'is-missing', 'Counting took too long'];
        yield 'missing' => [new FolderCheck(FolderState::Missing), 'is-missing', 'Not found on this computer'];
        yield 'silent' => [new FolderCheck(FolderState::Silent), 'is-missing', 'Not answering yet'];
    }

    #[DataProvider('lines')]
    public function testEachStateHasItsMarkAndWords(FolderCheck $check, string $mark, string $words): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/setup/folder-check.php', ['check' => $check]);

        self::assertStringContainsString('<span class="setup-path__icon ' . $mark . '">', $html);
        self::assertSame($words, trim(strip_tags($html)));
    }
}
