<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Core\Lifecycle\InstallShape;
use App\Core\Lifecycle\ServiceFolderAdvice;
use PHPUnit\Framework\TestCase;

/**
 * The one sentence every refused-folder report on the Windows service adds.
 *
 * Most cases are about where it stays silent: a share, which Setup grants nothing on, and any
 * install that is not the service, whose account Setup does not choose.
 */
final class ServiceFolderAdviceTest extends TestCase
{
    private const string ONE = 'The Windows service runs under its own Windows account, and this folder does not let'
        . ' that account in. Run Setup again and choose Reinstall (repair), which gives the service\'s account access to every local folder the'
        . ' settings name.';

    public function testALocalFolderOnTheServiceNamesSetup(): void
    {
        foreach (['C:/Users/owner/Videos', 'd:\\Media', ' E:/Trash '] as $path) {
            self::assertTrue(ServiceFolderAdvice::applies($path, InstallShape::Service), $path);
            self::assertSame(self::ONE, ServiceFolderAdvice::forPath($path, InstallShape::Service), $path);
        }
    }

    /**
     * A folder that takes new files and refuses their delete does let the account in, so the
     * advice says what it refuses instead, in the singular and in the plural.
     */
    public function testAFolderThatRefusesDeletesIsSaidToRefuseDeletes(): void
    {
        $one = ServiceFolderAdvice::forPath('C:/Users/owner/Videos', InstallShape::Service, refusesDelete: true);
        $two = ServiceFolderAdvice::forPaths(['C:/One', 'D:/Two'], InstallShape::Service, refusesDelete: true);

        self::assertSame(
            'The Windows service runs under its own Windows account, and this folder does not let that account delete files.'
            . " Run Setup again and choose Reinstall (repair), which gives the service's account access to every local folder the settings name.",
            $one,
        );
        self::assertStringContainsString('and these folders do not let that account delete files.', $two);
        self::assertStringNotContainsString('let that account in', $one . $two);
    }

    public function testSeveralFoldersAreNamedInThePlural(): void
    {
        self::assertStringContainsString(
            'and these folders do not let that account in.',
            ServiceFolderAdvice::forPaths(['C:/One', 'D:/Two'], InstallShape::Service),
        );
    }

    /** A share is left to the caller's advice, and only the local folders count toward the plural. */
    public function testAShareGetsNoAdviceAndDoesNotCount(): void
    {
        foreach (['\\\\nas\\media', '//nas/media', '/mnt/media', 'C:', 'relative\\path', ''] as $path) {
            self::assertSame('', ServiceFolderAdvice::forPath($path, InstallShape::Service), $path);
        }
        self::assertSame(self::ONE, ServiceFolderAdvice::forPaths(['\\\\nas\\media', 'C:/One'], InstallShape::Service));
    }

    /**
     * The fix alone, for a Health message that keeps to what a person does, applies where the
     * whole sentence does and says which refusal it ends.
     */
    public function testTheRepairStepIsTheFixAloneWhereTheAdviceApplies(): void
    {
        self::assertSame(
            'Run Setup again and choose Reinstall (repair) to let the Windows service write there',
            ServiceFolderAdvice::repairStep(['\\\\nas\\media', 'C:/One'], InstallShape::Service),
        );
        self::assertSame(
            'Run Setup again and choose Reinstall (repair) to let the Windows service delete files there',
            ServiceFolderAdvice::repairStep(['C:/One'], InstallShape::Service, refusesDelete: true),
        );
        self::assertSame('', ServiceFolderAdvice::repairStep(['\\\\nas\\media', '/mnt/media'], InstallShape::Service));
        self::assertSame('', ServiceFolderAdvice::repairStep(['C:/One'], InstallShape::Desktop));
    }

    public function testNoInstallButTheServiceGetsTheAdvice(): void
    {
        foreach ([InstallShape::Desktop, null] as $shape) {
            self::assertFalse(ServiceFolderAdvice::applies('C:/Users/owner/Videos', $shape));
            self::assertSame('', ServiceFolderAdvice::forPaths(['C:/Users/owner/Videos'], $shape));
        }
    }
}
