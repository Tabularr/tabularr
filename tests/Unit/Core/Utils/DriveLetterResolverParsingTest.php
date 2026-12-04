<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\DriveLetterResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The text parsing inside {@see DriveLetterResolver}. The half that turns `reg.exe`'s
 * fixed-width output into a mapping, and its hive listing into a set of SIDs.
 *
 * {@see DriveLetterResolverTest} drives the *decisions* (own hive first, other hives next,
 * non-user hives skipped, nothing off Windows) against byte-for-byte real output. What it
 * never varies is the output itself, so the parser only ever sees well-formed input from
 * one Windows build. And every line of it is the sort of code that fails on the input it
 * has not seen. Mutation testing found the whole of it open: the three-field cap could be
 * four, the `||` guards could be `&&`, both `trim()`s could be dropped and the SID list
 * could be truncated to one entry, with the suite green.
 *
 * This matters because "no answer" and "the wrong answer" lead to opposite advice. A
 * `RemotePath` that comes back with trailing whitespace is offered to the user as a
 * one-click path rewrite that cannot open; a hive list that stops after its first entry
 * means a service reading the interactive user's mappings finds none, and every mapped
 * drive is reported as unrewritable.
 */
final class DriveLetterResolverParsingTest extends TestCase
{
    /**
     * A registry that answers for the listed keys, recording what it was asked.
     *
     * @param array<string, string> $keys
     * @param list<string> $asked
     * @return \Closure(string): ?string
     */
    private function registry(array $keys, array &$asked = []): \Closure
    {
        return static function (string $key) use ($keys, &$asked): ?string {
            $asked[] = $key;

            return $keys[$key] ?? null;
        };
    }

    //  value(): one line of reg.exe output

    /**
     *  A value may contain the field separator. `reg.exe` writes
     * `<4 spaces><name><4 spaces><type><4 spaces><value>`, and a UNC path with a space in
     * the share name. `\\nas\Film Library`. Contains a run the splitter would treat as
     * a fourth field. The cap at three is what keeps the value whole; without it the
     * offered path is truncated at the space, and the "one-click fix" points at a share
     * that does not exist.
     */
    public function testAValueContainingTheFieldSeparatorIsTakenWhole(): void
    {
        $mapping = DriveLetterResolver::describe('Z:/Anime', $this->registry([
            'HKCU\\Network\\Z' => "\r\nHKEY_CURRENT_USER\\Network\\Z\r\n"
                . "    RemotePath    REG_SZ    \\\\nas\\Media    Library\r\n"
                . "    ProviderName    REG_SZ    Microsoft Windows Network\r\n",
        ]), true);

        self::assertNotNull($mapping);
        self::assertSame(
            '\\\\nas\\Media    Library',
            $mapping->remotePath,
            'everything past the third separator is the value, however many separators it holds',
        );
    }

    /**
     * The value is trimmed. `reg.exe` output is CRLF-terminated and this app runs its
     * children with pipes, so the carriage return is still on the line when it is split.
     * a `RemotePath` carrying a `\r` is concatenated into a suggested path that Windows
     * then refuses, and into a message with a stray line break in it.
     */
    public function testAValueIsTrimmedOfItsLineTerminator(): void
    {
        $mapping = DriveLetterResolver::describe('Z:/Anime', $this->registry([
            'HKCU\\Network\\Z' => "\r\nHKEY_CURRENT_USER\\Network\\Z\r\n"
                . "    RemotePath    REG_SZ    \\\\nas\\media\r\n"
                . "    ProviderName    REG_SZ    Microsoft Windows Network\r\n",
        ]), true);

        self::assertNotNull($mapping);
        self::assertSame('\\\\nas\\media', $mapping->remotePath);
        self::assertSame('Microsoft Windows Network', $mapping->provider);
        self::assertSame(
            rtrim($mapping->remotePath),
            $mapping->remotePath,
            'no trailing whitespace may survive into a path offered to the user',
        );
    }

    /**
     * Lines that are not values are skipped rather than misread. The key header, the blank
     * lines and `reg.exe`'s own `ERROR:` text all reach this parser. The last one when a
     * caller passes through non-null output for a key that was not found. And none of
     * them produces three fields.
     *
     * @param non-empty-string $output
     */
    #[DataProvider('unparsableOutputProvider')]
    public function testOutputWithNoValueLineResolvesToNothing(string $output): void
    {
        self::assertNull(DriveLetterResolver::describe('Z:/Anime', $this->registry([
            'HKCU\\Network\\Z' => $output,
        ]), true));
    }

