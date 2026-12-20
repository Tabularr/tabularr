<?php

declare(strict_types=1);

namespace Tests\Unit\Library\ValueObjects;

use App\Core\Utils\NameMark;
use App\Library\ValueObjects\LostRootReason;
use PHPUnit\Framework\TestCase;

/** Each reason a scan kept a path's rows reads as one clause that starts with the path. */
final class LostRootReasonTest extends TestCase
{
    public function testEachReasonNamesWhyForOnePath(): void
    {
        self::assertSame('/m/nas stopped answering or emptied during the scan', LostRootReason::StoppedAnswering->clause(['/m/nas']));
        self::assertSame('/m/nas has nothing mounted on it, though /etc/fstab mounts a share there', LostRootReason::FstabUnmounted->clause(['/m/nas']));
        self::assertSame(
            '/m/nas has nothing mounted on it, though an earlier scan saw a share mounted there',
            LostRootReason::RecordedUnmounted->clause(['/m/nas']),
        );
        self::assertSame(
            '/m/nas has nothing mounted on it, since its systemd automount could not mount its share',
            LostRootReason::AutomountFailed->clause(['/m/nas']),
        );
        self::assertSame('/m/nas did not answer, so the scan left it unopened', LostRootReason::SilentShare->clause(['/m/nas']));
    }

    public function testSeveralPathsReadInThePlural(): void
    {
        self::assertSame(
            '/m/a, /m/b have nothing mounted on them, though /etc/fstab mounts shares there',
            LostRootReason::FstabUnmounted->clause(['/m/a', '/m/b']),
        );
        self::assertSame(
            '/m/a, /m/b have nothing mounted on them, since their systemd automounts could not mount their shares',
            LostRootReason::AutomountFailed->clause(['/m/a', '/m/b']),
        );
    }

    public function testAMountUnitReasonNamesTheUnit(): void
    {
        self::assertSame('/m/nas has nothing mounted on it, though a systemd mount unit mounts a share there', LostRootReason::UnitUnmounted->clause(['/m/nas']));
        self::assertSame(
            '/m/a, /m/b have nothing mounted on them, though systemd mount units mount shares there',
            LostRootReason::UnitUnmounted->clause(['/m/a', '/m/b']),
        );
    }

    /**
     * The kept-files warning already says "because" before the clauses, so no clause says it
     * again. Measured on Debian 13 on 2026-11-11, the automount clause read "because" twice.
     */
    public function testNoClauseRepeatsTheWarningsBecause(): void
    {
        foreach (LostRootReason::cases() as $reason) {
            self::assertStringNotContainsString('because', $reason->clause(['/m/a']));
            self::assertStringNotContainsString('because', $reason->clause(['/m/a', '/m/b']));
        }
    }

    /** Only a recorded mount point gets advice on retiring it, because only the person knows a share is gone for good. */
    public function testRetireAdviceNamesOnlyRecordedMountPoints(): void
    {
        $reasons = [
            '/m/a' => LostRootReason::RecordedUnmounted,
            '/m/b' => LostRootReason::RecordedUnmounted,
            '/m/c' => LostRootReason::FstabUnmounted,
        ];

        self::assertSame(
            'If the share at /m/a is gone for good, delete that folder, and the next scan marks its files missing.',
            LostRootReason::retireAdvice(['/m/a', '/m/c'], $reasons, []),
        );
        self::assertSame(
            'If the shares at /m/a, /m/b are gone for good, delete those folders, and the next scan marks their files missing.',
            LostRootReason::retireAdvice(['/m/a', '/m/b', '/m/tv'], $reasons, ['/m/tv']),
        );
        self::assertSame('', LostRootReason::retireAdvice(['/m/c', '/m/tv'], $reasons, ['/m/tv']));
    }

    /**
     * A recorded point that is a library path itself is retired in the settings, because its
     * folder is the library folder. A point below a library path keeps "delete that folder".
     */
    public function testRetireAdviceForALibraryPathSaysToRemoveThePathAndNeverToDeleteIt(): void
    {
        $libraries = ['/m/a', '/m/b'];
        $settings = NameMark::fromStars("*Settings\u{00A0}→\u{00A0}Libraries*");
        $recorded = LostRootReason::RecordedUnmounted;

        self::assertSame(
            'If the share at /m/a is gone for good, remove that path from its library in ' . $settings
            . ' rather than delete the folder, because the folder is the library path itself.',
            LostRootReason::retireAdvice(['/m/a'], ['/m/a' => $recorded], $libraries),
        );
        self::assertSame(
            'If the shares at /m/a, /m/b are gone for good, remove those paths from their libraries in ' . $settings
            . ' rather than delete the folders, because each folder is a library path itself.',
            LostRootReason::retireAdvice(['/m/a', '/m/b'], ['/m/a' => $recorded, '/m/b' => $recorded], $libraries),
        );
        self::assertSame(
            'If the share at /m/a is gone for good, remove that path from its library in ' . $settings
            . ' rather than delete the folder, because the folder is the library path itself.'
            . ' If the share at /m/b/nas is gone for good, delete that folder, and the next scan marks its files missing.',
            LostRootReason::retireAdvice(['/m/a', '/m/b/nas'], ['/m/a' => $recorded, '/m/b/nas' => $recorded], $libraries),
        );
    }

    /** Paths group by reason, and a path with none stopped answering. */
    public function testDescribeGroupsThePathsByReason(): void
    {
        self::assertSame(
            '/m/tv stopped answering or emptied during the scan, and /m/nas has nothing mounted on it,'
            . ' though /etc/fstab mounts a share there',
            LostRootReason::describe(['/m/nas', '/m/tv'], ['/m/nas' => LostRootReason::FstabUnmounted]),
        );
    }
}
