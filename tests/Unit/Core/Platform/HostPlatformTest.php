<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Platform;

use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HostPlatformTest extends TestCase
{
    /** @return iterable<string, array{string, HostPlatform}> */
    public static function families(): iterable
    {
        yield 'Windows' => ['Windows', HostPlatform::Windows];
        yield 'Linux' => ['Linux', HostPlatform::Linux];
        yield 'macOS reports Darwin' => ['Darwin', HostPlatform::MacOs];
        yield 'BSD' => ['BSD', HostPlatform::Other];
        yield 'Solaris' => ['Solaris', HostPlatform::Other];
        yield 'a family PHP does not recognize' => ['Unknown', HostPlatform::Other];
        yield 'a family spelled in another case' => ['linux', HostPlatform::Other];
    }

    #[DataProvider('families')]
    public function testEachFamilyMapsToItsPlatform(string $family, HostPlatform $platform): void
    {
        self::assertSame($platform, HostPlatform::fromFamily($family));
    }

    public function testTheCurrentPlatformIsTheRunningFamily(): void
    {
        self::assertSame(HostPlatform::fromFamily(PHP_OS_FAMILY), HostPlatform::current());
    }

    /** @return iterable<string, array{HostPlatform, bool}> */
    public static function windowsAnswers(): iterable
    {
        yield 'Windows' => [HostPlatform::Windows, true];
        yield 'Linux' => [HostPlatform::Linux, false];
        yield 'macOS' => [HostPlatform::MacOs, false];
        yield 'another family' => [HostPlatform::Other, false];
    }

    #[DataProvider('windowsAnswers')]
    public function testOnlyWindowsIsWindowsAndEveryOtherPlatformIsPosix(HostPlatform $platform, bool $windows): void
    {
        self::assertSame($windows, $platform->isWindows());
        self::assertSame(!$windows, $platform->isPosix());
    }

    public function testTheFamilyNameIsThePhpSpelling(): void
    {
        self::assertSame('Windows', HostPlatform::Windows->familyName());
        self::assertSame('Linux', HostPlatform::Linux->familyName());
        self::assertSame('Darwin', HostPlatform::MacOs->familyName());
    }

    /**
     * `Other` folds several families into one case, so only the running host can say which
     * it is. Every other host names it `Unknown`, the spelling PHP itself uses.
     */
    public function testAnotherFamilyIsNamedByTheHostThatRunsIt(): void
    {
        $expected = HostPlatform::current() === HostPlatform::Other ? PHP_OS_FAMILY : 'Unknown';

        self::assertSame($expected, HostPlatform::Other->familyName());
    }
}
