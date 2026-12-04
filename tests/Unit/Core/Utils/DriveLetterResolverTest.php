<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\DriveLetterResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The registry is an argument to {@see DriveLetterResolver::describe()}, so every branch
 * is pinned here instead of being frozen to whatever the development host has mapped today. Two of
 * them cannot be reached from a PHPUnit process at all: a service whose own `HKCU` holds
 * no mappings and must read another user's hive, and a box where the letter belongs to a
 * virtual filesystem driver and appears in no hive whatsoever.
 *
 * The fixtures are real `reg.exe` output, captured on a Windows host on 2026-08-16. Four
 * spaces between fields, a provider name containing spaces, and the exact not-found text.
 */
final class DriveLetterResolverTest extends TestCase
{
    /** Real `reg.exe query HKCU\Network\T` output, byte for byte. */
    private const string MAPPED_T = "\r\nHKEY_CURRENT_USER\\Network\\T\r\n"
        . "    RemotePath    REG_SZ    \\\\192.168.1.4\\downloads\r\n"
        . "    UserName    REG_DWORD    0x0\r\n"
        . "    ProviderName    REG_SZ    Microsoft Windows Network\r\n"
        . "    ProviderType    REG_DWORD    0x20000\r\n";

    /** Real `reg.exe query HKU` output from the same box. */
    private const string HIVES = "\r\nHKEY_USERS\\.DEFAULT\r\n"
        . "HKEY_USERS\\S-1-5-19\r\n"
        . "HKEY_USERS\\S-1-5-20\r\n"
        . "HKEY_USERS\\S-1-5-21-403606293-3210151928-1787745363-500\r\n"
        . "HKEY_USERS\\S-1-5-21-403606293-3210151928-1787745363-500_Classes\r\n"
        . "HKEY_USERS\\S-1-5-18\r\n";

    private const string USER_SID = 'S-1-5-21-403606293-3210151928-1787745363-500';

    /**
     * A registry that answers for the listed keys and records every key it was asked
     * about. Absent keys answer null. Reg.exe's exit-1 "no such key", which is the
     * single most important input this class has.
     *
     * @param array<string, string> $keys
     * @param list<string> $asked Receives, in order, every key queried.
     * @return \Closure(string): ?string
     */
    private function registry(array $keys, array &$asked): \Closure
    {
        return static function (string $key) use ($keys, &$asked): ?string {
            $asked[] = $key;

            return $keys[$key] ?? null;
        };
    }

    public function testADriveMappedInTheAskingProcessesOwnHiveResolves(): void
    {
        $asked = [];
        $mapping = DriveLetterResolver::describe(
            'T:/Videos/Anime',
            $this->registry(['HKCU\\Network\\T' => self::MAPPED_T], $asked),
            true,
        );

        self::assertNotNull($mapping);
        self::assertSame('T:', $mapping->letter);
        self::assertSame('\\\\192.168.1.4\\downloads', $mapping->remotePath);
        self::assertSame('Microsoft Windows Network', $mapping->provider);
    }

    /** One call, and no hive enumeration, when the asking process can answer it itself. */
    public function testTheOwnHiveIsConsultedFirstAndAloneWhenItAnswers(): void
    {
        $asked = [];
        DriveLetterResolver::describe(
            'T:/Videos',
            $this->registry(['HKCU\\Network\\T' => self::MAPPED_T], $asked),
            true,
        );

        self::assertSame(['HKCU\\Network\\T'], $asked);
    }

    /**
     *  The service case, and the reason this class reads `HKU` at all: running as
     * LocalSystem, `HKCU` is SYSTEM's hive and holds none of the interactive user's
     * drives. The mapping is still readable in the hive of the user who made it.
     */
    public function testAMappingIsFoundInAnotherUsersHiveWhenTheOwnHiveHasNone(): void
    {
        $asked = [];
        $mapping = DriveLetterResolver::describe(
            'T:\\Videos\\Anime',
            $this->registry([
                'HKU' => self::HIVES,
                'HKU\\' . self::USER_SID . '\\Network\\T' => self::MAPPED_T,
            ], $asked),
            true,
        );

        self::assertNotNull($mapping);
        self::assertSame('\\\\192.168.1.4\\downloads', $mapping->remotePath);
    }

