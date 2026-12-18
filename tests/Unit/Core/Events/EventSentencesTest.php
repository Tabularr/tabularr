<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Events;

use App\Core\Events\EventBuffer;
use App\Core\Events\EventSentences;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An Events row reads as whole sentences, because the page shows a message's lines and its causes
 * on one line, where a line without its period ran into the next.
 */
final class EventSentencesTest extends TestCase
{
    /**
     * On develop 1ead49217a, Add Release Group Tags run while Lab Radarr was down wrote the row
     * "...the release group of this file Lab Radarr gave no answer.", because the summary line of
     * a file's failure has no period and the Events page shows the line after it on the same line.
     */
    public function testALineWithoutItsPeriodEndsBeforeTheNextLine(): void
    {
        self::assertSame(
            "The media manager did not answer when Tabularr asked for the release group of this file.\nLab Radarr gave no answer.",
            EventSentences::of("The media manager did not answer when Tabularr asked for the release group of this file\nLab Radarr gave no answer."),
        );
    }

    /** A cause that {@see ResultHandler} folds into the line follows as its own sentence, without the joining text a log keeps. */
    public function testACauseFollowsAsItsOwnSentence(): void
    {
        self::assertSame(
            'The custom format scores of this title could not be read. Lab Radarr has been unavailable since 2026-12-10 20:03:36.',
            EventSentences::of('The custom format scores of this title could not be read | cause: Lab Radarr has been unavailable since 2026-12-10 20:03:36.'),
        );
    }

    /** A one-line message with no cause is the log line's own words, as before. */
    public function testALineWithNothingJoinedToItStaysAsItIs(): void
    {
        self::assertSame('Database is locked', EventSentences::of('Database is locked'));
        self::assertSame('Hub refused the publish.', EventSentences::of('Hub refused the publish.'));
    }

    /** A line that already ends a sentence keeps its own mark, before a closing quote or bracket too. */
    public function testALineThatEndsASentenceKeepsItsMark(): void
    {
        self::assertSame(
            "Is Sonarr running?\nIt read \"a.mkv.\"\nThe answer (HTTP 503.)\nGone!",
            EventSentences::of("Is Sonarr running?\nIt read \"a.mkv.\"\nThe answer (HTTP 503.)\nGone!"),
        );
    }

    /** A line that ends with a colon leads into the next, and a colon that ends the message becomes its period. */
    public function testAColonLeadsIntoTheNextLine(): void
    {
        self::assertSame("These files failed:\na.mkv.\nb.mkv.", EventSentences::of("These files failed:\na.mkv\nb.mkv"));
        self::assertSame('The request failed. The answer was.', EventSentences::of('The request failed | cause: The answer was:'));
    }

    /** A file name a line break split stays one name, because the break falls inside its quotes. */
    public function testALineBreakInsideAQuotedNameAddsNoPeriod(): void
    {
        self::assertSame("Could not read \"Line\nBreak.mkv\".", EventSentences::of("Could not read \"Line\nBreak.mkv\""));
    }

    /**
     * On develop 528e928e9, a lock run with Lab Jellyfin stopped wrote the Warning row "Lab Jellyfin
     * did not answer. Lab Jellyfin did not answer at 192.168.1.142:8096; nothing is accepting
     * connections there. GET http://192.168.1.142:8096/System/Info/Public: Failed to connect to
     * 192.168.1.142:8096 after 0 ms: Could not connect to server.", which says one fact twice and
     * shows the request and the transfer library's words. The row says the fact once, with its
     * address and its reason, and the log file keeps the request.
     */
    public function testARowSaysTheConnectionFactOnceAndLeavesTheRequestToTheLog(): void
    {
        $sentence = 'Lab Jellyfin did not answer at 192.168.1.142:8096; nothing is accepting connections there.';
        $request = 'GET http://192.168.1.142:8096/System/Info/Public: Failed to connect to 192.168.1.142:8096 after 0 ms: Could not connect to server';

        self::assertSame($sentence, EventSentences::of('Lab Jellyfin did not answer. | cause: ' . $sentence . ' | cause: ' . $request));
        self::assertSame($sentence, EventSentences::of('Lab Jellyfin did not answer. | cause: ' . $sentence . ' ' . $request));
        self::assertSame(
            'Breaking Bad (2008) could not be finished. ' . $sentence,
            EventSentences::of('Breaking Bad (2008) could not be finished | cause: Lab Jellyfin did not answer. | cause: ' . $sentence . ' | cause: ' . $request),
        );
    }

