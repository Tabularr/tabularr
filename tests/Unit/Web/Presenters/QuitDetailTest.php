<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\AppVersion;
use App\Core\Platform\HostPlatform;
use App\Web\Presenters\QuitDetail;
use PHPUnit\Framework\TestCase;

final class QuitDetailTest extends TestCase
{
    public function testOnlyWindowsIsSentToTheStartMenu(): void
    {
        $lead = 'Running tasks are interrupted. Open ' . AppVersion::NAME . ' again ';
        foreach (HostPlatform::cases() as $platform) {
            self::assertSame(
                $lead . ($platform === HostPlatform::Windows ? 'from the Start menu or the tray.' : 'to start it.'),
                QuitDetail::text($platform),
                $platform->name,
            );
        }
    }
}
