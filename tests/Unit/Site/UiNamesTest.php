<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Connections\Registry\ConnectionRole;
use PHPUnit\Framework\TestCase;
use Site\Content\AppNames;
use Site\Content\UiNameKind;
use Site\Content\UiNames;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The names a page may put in asterisks, read from the app's PHP and JavaScript. */
final class UiNamesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testALabelAfterAConditionalAttributeIsReadWithoutTheTagsTail(): void
    {
        $repository = $this->createTemporaryDirectory('ui-names');
        mkdir($repository . '/src');
        mkdir($repository . '/web/assets/js/app', 0o777, true);
        file_put_contents($repository . '/src/view.php', <<<'PHP'
            <button type="button" data-reset<?= $own ? '' : ' disabled' ?>>Use Main Order</button>
            <span>Field Order</span>
            PHP);

        $names = UiNames::fromRepository($repository, new AppNames([]));

        self::assertTrue($names->has('Use Main Order'));
        self::assertTrue($names->has('Field Order'));
        self::assertFalse($names->has('Main Order'));
    }

    /**
     * A text the app writes with a name between asterisks, which `NameMark::fromStars()` marks,
     * reads as the same words without them, so a page may quote the whole text as the app shows it.
     */
    public function testATextWithAStarredNameIsReadWithoutTheStars(): void
    {
        $repository = $this->createTemporaryDirectory('ui-names');
        mkdir($repository . '/src');
        mkdir($repository . '/web/assets/js/app', 0o777, true);
        file_put_contents($repository . '/src/Reason.php', <<<'PHP'
            <?php
            const NO_TRACK = 'No subtitle track matches the *Tracks* options';
            PHP);

        $names = UiNames::fromRepository($repository, new AppNames([]));

        self::assertTrue($names->has('No subtitle track matches the Tracks options'));
    }

    /**
     * A button that shows an icon alone is named by an attribute, and when PHP prints into the same
     * tag, the source reader sees the attribute only inside a cut tag and finds no name there. The
     * names file lists such a button and a menu item from the views, so a page may mark both.
     */
    public function testAButtonOrAMenuItemTheNamesFileListsMayBeMarked(): void
    {
        $repository = $this->createTemporaryDirectory('ui-names');
        mkdir($repository . '/src');
        mkdir($repository . '/web/assets/js/app', 0o777, true);
        file_put_contents($repository . '/src/view.php', <<<'PHP'
            <button type="button" class="btn btn--icon" data-tooltip="Open the task log for this file"
                    <?= $attributes ?>><i class="fa-solid fa-file-lines"></i></button>
            PHP);

        $bare  = UiNames::fromRepository($repository, new AppNames([]));
        $names = UiNames::fromRepository($repository, AppNames::fromJson((string) json_encode([
            AppNames::BUTTONS    => ['Open the task log for this file'],
            AppNames::MENU_ITEMS => ['Copy Folder Path'],
        ])));

        self::assertFalse($bare->has('Open the task log for this file'), 'The source reader alone cannot see this name.');
        self::assertTrue($names->has('Open the task log for this file'));
        self::assertTrue($names->has('Copy Folder Path'));
        self::assertFalse($names->has('Open the task log'));
    }

    /** A script's `…` is the ellipsis a menu item ends with, which a page leaves out. */
    public function testAScriptsUnicodeEscapeIsReadAsItsCharacter(): void
    {
        $repository = $this->createTemporaryDirectory('ui-names');
        mkdir($repository . '/src');
        mkdir($repository . '/web/assets/js/app', 0o777, true);
        file_put_contents($repository . '/web/assets/js/app/menu.js', <<<'JS'
            const item = ctxItem("bulk", `${iconHtml("bulk-rename")} Rename Selected Files…`);
            JS);

        self::assertTrue(UiNames::fromRepository($repository, new AppNames([]))->has('Rename Selected Files'));
    }

    /**
     * A name the app builds at run time from parts, such as the trigger wizard's Media managers
     * card, which `ConnectionRole::pluralLabel()` makes, so no whole string in the code holds it.
     * The names file carries each such name, so a page may mark it.
     */
    public function testANameTheAppBuildsAtRunTimeMayBeMarked(): void
    {
        $repository = dirname(__DIR__, 3);
        $names      = UiNames::fromRepository($repository, AppNames::fromFile($repository . '/site/' . AppNames::FILE));

        foreach (ConnectionRole::cases() as $role) {
            self::assertTrue($names->has($role->label()), $role->label());
            self::assertTrue($names->has($role->pluralLabel()), $role->pluralLabel());
        }
    }

    /**
     * The selection bar of the Tasks page has a button that reads "Select All" and the count of runs
     * it selects, which the view fills in. The names file keeps that button as `Select All {}` too, so a page marks
     * it by its fixed words or with any count, and it draws as a button. A slot between words needs
     * its value.
     */
    public function testAButtonTheAppFillsInIsKnownByItsFixedPart(): void
    {
        $repository = dirname(__DIR__, 3);
        $appNames   = AppNames::fromFile($repository . '/site/' . AppNames::FILE);
        $names      = UiNames::fromRepository($repository, $appNames);

        self::assertTrue($names->has('Select All 1,200'));
        self::assertSame(UiNameKind::Button, $appNames->uiNameKind('Select All'));
        self::assertSame(UiNameKind::Button, $appNames->uiNameKind('Select All 1,200'));
        self::assertTrue(UiNames::fills('Load {} Files', 'Load 1,200 Files'));
        self::assertFalse(UiNames::fills('Load {} Files', 'Load Files'), 'A slot between words needs its value.');
    }

    /**
     * The names file holds names, never a piece of the code that draws one: a PHP join with `.`, or
     * a script's join with `+` and the icon it joins in.
     */
    public function testTheNamesFileHoldsNoPieceOfCode(): void
    {
        $repository = dirname(__DIR__, 3);
        $names      = AppNames::fromFile($repository . '/site/' . AppNames::FILE)->toArray();
        $code       = [];
        foreach ([AppNames::BUTTONS, AppNames::MENU_ITEMS, AppNames::EITHER_BUTTONS] as $list) {
            foreach ($names[$list] ?? [] as $key => $entry) {
                $name = is_string($entry) ? $entry : (string) $key;
                if (preg_match('/\$|<\?|\?>|=>|->|::|\'\s*\.|\.\s*\'|[\'"`]\s*\+|\+\s*[\'"`]|\biconHtml\(/', $name) === 1) {
                    $code[] = $list . ': ' . $name;
                }
            }
        }

        self::assertSame([], $code);
    }
}