    /** @return iterable<string, array{string}> */
    public static function unparsableOutputProvider(): iterable
    {
        yield 'the key header alone' => ["\r\nHKEY_CURRENT_USER\\Network\\Z\r\n"];
        yield "reg.exe's error text" => ["ERROR: The system was unable to find the specified registry key or value.\r\n"];
        yield 'a different value only' => ["\r\nHKEY_CURRENT_USER\\Network\\Z\r\n    UserName    REG_DWORD    0x0\r\n"];
        yield 'an empty RemotePath' => ["\r\nHKEY_CURRENT_USER\\Network\\Z\r\n    RemotePath    REG_SZ    \r\n"];
        yield 'nothing at all' => ["\r\n"];
    }

    /**
     * The name match is case-insensitive: `reg.exe`'s casing is not a contract, and a
     * comparison that is only right on the casing the development host happens to emit is the
     * dev-box-decides shape all over again.
     */
    public function testTheValueNameIsMatchedCaseInsensitively(): void
    {
        $mapping = DriveLetterResolver::describe('Z:/Anime', $this->registry([
            'HKCU\\Network\\Z' => "    remotepath    REG_SZ    \\\\nas\\media\r\n"
                . "    PROVIDERNAME    REG_SZ    Microsoft Windows Network\r\n",
        ]), true);

        self::assertNotNull($mapping);
        self::assertSame('\\\\nas\\media', $mapping->remotePath);
        self::assertSame('Microsoft Windows Network', $mapping->provider);
    }

    /**
     * A mapping with no `ProviderName` is still a mapping. The remote path is the part
     * the caller offers, and refusing the whole answer over a missing label would send an
     * operator to "there is nothing you can do" for a share they could open.
     */
    public function testAMappingWithoutAProviderNameIsStillAMapping(): void
    {
        $mapping = DriveLetterResolver::describe('Z:/Anime', $this->registry([
            'HKCU\\Network\\Z' => "    RemotePath    REG_SZ    \\\\nas\\media\r\n",
        ]), true);

        self::assertNotNull($mapping);
        self::assertSame('\\\\nas\\media', $mapping->remotePath);
        self::assertSame('', $mapping->provider);
    }

    //  loadedUserHives(): the SID listing

    /**
     *  Every loaded user hive is searched, not just the first. A box with more than
     * one person logged on. A server with an RDP session beside the console, which is the
     * deployment this class was written for. Lists several, and the mapping may be in any
     * of them. A list truncated to one entry means the service finds nothing and every
     * mapped drive is reported as unrewritable.
     */
    public function testEveryLoadedUserHiveIsSearchedInOrderUntilOneAnswers(): void
    {
        $asked = [];
        $mapping = DriveLetterResolver::describe('Z:/Anime', $this->registry([
            'HKU' => "\r\nHKEY_USERS\\.DEFAULT\r\n"
                . "HKEY_USERS\\S-1-5-19\r\n"
                . "HKEY_USERS\\S-1-5-21-111-500\r\n"
                . "HKEY_USERS\\S-1-5-21-111-500_Classes\r\n"
                . "HKEY_USERS\\S-1-5-21-222-1001\r\n"
                . "HKEY_USERS\\S-1-5-18\r\n",
            // Only the SECOND real user has the mapping.
            'HKU\\S-1-5-21-222-1001\\Network\\Z' => "    RemotePath    REG_SZ    \\\\nas\\media\r\n",
        ], $asked), true);

        self::assertNotNull($mapping, 'the walk must not stop at the first hive that says no');
        self::assertSame('\\\\nas\\media', $mapping->remotePath);
        self::assertSame(
            [
                'HKCU\\Network\\Z',
                'HKU',
                'HKU\\S-1-5-21-111-500\\Network\\Z',
                'HKU\\S-1-5-21-222-1001\\Network\\Z',
            ],
            $asked,
            'own hive, then the listing, then each real user hive in registry order',
        );
    }

    /**
     * A SID reaches the key it names, with no line noise carried into it.
     *
     *  This does not kill the `UnwrapTrim` mutant on `$line = trim($line)`, and
     * neither does anything else: `preg_split('/\R/')` has already consumed the CRLF by
     * the time the loop sees the line, so the `trim()` has nothing left to remove. The
     * same is true of `trim($fields[2])` in `value()`, whose line was trimmed before it
     * was split. Both are equivalent by construction. Defensive, correct, and not
     * killable. Recorded rather than chased.
     */
    public function testASidReachesTheKeyItNamesWithNoLineNoiseCarriedIntoIt(): void
    {
        $asked = [];
        DriveLetterResolver::describe('Z:/Anime', $this->registry([
            'HKU' => "HKEY_USERS\\S-1-5-21-111-500\r\n",
        ], $asked), true);

        self::assertSame(
            ['HKCU\\Network\\Z', 'HKU', 'HKU\\S-1-5-21-111-500\\Network\\Z'],
            $asked,
        );
    }