    /**
     * Hives that cannot hold a person's mapping are skipped by name rather than queried
     * and discarded. Otherwise every lookup on a service pays four extra spawns.
     */
    public function testNonUserHivesAreNeverQueried(): void
    {
        $asked = [];
        DriveLetterResolver::describe(
            'T:/Videos',
            $this->registry(['HKU' => self::HIVES], $asked),
            true,
        );

        self::assertSame([
            'HKCU\\Network\\T',
            'HKU',
            'HKU\\' . self::USER_SID . '\\Network\\T',
        ], $asked);
    }

    /**
     *  The RaiDrive/CBFS case. A drive letter published by a user-mode filesystem driver
     * is in no hive at all, so the answer is "nothing to rewrite this to", which is what
     * stops the caller offering a UNC path that would fail exactly as the letter did.
     */
    public function testALetterThatIsInNoHiveResolvesToNothing(): void
    {
        $asked = [];

        self::assertNull(DriveLetterResolver::describe(
            'Z:\\Videos\\Anime',
            $this->registry(['HKU' => self::HIVES], $asked),
            true,
        ));
    }

    /** A key that exists but carries no RemotePath is no answer, not a broken one. */
    public function testAKeyWithoutARemotePathResolvesToNothing(): void
    {
        $asked = [];
        $withoutRemotePath = "\r\nHKEY_CURRENT_USER\\Network\\T\r\n"
            . "    UserName    REG_DWORD    0x0\r\n";

        self::assertNull(DriveLetterResolver::describe(
            'T:/x',
            $this->registry(['HKCU\\Network\\T' => $withoutRemotePath], $asked),
            true,
        ));
    }

    /**
     * reg.exe pads with four spaces and the value may contain its own. `Microsoft
     * Windows Network` is three words. Splitting on any run of whitespace would truncate
     * it at the first space.
     */
    public function testAProviderNameContainingSpacesSurvivesParsing(): void
    {
        $asked = [];
        $mapping = DriveLetterResolver::describe(
            'T:/x',
            $this->registry(['HKCU\\Network\\T' => self::MAPPED_T], $asked),
            true,
        );

        self::assertNotNull($mapping);
        self::assertSame('Microsoft Windows Network', $mapping->provider);
    }

    /** The letter is uppercased for the key and for the answer, however it was typed. */
    public function testALowercaseLetterIsUppercasedForTheLookupAndTheResult(): void
    {
        $asked = [];
        $mapping = DriveLetterResolver::describe(
            't:/videos',
            $this->registry(['HKCU\\Network\\T' => self::MAPPED_T], $asked),
            true,
        );

        self::assertNotNull($mapping);
        self::assertSame('T:', $mapping->letter);
        self::assertSame(['HKCU\\Network\\T'], $asked);
    }

    /**
     * Both spellings mean something else on Linux, and the deployment really does hold
     * both platforms' configs. A settings bundle travels between them.
     */
    public function testNothingIsResolvedOffWindows(): void
    {
        $asked = [];

        self::assertNull(DriveLetterResolver::describe(
            'T:/Videos',
            $this->registry(['HKCU\\Network\\T' => self::MAPPED_T], $asked),
            false,
        ));
        self::assertSame([], $asked);
    }

    /** Nothing that is not a drive-letter path costs a registry call. */
    #[DataProvider('nonDriveLetterPaths')]
    public function testAPathWithoutADriveLetterIsNeverLookedUp(string $path): void
    {
        $asked = [];

        self::assertNull(DriveLetterResolver::describe($path, $this->registry([], $asked), true));
        self::assertSame([], $asked);
    }

    /** @return array<string, array{string}> */
    public static function nonDriveLetterPaths(): array
    {
        return [
            'unc share'     => ['//nas/media/Anime'],
            'posix path'    => ['/mnt/media/Anime'],
            'relative path' => ['Videos/Anime'],
            'empty'         => [''],
        ];
    }
}
