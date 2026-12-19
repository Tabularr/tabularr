<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Files\WritePolicy;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Web\Presenters\LibraryAccessLink;
use PHPUnit\Framework\TestCase;

/**
 * Every Read Only refusal says so where the user meets it and links to the Library Access switch.
 *
 * Mirrors: src/Web/Presenters/LibraryAccessLink.php
 */
final class LibraryAccessLinkTest extends TestCase
{
    public function testTheLinkOpensTheSafetySectionWithTheSettingPickedOut(): void
    {
        self::assertSame('/settings/general?setting=library_read_only#safety', LibraryAccessLink::url());
        self::assertStringContainsString('href="/settings/general?setting=library_read_only#safety"', LibraryAccessLink::html());
        self::assertStringContainsString('Settings' . SettingsPath::FIRST_ARROW, LibraryAccessLink::html());
    }

    /** `app/library-access` builds the same link and button in the browser, so the two cannot drift. */
    public function testTheScriptNamesTheSameAddressAndButton(): void
    {
        $module = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/js/app/library-access.js');

        self::assertStringContainsString('export const LIBRARY_ACCESS_URL = "' . LibraryAccessLink::url() . '";', $module);
        self::assertStringContainsString('export const LIBRARY_ACCESS_ACTION_LABEL = "' . LibraryAccessLink::ACTION_LABEL . '";', $module);
        // The refusal says where to change the setting in the words of the banner above it, "Change it in Settings → General."
        self::assertSame(NameMark::fromStars("*Library Access* is read only. Change it in *Settings\u{00A0}→\u{00A0}General* to allow file changes."), WritePolicy::GLOBAL_READ_ONLY_MESSAGE);
        self::assertStringContainsString('export const GLOBAL_READ_ONLY_REASON = "Library Access is read only";', $module);
    }

    public function testTheNoticeSaysWhatIsOffAndEscapesIt(): void
    {
        $html = LibraryAccessLink::noticeHtml('<b>Retry</b> is off');

        self::assertStringStartsWith('<span class="option-name">Library Access</span> is read only, so &lt;b&gt;Retry&lt;/b&gt; is off. Change it in ', $html);
        self::assertStringEndsWith('</a></span>.', $html);
    }

    /** The normal state is not a warning, so the notice is the accent callout with the lock. */
    public function testTheCalloutIsTheAccentToneWithTheLock(): void
    {
        $html = LibraryAccessLink::callout('Restore is off', extra: 'hook');

        self::assertStringStartsWith('<div class="callout callout--sm hook">', $html);
        self::assertStringContainsString('fa-lock', $html);
        self::assertStringNotContainsString('callout--warning', $html);
        self::assertStringContainsString('#safety', $html);
    }
}
