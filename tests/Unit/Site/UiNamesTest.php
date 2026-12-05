<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Connections\Registry\ConnectionRole;
use PHPUnit\Framework\TestCase;
use Site\Content\AppNames;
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
}
