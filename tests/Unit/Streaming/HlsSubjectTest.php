<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\HlsSessionManager;
use App\Streaming\HlsSubject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The keys that name the sessions of a library file, a staged output, and a trash copy.
 *
 * The sweeper and Stop All touch only a folder whose name is a session's, so a key the name
 * test refused would leave a staged output's conversion behind for good.
 */
final class HlsSubjectTest extends TestCase
{
    public function testEachKindHasItsOwnKey(): void
    {
        $path = __FILE__;
        $length = static fn(): float => 12.5;

        self::assertSame('42', HlsSubject::mediaFile(42, $path, $length)->key);
        self::assertSame('st7o2', HlsSubject::stagedOutput(7, 2, $path, $length)->key);
        self::assertSame('tc9', HlsSubject::trashCopy(9, $path, $length)->key);
        self::assertSame($path, HlsSubject::trashCopy(9, $path, $length)->path);
    }

    /** @return iterable<string, array{string}> */
    public static function sessionNamesOfEveryKind(): iterable
    {
        yield 'a library file' => ['42_0_abc_snone_bfull'];
        yield 'a staged output' => ['st7o2_1_abc_snone_bfull'];
        yield 'a staged output with a burn-in and a conversion' => ['st7o2_0_abc_s3_bpreview_vh264_720'];
        yield 'a trash copy' => ['tc9_0_abc_snone_bfull'];
    }

    #[DataProvider('sessionNamesOfEveryKind')]
    public function testEveryKindOfKeyNamesASession(string $name): void
    {
        self::assertTrue(HlsSessionManager::isSessionName($name));
    }

    /** @return iterable<string, array{string}> */
    public static function namesThatAreNoSession(): iterable
    {
        yield 'a staged row without its index' => ['st7_0_abc_snone_bfull'];
        yield 'an unknown kind' => ['xx7_0_abc_snone_bfull'];
        yield 'a trash copy without its id' => ['tc_0_abc_snone_bfull'];
        yield 'a folder a person made' => ['Movies'];
    }

    #[DataProvider('namesThatAreNoSession')]
    public function testANameOfNoKindIsNoSession(string $name): void
    {
        self::assertFalse(HlsSessionManager::isSessionName($name));
    }

    public function testALengthThatIsNotPositiveIsUnknown(): void
    {
        self::assertNull(HlsSubject::trashCopy(1, __FILE__, static fn(): float => 0.0)->duration());
        self::assertNull(HlsSubject::trashCopy(1, __FILE__, static fn(): ?float => null)->duration());
        self::assertSame(3.5, HlsSubject::trashCopy(1, __FILE__, static fn(): float => 3.5)->duration());
    }
}
