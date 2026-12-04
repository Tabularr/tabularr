<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\TestCase;
use PresetSite\Accounts\Person;
use PresetSite\Accounts\Session;
use PresetSite\Catalog\Kind;
use PresetSite\Submissions\Draft;
use PresetSite\View\SubmitView;

/**
 * The Submit page draws a draft's preview in a frame as tall as the one its own page gives it once it
 * is public, so a tag set's rules show whole there too rather than behind a scroll inside a frame of
 * a fixed 340 pixels. PresetSiteTest holds the published page's frame of Starter Rules, whose table
 * of rules is 1,081 pixels, at 1,083.
 */
final class SubmitPreviewHeightTest extends TestCase
{
    private const string TEMPLATE = __DIR__ . '/../../../presets/templates/submit.php';

    /** How many files the previews' library holds, as PresetSiteTest's catalog says. */
    private const int FILES = 40;

    public function testATagSetsDraftFrameHoldsAllOfItsRules(): void
    {
        $page = self::render(self::view(Kind::TagSet, 1_081));

        self::assertSame(2, substr_count($page, 'height="1083"'), 'The dark and the light frame each hold the whole table of rules.');
        self::assertStringNotContainsString('height="340"', $page);
    }

    public function testAnyOtherDraftShowsTheFirstFilesAsItsPageDoes(): void
    {
        self::assertSame(36 * 16 + 2, self::view(Kind::Filter, 0)->previewHeight());
        self::assertSame(36 * 16 + 2, self::view(Kind::Style, 900)->previewHeight(), 'A style\'s marks have a frame of their own.');
    }

    private static function view(Kind $kind, int $marks): SubmitView
    {
        $draft   = new Draft($kind, 'Starter Rules', '{"name": "Starter Rules"}', 'Tabularr 0.1.0-beta', (string) json_encode(['matches' => 12, 'marks' => $marks]), '0.1.0-beta');
        $session = new Session('token', new Person(7, 'stranger', '2026-01-01', '2026-12-01', '2026-12-01'), 0, PHP_INT_MAX, false);

        return new SubmitView($session, $draft, ['Packs'], [], '', self::FILES, '', [], null, [], null, true);
    }

    private static function render(SubmitView $view): string
    {
        ob_start();
        try {
            (static function (SubmitView $view): void {
                require self::TEMPLATE;
            })($view);
        } finally {
            $page = (string) ob_get_clean();
        }

        return $page;
    }
}
