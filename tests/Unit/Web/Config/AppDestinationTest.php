<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use PHPUnit\Framework\TestCase;

/** The app pages outside Settings carry the names and icons the top bar draws. */
final class AppDestinationTest extends TestCase
{
    public function testEachPageHasTheIconOfItsTopBarButton(): void
    {
        self::assertSame(Icon::Tasks, AppDestination::Tasks->icon());
        self::assertSame(Icon::StagedFiles, AppDestination::Staged->icon());
    }

    /** A controller marks its page with the id, which is how the top bar finds the page's help. */
    public function testEachPageIsTheOneItsControllerMarks(): void
    {
        $sources = '';
        foreach (['TasksController', 'StagedFilesPageController', 'ProviderMatchController', 'NewSubtitlesController', 'SetupController', 'HelpController'] as $controller) {
            $sources .= (string) file_get_contents(__DIR__ . '/../../../../src/Web/Controllers/' . $controller . '.php');
        }
        foreach (AppDestination::cases() as $destination) {
            self::assertMatchesRegularExpression("/'activeNav' +=> '" . $destination->pageId() . "'/", $sources, $destination->name);
        }
    }

    /**
     * An alert page is named once, here, and the bar and the Pages menu read it, so each one
     * needs a name for its count and the events that change it. The name is the page's name and
     * its count alone, so a screen reader hears the page once, such as "New Subtitles, 16
     * waiting", and never a sentence that names the page a second time.
     */
    public function testEachAlertPageNamesItsCountWithThePageOnceAndNamesItsEvents(): void
    {
        self::assertSame([AppDestination::Staged, AppDestination::ReviewMatches, AppDestination::NewSubtitles], AppDestination::alertPages());
        foreach (AppDestination::alertPages() as $page) {
            self::assertSame($page->label() . ', 1,284 waiting', $page->waitingName(1284), $page->name);
            self::assertSame($page->label() . ', 1 waiting', $page->waitingName(1), $page->name);
            self::assertSame($page->label() . ', none waiting', $page->waitingName(0), $page->name);
            self::assertSame(1, substr_count((string) $page->waitingName(16), $page->label()), $page->name . ' is named once.');
            self::assertMatchesRegularExpression('/^[a-z-]+ from:body delay:\d+ms(, [a-z-]+ from:body delay:\d+ms)*$/', $page->countEvents(), $page->name);
        }
        self::assertSame('New Subtitles, 16 waiting', AppDestination::NewSubtitles->waitingName(16));
        foreach (array_filter(AppDestination::cases(), static fn(AppDestination $page): bool => !in_array($page, AppDestination::alertPages(), true)) as $page) {
            self::assertNull($page->waitingName(3), $page->name);
            self::assertSame('', $page->countEvents(), $page->name);
        }
    }

    /** The bar's link keeps the short name it has always had, and the menu names the page in full. */
    public function testTheStagedLinkIsShortAndItsPageIsNamedInFull(): void
    {
        self::assertSame('Staged', AppDestination::Staged->shortLabel());
        self::assertSame('Staged Files', AppDestination::Staged->label());
    }

    public function testEachPageHasALabelAndAShortLabel(): void
    {
        foreach (AppDestination::cases() as $destination) {
            self::assertNotSame('', $destination->label(), $destination->name);
            self::assertNotSame('', $destination->shortLabel(), $destination->name);
        }
    }
}