    /**
     *  A line that has a backslash but is not a `HKEY_USERS\` entry is skipped on the
     * prefix, not merely on the separator. The two halves of that guard catch different
     * lines, and a conjunction in place of the disjunction lets anything with a backslash
     * through. `HKEY_LOCAL_MACHINE\SOFTWARE` becomes the "SID" `SOFTWARE`, and the class
     * spends a `reg.exe` spawn per bogus key on every unreachable-path diagnosis.
     */
    public function testALineWithABackslashButTheWrongRootIsNotTreatedAsAHive(): void
    {
        $asked = [];
        DriveLetterResolver::describe('Z:/Anime', $this->registry([
            'HKU' => "HKEY_LOCAL_MACHINE\\SOFTWARE\r\n"
                . "HKEY_CLASSES_ROOT\\.mkv\r\n"
                . "HKEY_USERS\\S-1-5-21-111-500\r\n",
        ], $asked), true);

        self::assertSame(
            ['HKCU\\Network\\Z', 'HKU', 'HKU\\S-1-5-21-111-500\\Network\\Z'],
            $asked,
            'only the HKEY_USERS lines name hives; the others cost nothing',
        );
    }

    /**
     * Lines that are not hive paths are skipped. The listing's leading blank line and any
     * banner text reach the same loop, and a line with no backslash at all must not
     * produce a key.
     *
     * @param non-empty-string $listing
     */
    #[DataProvider('unusableHiveListingProvider')]
    public function testAListingWithNoUsableHiveQueriesNoUserHive(string $listing): void
    {
        $asked = [];
        DriveLetterResolver::describe('Z:/Anime', $this->registry(['HKU' => $listing], $asked), true);

        self::assertSame(['HKCU\\Network\\Z', 'HKU'], $asked, 'nothing beyond the listing itself');
    }

    /** @return iterable<string, array{string}> */
    public static function unusableHiveListingProvider(): iterable
    {
        yield 'only non-user hives'  => [".DEFAULT\r\nHKEY_USERS\\.DEFAULT\r\nHKEY_USERS\\S-1-5-18\r\nHKEY_USERS\\S-1-5-19\r\nHKEY_USERS\\S-1-5-20\r\n"];
        yield 'only _Classes twins'  => ["HKEY_USERS\\S-1-5-21-111-500_Classes\r\n"];
        yield 'a line with no root'  => ["S-1-5-21-111-500\r\n"];
        yield 'a line with no slash' => ["HKEY_USERS\r\n"];
        yield 'blank lines'          => ["\r\n\r\n"];
    }

    /** An unreadable `HKU` is silence, and silence means "no mapping", not an error. */
    public function testAnUnreadableHiveListingResolvesToNothing(): void
    {
        $asked = [];
        self::assertNull(DriveLetterResolver::describe('Z:/Anime', $this->registry([], $asked), true));
        self::assertSame(['HKCU\\Network\\Z', 'HKU'], $asked);
    }

    //  letterOf(): the same anchor PathReachability uses

    /**
     *  The drive-letter pattern is anchored, and must stay in step with
     * {@see \App\Core\Utils\PathReachability::classify()}'s copy of it. One class
     * explaining a path the other refuses to resolve is how the sentence and the offered
     * fix come apart. Unanchored, a colon anywhere in a POSIX path names a drive.
     *
     * @param non-empty-string $path
     */
    #[DataProvider('midPathColonProvider')]
    public function testAColonInTheMiddleOfAPathIsNotADriveLetter(string $path): void
    {
        $asked = [];

        self::assertNull(DriveLetterResolver::describe($path, $this->registry([], $asked), true));
        self::assertSame([], $asked, 'and it costs no registry call either');
    }

    /** @return iterable<string, array{string}> */
    public static function midPathColonProvider(): iterable
    {
        yield 'a colon inside a directory name' => ['/srv/media/A:/Anime'];
        yield 'a relative path with a colon'    => ['media/Z:/Anime'];
        yield 'a colon at the end'              => ['/srv/media/Season 1/X:'];
    }
}