    /** A request line logged alone, as a client that returns no Result writes it, loses its request too, and a bare request stays whole. */
    public function testALoneRequestLineKeepsOnlyItsSentence(): void
    {
        self::assertSame(
            'Lab Bazarr did not answer at 10.0.0.5:6767; nothing is accepting connections there.',
            EventSentences::of('Lab Bazarr did not answer at 10.0.0.5:6767; nothing is accepting connections there. GET http://10.0.0.5:6767/api/system/status: Failed to connect'),
        );
        self::assertSame('GET http://10.0.0.5/a: HTTP 500', EventSentences::of('GET http://10.0.0.5/a: HTTP 500'));
    }

    /** Every brief connection sentence gives way to the sentence after it that says the same with the address. */
    public function testEveryBriefConnectionSentenceGivesWayToItsLongerOne(): void
    {
        $pairs = [
            'Lab Plex refused the token.' => 'Lab Plex at 10.0.0.5:32400 refused the token.',
            'Lab Jellyfin answered with an error of its own.' => 'Lab Jellyfin at 10.0.0.5:8096 answered with an error of its own.',
            'Lab Emby sent an answer Tabularr could not read.' => 'Lab Emby at 10.0.0.5:8096 sent an answer Tabularr could not read.',
            'Lab Sonarr did not answer in time.' => 'Lab Sonarr did not answer at 10.0.0.5:8989 in time; it accepted the connection and sent nothing back.',
        ];
        foreach ($pairs as $brief => $long) {
            self::assertSame($long, EventSentences::of($brief . ' | cause: ' . $long . ' | cause: POST http://10.0.0.5/api: HTTP 500 Internal error'));
        }
    }

    /** A cause that says more than its line without repeating it stays, and so does a line that is not a request. */
    public function testACauseThatSaysSomethingElseStays(): void
    {
        self::assertSame(
            'The file could not be moved. The disk is full.',
            EventSentences::of('The file could not be moved | cause: The disk is full.'),
        );
        self::assertSame(
            'Lab Sonarr did not answer. curl error 7: Failed to connect to 192.168.1.20 port 7878.',
            EventSentences::of('Lab Sonarr did not answer. | cause: curl error 7: Failed to connect to 192.168.1.20 port 7878'),
        );
    }

    /** Empty lines and empty causes add nothing. */
    public function testEmptyPartsAddNothing(): void
    {
        self::assertSame("Copy failed.\nDisk full.", EventSentences::of("Copy failed\n\n  \nDisk full | cause:  "));
    }

    /**
     * The shapes a failure's message and its causes take: a summary line without its period, a
     * sentence, a question, several lines, and a line that ends in a quoted name.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function failureShapes(): iterable
    {
        $heads = [
            'summary' => 'The media manager did not answer when Tabularr asked for the release group of this file',
            'sentence' => 'The tags of this title could not be read.',
            'two lines' => "The file could not be moved\nThe folder is read-only",
            'quoted name' => 'Could not read "Alpha (2020).mkv"',
        ];
        $causes = [
            'no cause' => [],
            'a sentence' => ['Lab Radarr has been unavailable since 2026-12-10 20:03:36.'],
            'a bare line' => ['curl error 7: Failed to connect to 192.168.1.20 port 7878'],
            'a question' => ['Is Lab Sonarr running?'],
            'a chain' => ["Lab Sonarr did not answer\nNothing is accepting connections at 192.168.1.20:8989", 'Connection refused'],
        ];
        foreach ($heads as $headName => $head) {
            foreach ($causes as $causeName => $chain) {
                yield $headName . ', ' . $causeName => [$head, $chain];
            }
        }
    }

    /**
     * Whatever the shape, the row a failure's log line writes holds every part of the failure in
     * order, each ending a sentence when another part follows it, and none of the text the log
     * file joins causes with.
     *
     * @param list<string> $chain the causes, outermost first
     */
    #[DataProvider('failureShapes')]
    public function testEveryFailureShapeReadsAsWholeSentences(string $head, array $chain): void
    {
        $result = Result::dependencyFailure($head, LogLevel::Warning);
        $inner = null;
        foreach (array_reverse($chain) as $cause) {
            $inner = $inner === null ? Result::dependencyFailure($cause) : Result::dependencyFailure($cause)->withCause($inner);
        }
        if ($inner !== null) {
            $result = $result->withCause($inner);
        }
        $buffer = new EventBuffer();
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('log')->willReturnCallback(static function (LogLevel $level, string $message) use ($buffer): void {
            $buffer->write(new LogRecord($level, $message, 't', 'worker', 7));
        });

        (new ResultHandler($logger))->log($result, __METHOD__);
        $row = $buffer->drain()[0]->message;

        self::assertStringNotContainsString('| cause:', $row);
        $parts = array_values(array_filter(array_map(trim(...), explode("\n", implode("\n", [$head, ...$chain]))), static fn(string $part): bool => $part !== ''));
        $offset = 0;
        foreach ($parts as $part) {
            $at = strpos($row, $part, $offset);
            self::assertNotFalse($at, sprintf('The row "%s" holds "%s" after the parts before it.', $row, $part));
            $offset = $at + strlen($part);
            $ended = preg_match('/[.!?]"?$/', $part) === 1 || preg_match('/^(?:[.!?"]|$)/', substr($row, $offset, 1)) === 1;
            self::assertTrue($ended, sprintf('"%s" ends a sentence in the row "%s".', $part, $row));
        }
        if (count($parts) > 1) {
            self::assertMatchesRegularExpression('/[.!?]"?$/', $row);
        }
    }

