<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use PHPUnit\Framework\TestCase;

/**
 * The owner, 2026-12-12: no text a person reads says that a file waits for a person or for you, and
 * none sends a person to choose episodes in Compare Episodes, which compares only. Such a text says
 * the plain reason, that Tabularr is not sure which episode a file holds, and where a person chooses
 * it, Choose Episodes. The guard reads the strings and the markup of the files that write those texts,
 * so a comment for a developer may still say that a match waits for a person, and it reads the
 * manual pages that describe them.
 */
final class EpisodeFileWaitWordsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /** The files whose strings and markup a person reads, as globs from the repository's root. */
    private const array SOURCES = [
        'src/Web/Presenters/EpisodeOrder*.php',
        'src/Web/Presenters/EpisodeRenameStopWords.php',
        'src/Web/Presenters/ServerShows*.php',
        'src/Web/Controllers/EpisodeOrderController.php',
        'src/Web/Controllers/SetEpisodeOrderController.php',
        'src/Web/Controllers/PlexmatchController.php',
        'src/Web/Views/partials/review-matches-*.php',
        'src/Web/Views/partials/server-shows-wrong-modal.php',
        'src/Web/Views/partials/episode-compare-*.php',
        'src/Web/Views/partials/choose-episodes-modal.php',
        'src/Web/Views/partials/rename-in-sonarr-modal.php',
        'src/Web/Views/partials/media-detail/episode-orders.php',
        'src/MediaServer/EpisodeOrders/EpisodeOrderPlan.php',
        'src/Tasks/User/Rename/RenameToEpisodeOrder.php',
        'src/Tasks/User/Metadata/AbstractPlexmatchTask.php',
    ];

    /** The manual pages that describe those texts. */
    private const array PAGES = [
        'site/content/manual/media-table/episode-orders.md',
        'site/content/manual/system-tasks/set-episode-order-in-media-servers.md',
        'site/content/manual/rename-tasks/rename-files-to-episode-order.md',
    ];

    /** A file said to wait for someone, or a choice of episodes sent to Compare Episodes. */
    private const string WAITS = '~\bwaits? for (?:a person|you\b|your review)|(?:choose|change|check)\w*[^.]{0,60}\bin \*?Compare Episodes\b~i';

    public function testNoTextAPersonReadsSaysAFileWaitsOrSendsThemToChooseInCompareEpisodes(): void
    {
        $found = [];
        foreach (self::paths(self::SOURCES) as $path) {
            foreach (token_get_all((string) file_get_contents($path)) as $token) {
                if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true) && preg_match(self::WAITS, $token[1], $hit) === 1) {
                    $found[] = self::relative($path) . ':' . $token[2] . ' says "' . $hit[0] . '"';
                }
            }
        }
        foreach (self::paths(self::PAGES) as $path) {
            foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
                if (preg_match(self::WAITS, $line, $hit) === 1) {
                    $found[] = self::relative($path) . ':' . ($index + 1) . ' says "' . $hit[0] . '"';
                }
            }
        }

        self::assertSame([], $found, 'Say the plain reason, such as "Tabularr is not sure which episode it holds", and where a person chooses it, Choose Episodes.');
    }

    /** The guard finds the old words, so its silence means something. */
    public function testTheGuardFindsTheOldWords(): void
    {
        foreach ([
            'because some files wait for a person to choose their episodes',
            'A file of this series waits for your review in Compare Episodes.',
            'Choose each file\'s episode in Compare Episodes, which a button on the series\' card opens.',
            '*Not known* while files of the series wait for you to choose their episodes',
        ] as $old) {
            self::assertSame(1, preg_match(self::WAITS, $old), $old);
        }
        self::assertSame(0, preg_match(self::WAITS, 'Tabularr is not sure which episode a file of this series holds.'));
        self::assertSame(0, preg_match(self::WAITS, 'Compare Episodes lists each file beside its episode in the order you choose.'));
    }

    /**
     * @param list<string> $globs
     * @return list<string>
     */
    private static function paths(array $globs): array
    {
        $paths = [];
        foreach ($globs as $glob) {
            $paths = [...$paths, ...(glob(self::ROOT . '/' . $glob) ?: [])];
        }
        self::assertNotSame([], $paths);

        return array_values(array_unique($paths));
    }

    private static function relative(string $path): string
    {
        return substr($path, strlen(self::ROOT) + 1);
    }
}
