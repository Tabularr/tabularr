<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use PHPUnit\Framework\TestCase;

/**
 * The guard of the words of the Episode Matching card and of Set Episode Order, which METADATA_PROVIDERS.md
 * "The rules of an Episode Matching card" states as the law of the card. The panels under a card's
 * season table are about the order a person clicked and nothing else, and Set Episode Order changes
 * an order and does nothing else, so no file of the card's area or of the dialog calls a panel a
 * way out, ranks one as the best, names a panel's action after a way, or offers what fixes the files
 * a server shows wrong. Those names come from the card's first design, which listed ways out in the
 * order to try them, and a reader who meets one takes the panels for fixes. No line says that a
 * server's cell, a count, or a sentence of the warning opens Set Episode Order, because each opens
 * the dialog of what is wrong, and no line offers a Set for another order than the clicked one.
 *
 * It reads the presenters, the views, the controllers, the stylesheets, and the scripts of the card
 * and of the dialog, their tests, the topic doc, and the manual pages on episode orders.
 */
final class EpisodeMatchingCardWordsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /** The files of the card's area and of Set Episode Order, as globs from the repository's root. */
    private const array FILES = [
        'src/Web/Presenters/EpisodeOrder*.php',
        'src/Web/Presenters/EpisodeServerShows.php',
        'src/Web/Presenters/EpisodeCompare*.php',
        'src/Web/Presenters/OrderPreview.php',
        'src/Web/Presenters/ServerShows*.php',
        'src/Web/Controllers/EpisodeOrderController.php',
        'src/Web/Controllers/SetEpisodeOrderController.php',
        'src/Web/Controllers/PlexmatchController.php',
        'src/Web/Routing/PlexmatchRoutes.php',
        'src/Web/Routing/ProviderMatchRoutes.php',
        'src/Web/Config/Icon.php',
        'src/Web/Views/partials/review-matches-*.php',
        'src/Web/Views/partials/server-shows-wrong-modal.php',
        'src/Web/Views/partials/rename-in-sonarr-modal.php',
        'src/Web/Views/partials/set-episode-order/*.php',
        'web/assets/css/app/provider-match.css',
        'web/assets/css/app/set-episode-order.css',
        'web/assets/js/app/set-episode-order.js',
        'web/assets/js/app/review-matches-*.js',
        'tests/Unit/Web/Presenters/EpisodeOrder*Test.php',
        'tests/Unit/Web/Presenters/ServerShows*Test.php',
        'tests/Unit/Web/Presenters/OrderPreviewTest.php',
        'tests/Unit/Web/Controllers/EpisodeOrderControllerTest.php',
        'tests/Unit/Web/Controllers/SetEpisodeOrderControllerTest.php',
        'tests/Unit/Web/Controllers/PlexmatchControllerTest.php',
        'tests/Unit/Web/Views/SetEpisodeOrder*Test.php',
        'tests/Unit/Web/Views/ReviewMatchesContentViewTest.php',
        'tests/Unit/Web/Views/EpisodeCompare*Test.php',
        'tests/Unit/Web/Services/EpisodeOrderReviewTest.php',
        'tests/js/set-episode-order*.test.js',
        'tests/js/review-matches*.test.js',
        'tests/js/provider-match*.test.js',
        'tests/js/css-provider-match*.test.js',
        'docs/METADATA_PROVIDERS.md',
        'site/content/manual/media-table/episode-orders.md',
        'site/content/manual/system-tasks/set-episode-order-in-media-servers.md',
        'site/content/manual/rename-tasks/rename-files-to-episode-order.md',
    ];

    /** The words of the old model, matched without regard to case. */
    private const array WORDS = ['way out', 'ways out', 'is-best', 'EpisodeOrderFix', 'Fixes These Files'];

    /**
     * A line that says a cell, a count, or a sentence opens Set Episode Order, unless it says that
     * none does, or that offers a Set for another order.
     */
    private const string OPENS_SET = '~(?<!\bno )\b(?:cells?|counts?|sentence)\b(?:(?!\b(?:no|never|not|nothing|nor)\b)[^.;])*?\bopen(?:s|ing)?\b(?: (?:its|that server\'s|the server\'s))? Set Episode Order\b|\banother order, \*Set in\b~i';

    /** A panel's action, icon, route, or controller method named after a way. */
    private const string WAY_NAME = '~\b\w*Way(?:Action|Rename|Plexmatch)\b|EpisodeWay|episode-ways?\b|queueWay|pm-ways?\b~';

    public function testNoFileOfTheCardOrOfSetEpisodeOrderCallsAPanelAWayOutOrAFix(): void
    {
        $found = [];
        $read = 0;
        foreach (self::files() as $path) {
            $read++;
            foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
                $hits = array_filter(self::WORDS, static fn(string $word): bool => stripos($line, $word) !== false);
                if (preg_match(self::WAY_NAME, $line, $name) === 1) {
                    $hits[] = $name[0];
                }
                if (preg_match(self::OPENS_SET, $line, $opens) === 1) {
                    $hits[] = $opens[0];
                }
                if ($hits !== []) {
                    $found[] = substr($path, strlen(self::ROOT) + 1) . ':' . ($index + 1) . ' says ' . implode(', ', $hits);
                }
            }
        }

        self::assertGreaterThan(40, $read, 'The guard reads the files of the card and of Set Episode Order.');
        self::assertSame([], $found, 'LAW of the Episode Matching card: every panel below the table is about the clicked order only, and the panels are not ways out. '
            . 'Set Episode Order changes an order and does nothing else, and a cell, a count, or a line of the warning opens the dialog of what is wrong. '
            . 'Name each thing for what it is, a panel of the clicked order and its action.');
    }

    /** The guard finds an old name, so its silence means something. */
    public function testTheGuardFindsAnOldName(): void
    {
        self::assertSame(1, preg_match(self::WAY_NAME, 'enum EpisodeOrderWayAction: string'));
        self::assertSame(1, preg_match(self::WAY_NAME, '<li class="pm-way is-best">'));
        self::assertSame(0, preg_match(self::WAY_NAME, 'enum EpisodeOrderPanelAction: string'));
        self::assertNotFalse(stripos('This replaces the list of Ways Out.', self::WORDS[1]));
        self::assertSame(1, preg_match(self::OPENS_SET, 'how many files it shows wrong is the server\'s cell, which opens its Set Episode Order'));
        self::assertSame(1, preg_match(self::OPENS_SET, 'For another order, *Set in Jellyfin…* opens the dialog'));
        self::assertSame(0, preg_match(self::OPENS_SET, 'no cell of the season table opens Set Episode Order on the order a server shows'));
        self::assertSame(0, preg_match(self::OPENS_SET, 'the server\'s cell, which opens the dialog of the files that server shows wrong'));
    }

    /** @return list<string> every file the guard reads, this guard excluded */
    private static function files(): array
    {
        $paths = [];
        foreach (self::FILES as $glob) {
            $paths = [...$paths, ...(glob(self::ROOT . '/' . $glob) ?: [])];
        }

        return array_values(array_filter(array_unique($paths), static fn(string $path): bool => basename($path) !== basename(__FILE__)));
    }
}