    /**
     * A refused Accept's row on the Events page neither sends its reader to the Events page nor
     * shows the transfer engine's words, which only its log line keeps. On lab guest 1487, 767 read
     * "The trash could not take a file that Accept moves there. The Events page says why." followed by
     * "archive-original: could not create the staging folder ... Read-only file system".
     *
     * @param list<string> $chain the causes, outermost first
     */
    #[DataProvider('refusedAccepts')]
    public function testARefusedAcceptsRowGivesTheFileSystemsReasonInPlainWords(string $head, array $chain, string $row, string $engineWords): void
    {
        $result = Result::fileSystemFailure($head);
        $inner = null;
        foreach (array_reverse($chain) as $cause) {
            $inner = $inner === null ? Result::fileSystemFailure($cause) : Result::fileSystemFailure($cause)->withCause($inner);
        }
        $result = $result->withCause($inner ?? Result::fileSystemFailure(''));
        $buffer = new EventBuffer();
        $logged = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('log')->willReturnCallback(static function (LogLevel $level, string $message) use ($buffer, &$logged): void {
            $logged[] = $message;
            $buffer->write(new LogRecord($level, $message, 't', 'worker', 7));
        });

        (new ResultHandler($logger))->log($result, __METHOD__);

        self::assertSame($row, $buffer->drain()[0]->message);
        self::assertStringContainsString($engineWords, $logged[0], 'The log line keeps the engine\'s own words.');
    }

    /** @return iterable<string, array{string, list<string>, string, string}> */
    public static function refusedAccepts(): iterable
    {
        yield 'the trash is read-only' => [
            'The trash could not take a file that Accept moves there. The Events page says why.',
            [
                'The output was not installed, and the original stays where it is. The trash cannot take Film (2020).mkv.',
                'archive-original: could not create the staging folder /srv/trash2/AcceptStagedOutput/Film (2020)/.tmp-tabularr. Could not create the folder /srv/trash2/AcceptStagedOutput/Film (2020)/.tmp-tabularr, because the system refused it: mkdir(): Read-only file system.',
            ],
            'The trash could not take a file that Accept moves there. The output was not installed, and the original stays where it is. The trash cannot take Film (2020).mkv. The drive that holds the folder /srv/trash2/AcceptStagedOutput/Film (2020) is read-only.',
            'archive-original: could not create the staging folder',
        ];
        yield 'the folder refuses the move' => [
            'A file could not be moved into place. The Events page says why.',
            ['The output was not installed, and the original stays where it is. install: rename failed on one filesystem: /lib/Film (2020)/.tmp/o.mkv to /lib/Film (2020)/Film (2020).mkv (rename(/lib/Film (2020)/.tmp/o.mkv,/lib/Film (2020)/Film (2020).mkv): Operation not permitted).'],
            'A file could not be moved into place. The output was not installed, and the original stays where it is. Tabularr is not allowed to move the file /lib/Film (2020)/.tmp/o.mkv to the folder /lib/Film (2020).',
            'install: rename failed on one filesystem',
        ];
        yield 'the trash folder was found read-only before the move' => [
            'The trash could not take a file that Accept moves there. The Events page says why.',
            ['The output was not installed, and the original stays where it is. Film (2020).en.srt: The trash folder cannot be written: /srv/trash2: Failed to open stream: Read-only file system. Nothing can be moved to the trash until that is fixed. Make the drive writable, or choose another trash folder on Settings → Trash.'],
            'The trash could not take a file that Accept moves there. The output was not installed, and the original stays where it is. Film (2020).en.srt: The trash folder /srv/trash2 is read-only. Nothing can be moved to the trash until that is fixed. Make the drive writable, or choose another trash folder on Settings → Trash.',
            'Failed to open stream: Read-only file system',
        ];
    }

    /**
     * A row never sends its reader to the Events page, where the reader already is, whether the
     * pointer is a sentence of its own or the end of one.
     */
    public function testARowDoesNotPointAtTheEventsPage(): void
    {
        self::assertSame(
            'Tabularr could not read the connection Lab Plex from its database. The database is busy.',
            EventSentences::of('Tabularr could not read the connection Lab Plex from its database, and the Events page says why. | cause: The database is busy.'),
        );
        self::assertSame('A file could not be moved into place.', EventSentences::of('A file could not be moved into place. The Events page says why.'));
    }
}
