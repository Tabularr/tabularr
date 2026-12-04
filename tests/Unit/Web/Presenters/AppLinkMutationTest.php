<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\SettingsPath;
use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use PHPUnit\Framework\TestCase;

/** Inline navigation references close their markup and expose their plain text path. */
final class AppLinkMutationTest extends TestCase
{
    /** Navigation links retain their complete wrapper and public breadcrumb text. */
    public function testReferencesCloseTheirAnchorAndWrapper(): void
    {
        self::assertStringEndsWith('</a></span>', AppLink::html(SettingsDestination::Status));
        self::assertStringEndsWith('</a></span>', AppLink::html(AppDestination::Tasks));
        self::assertSame(SettingsPath::Status->value, AppLink::text(SettingsDestination::Status));
        self::assertSame('Task Dashboard', AppLink::text(AppDestination::Tasks));
    }
}
