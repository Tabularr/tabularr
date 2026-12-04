<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\HeldLibraries;
use App\Web\Presenters\HeldLibrariesLink;
use PHPUnit\Framework\TestCase;

/** The refusal of a library change links where the held removal is settled, in PHP and in the browser alike. */
final class HeldLibrariesLinkTest extends TestCase
{
    public function testTheRefusalLinksTheHealthListAndOtherMessagesAreEscapedAlone(): void
    {
        $html = HeldLibrariesLink::html('<b> ' . HeldLibraries::REFUSAL);

        self::assertStringContainsString('href="/settings/status#health"', $html);
        self::assertStringContainsString('&lt;b&gt;', $html);
        self::assertStringNotContainsString('<a', HeldLibrariesLink::html('See ' . SettingsPath::Status->value . '.'));
    }

    public function testTheBrowsersTwinKnowsTheSentenceAndThePage(): void
    {
        $module = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/js/app/held-libraries.js');

        self::assertStringContainsString('export const HELD_LIBRARIES_REASON = "' . HeldLibraries::REASON . '";', $module);
        self::assertStringContainsString('const HELD_LIBRARIES_PAGE = settingsPath("Status");', $module);
        self::assertStringContainsString(SettingsPath::Status->value, HeldLibraries::REFUSAL);
    }
}
