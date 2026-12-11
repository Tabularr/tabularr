<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Library\Libraries\LibrarySaveFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A library save the database refused, in the words a person reads, with the path spelled as
 * the Libraries page shows it.
 */
final class LibrarySaveFailureTest extends TestCase
{
    /**
     * config.json and the database spell a Windows path with forward slashes, and the
     * Libraries page shows it with backslashes, so the message does too.
     */
    #[DataProvider('refusals')]
    public function testItNamesAWindowsPathAsTheLibrariesPageShowsIt(string $refusal, string $expected): void
    {
        $named = LibrarySaveFailure::named(Result::databaseFailure($refusal), 'Foreign Shows', 'S:/Windows/Temp/t501/media/Foreign Shows');

        self::assertSame($expected, ReaderMessage::of($named));
        self::assertSame($refusal, $named->getCause()?->getMessage());
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusals(): iterable
    {
        yield 'a refused write' => [
            'refused for the test',
            'Tabularr could not save the path "S:\Windows\Temp\t501\media\Foreign Shows" of the library "Foreign Shows", because the database refused the change. Nothing was saved, and the log has the reason the database gave.',
        ];
        yield 'a path held twice' => [
            'UNIQUE constraint failed: library_paths.library_id, library_paths.path',
            'Tabularr could not save the library "Foreign Shows", because the database already holds its path "S:\Windows\Temp\t501\media\Foreign Shows" and cannot hold that path twice. Nothing was saved, and the log has the reason the database gave.',
        ];
    }

    /** The answer spells the path itself, so with Client Paths it reads as the person's own computer names it. */
    public function testTheAnswerSpellsThePathItself(): void
    {
        $named = LibrarySaveFailure::named(Result::databaseFailure('refused for the test'), 'Shows', '/srv/library/media/Shows');

        self::assertStringStartsWith(
            'Tabularr could not save the path "Z:\\Shows" of the library "Shows",',
            ReaderMessage::of($named, static fn(string $path): string => str_replace(['/srv/library/media', '/'], ['Z:', '\\'], $path)),
        );
    }

    public function testALinuxPathKeepsItsSlashes(): void
    {
        $named = LibrarySaveFailure::named(Result::databaseFailure('refused for the test'), 'Films', '/media/Films');

        self::assertStringContainsString('the path "/media/Films" of the library "Films"', ReaderMessage::of($named));
    }

    public function testASaveWithNoPathNamesTheLibrary(): void
    {
        $named = LibrarySaveFailure::named(Result::databaseFailure('refused for the test'), 'Films');

        self::assertSame('Tabularr could not save the library "Films", because the database refused the change. Nothing was saved, and the log has the reason the database gave.', ReaderMessage::of($named));
    }

    /** A busy database keeps the sentence that says what to do, and a failure that is not the database's keeps its own text. */
    public function testAFailureWithItsOwnSentenceKeepsIt(): void
    {
        $busy = Result::databaseFailure('database is locked');
        $refused = Result::invalidArgumentFailure('Choose a name.');

        self::assertSame(ReaderMessage::of($busy), ReaderMessage::of(LibrarySaveFailure::named($busy, 'Films', 'S:/Films')));
        self::assertSame($refused, LibrarySaveFailure::named($refused, 'Films', 'S:/Films'));
    }
}
