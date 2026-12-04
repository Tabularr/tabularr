<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Setup;

use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Setup\SetupReturn;
use App\Web\Setup\SetupStep;
use PHPUnit\Framework\TestCase;

/**
 * Where Exit Setup goes: the page of Tabularr that opened Setup, which every link inside Setup
 * carries, or the media page for anything else.
 */
final class SetupReturnTest extends TestCase
{
    public function testEveryPageOfTabularrIsAPlaceToReturnTo(): void
    {
        foreach (SettingsDestination::cases() as $page) {
            self::assertSame(AppLink::url($page), SetupReturn::accepted(AppLink::url($page)), $page->name);
        }
        foreach (AppDestination::cases() as $page) {
            $expected = $page === AppDestination::Setup ? '' : AppLink::url($page);
            self::assertSame($expected, SetupReturn::accepted(AppLink::url($page)), $page->name);
        }
    }

    public function testAnythingElseReturnsToTheMediaPage(): void
    {
        foreach (['', 'https://example.invalid/settings', '//example.invalid/settings', '/settings/../logout', '/settings/security?x=1',
            '/settings/security#a', 'javascript:alert(1)', '/settings/no-such-page', '\\\\example.invalid', ' /settings/security'] as $raw) {
            self::assertSame('', SetupReturn::accepted($raw), $raw);
            self::assertSame(SetupReturn::MEDIA_PAGE, SetupReturn::exitUrl(SetupReturn::accepted($raw)), $raw);
        }
        self::assertSame('/settings/security', SetupReturn::exitUrl('/settings/security'));
    }

    public function testEveryAddressInsideSetupCarriesThePlaceToReturnTo(): void
    {
        self::assertSame('/setup/libraries?from=%2Fsettings%2Fsecurity', SetupStep::Libraries->url(false, '/settings/security'));
        self::assertSame('/setup?run=first&from=%2Fsettings', SetupStep::Summary->url(true, '/settings'));
        self::assertSame('/setup/libraries', SetupStep::Libraries->url(false, ''));
    }
}
