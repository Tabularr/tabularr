<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Models;

use App\Core\Models\MessageAudience;
use App\Core\Models\PathMessage;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;

/** A sentence that keeps its paths apart, so the answer that shows it spells each path itself. */
final class PathMessageTest extends TestCase
{
    public function testTheTextSpellsAPathWithTheSeparatorsItsRootCallsFor(): void
    {
        $message = PathMessage::of('The folder "{path}" of "{library}" is missing.', ['{path}' => 'S:/Media/Shows'], ['{library}' => 'Shows']);

        self::assertSame('The folder "S:\Media\Shows" of "Shows" is missing.', $message->text());
    }

    public function testAnAnswerSpellsEachPathItself(): void
    {
        $message = PathMessage::of('"{path}" holds "{other}".', ['{path}' => '/srv/a', '{other}' => '/srv/a/b']);

        self::assertSame('"Z:\a" holds "Z:\a\b".', $message->spelled(static fn(string $path): string => str_replace(['/srv', '/'], ['Z:', '\\'], $path)));
    }

    /** One pass replaces the placeholders, so a name that holds a placeholder's text stays as it is. */
    public function testAWordThatLooksLikeAPlaceholderStaysAsItIs(): void
    {
        $message = PathMessage::of('The library "{library}" holds "{path}".', ['{path}' => '/srv/a'], ['{library}' => 'My {path}']);

        self::assertSame('The library "My {path}" holds "/srv/a".', $message->text());
    }

    /**
     * A reader reads the carried sentence with its paths spelled by the answer, and the log, or
     * an answer that passes no speller, reads the Result's own message.
     */
    public function testAReaderMessageSpellsTheCarriedPaths(): void
    {
        $message = PathMessage::of('The path "{path}" is missing.', ['{path}' => '/srv/a']);
        $refused = Result::invalidArgumentFailure($message->text())->withPathMessage($message);
        $spell = static fn(string $path): string => str_replace('/srv', 'Z:', $path);

        self::assertSame('The path "Z:\\a" is missing.', ReaderMessage::of($refused, $spell));
        self::assertSame('The path "/srv/a" is missing.', ReaderMessage::of($refused));
        self::assertSame('The path "/srv/a" is missing.', $refused->getMessage());
    }

    /** A database failure with SQLite's own words keeps the shared sentence, whatever paths it carries. */
    public function testADatabaseFailureForNoReaderKeepsTheSharedSentence(): void
    {
        $message = PathMessage::of('The path "{path}" is missing.', ['{path}' => '/srv/a']);
        $raw = Result::databaseFailure('constraint failed')->withPathMessage($message);
        $forReader = Result::databaseFailure($message->text())->withPathMessage($message)->withFailureReason(MessageAudience::Reader);
        $spell = static fn(string $path): string => str_replace('/srv', 'Z:', $path);

        self::assertSame(ReaderMessage::DATABASE_ERROR, ReaderMessage::of($raw, $spell));
        self::assertSame('The path "Z:\\a" is missing.', ReaderMessage::of($forReader, $spell));
    }
}
