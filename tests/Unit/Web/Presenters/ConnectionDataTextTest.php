<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataCount;
use App\Connections\Registry\ConnectionDataKind;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Web\Presenters\ConnectionDataText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The Delete Connection and Clear Data dialogs say what goes, with counts, and what stays. */
final class ConnectionDataTextTest extends TestCase
{
    /** @return iterable<string, array{string, list<array{ConnectionDataKind, int}>, list<string>}> */
    public static function cleared(): iterable
    {
        yield 'sonarr' => ['sonarr', [
            [ConnectionDataKind::Titles, 10963], [ConnectionDataKind::Episodes, 396003], [ConnectionDataKind::Files, 334894],
            [ConnectionDataKind::AlternateTitles, 55343], [ConnectionDataKind::Tags, 123], [ConnectionDataKind::CustomFormats, 200],
            [ConnectionDataKind::AutoTaggingRules, 1],
        ], [
            'The details Sonarr supplied for 10,963 series, 396,003 episodes, and 334,894 files',
            'Names, dates, ratings, and IDs that only Sonarr supplied',
            'The list of its 123 tags, 200 custom formats, and 1 auto tagging rule',
            '55,343 alternate titles',
        ]];
        yield 'radarr, one movie' => ['radarr', [[ConnectionDataKind::Titles, 1], [ConnectionDataKind::Episodes, 0], [ConnectionDataKind::Files, 2]], [
            'The details Radarr supplied for 1 movie and 2 files', 'Names, dates, ratings, and IDs that only Radarr supplied',
        ]];
        yield 'lidarr' => ['lidarr', [[ConnectionDataKind::Titles, 2], [ConnectionDataKind::Episodes, 1]], [
            'The details Lidarr supplied for 2 albums and 1 track', 'Names, dates, ratings, and IDs that only Lidarr supplied',
        ]];
        yield 'plex' => ['plex', [
            [ConnectionDataKind::Titles, 47527], [ConnectionDataKind::Episodes, 349492], [ConnectionDataKind::Files, 383309],
            [ConnectionDataKind::Labels, 486], [ConnectionDataKind::Collections, 1502], [ConnectionDataKind::Credits, 242934],
        ], [
            'The details Plex supplied for 47,527 titles, 349,492 episodes and tracks, and 383,309 files',
            'Names, dates, ratings, and IDs that only Plex supplied',
            '242,934 cast and crew credits',
            'The list of its 486 labels and 1,502 collections',
        ]];
        yield 'tmdb, two domains counting one kind' => ['themoviedb', [
            [ConnectionDataKind::AlternateTitles, 2], [ConnectionDataKind::Titles, 5], [ConnectionDataKind::Episodes, 1],
            [ConnectionDataKind::AlternateTitles, 3], [ConnectionDataKind::Credits, 7],
        ], [
            'The details TMDB supplied for 5 titles and 1 episode', 'Names, dates, ratings, and IDs that only TMDB supplied',
            '7 cast and crew credits', '5 alternate titles',
        ]];
        yield 'tags alone' => ['sonarr', [[ConnectionDataKind::Titles, 0], [ConnectionDataKind::Tags, 2], [ConnectionDataKind::AlternateTitles, 1]], ['The list of its 2 tags', '1 alternate title']];
        yield 'nothing stored' => ['tdarr', [[ConnectionDataKind::Titles, 0]], []];
    }

    /**
     * @param list<array{ConnectionDataKind, int}> $counts
     * @param list<string> $expected
     */
    #[DataProvider('cleared')]
    public function testItListsWhatAClearTakesWithCounts(string $type, array $counts, array $expected): void
    {
        self::assertSame($expected, self::text($type, $counts)->cleared());
    }

    public function testItNamesEverythingItHolds(): void
    {
        self::assertSame('1 series, 2 files, 5 alternate titles, 1 tag, and 3 cast and crew credits', self::text('sonarr', [
            [ConnectionDataKind::Credits, 3], [ConnectionDataKind::Tags, 1], [ConnectionDataKind::AlternateTitles, 5], [ConnectionDataKind::Files, 2], [ConnectionDataKind::Titles, 1],
        ])->holds());
        self::assertSame('', self::text('tdarr', [])->holds());
    }

    public function testADeletionTakesTheConnectionToo(): void
    {
        $address = 'Its address, port, API key, and web URL';
        $titles = [[ConnectionDataKind::Titles, 1]];

        self::assertSame([
            $address, 'The details Plex supplied for 1 title', 'Names, dates, ratings, and IDs that only Plex supplied', 'The links that open a title in Plex',
        ], self::text('plex', $titles)->deleted());
        self::assertSame(['Its API key', 'The details TMDB supplied for 1 title', 'Names, dates, ratings, and IDs that only TMDB supplied'], self::text('themoviedb', $titles)->deleted());
        self::assertSame([$address], self::text('tdarr', [])->deleted());
        self::assertSame([$address, 'The links that open a title in Plex'], self::text('plex', [])->deleted());
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function stays(): iterable
    {
        $kept = 'Your files and titles stay, with everything another source supplied.';
        yield 'sonarr' => ['sonarr', true, $kept . NameMark::fromStars(' Tags, tag sync settings, and what a restore from *Trash* monitors again stay too.')];
        yield 'plex' => ['plex', true, $kept . ' Tags and tag sync settings stay too.'];
        yield 'jellyfin' => ['jellyfin', false, $kept . ' Tags and tag sync settings stay too.'];
        yield 'tmdb' => ['themoviedb', true, $kept . ' The matches you confirmed stay too.'];
    }

    #[DataProvider('stays')]
    public function testItSaysWhatStaysAndWhenTheSpaceReturns(string $type, bool $enabled, string $stays): void
    {
        $text = self::text($type, [[ConnectionDataKind::Titles, 1]], $enabled);
        $label = ['sonarr' => 'Sonarr', 'plex' => 'Plex', 'jellyfin' => 'Jellyfin', 'themoviedb' => 'TMDB'][$type] ?? '';
        $space = NameMark::fromStars(' A task deletes it in the background. The freed space returns to the disk after *Optimize*, in ') . NameMark::of(SettingsPath::Database->value) . '.';

        self::assertSame($label . ' itself is not changed. ' . $stays . $space, $text->staysAfterDeletion());
        self::assertSame(
            'The connection stays, with its settings' . ($type === 'themoviedb' ? '' : ' and library paths') . '. '
            . ($enabled ? 'The next scan reads ' . $label . ' again. ' : 'Nothing is read again while the connection is disabled. ') . $stays . $space,
            $text->staysAfterClear(),
        );
    }

    public function testAConnectionThatHoldsNothingFreesNothing(): void
    {
        self::assertSame('Tdarr itself is not changed. Your files stay, the ones it encoded included.', self::text('tdarr', [])->staysAfterDeletion());
    }

    /** @param list<array{ConnectionDataKind, int}> $counts */
    private static function text(string $type, array $counts, bool $enabled = true): ConnectionDataText
    {
        return new ConnectionDataText(
            new Connection('one', 'One', $type, $enabled, 'fixture.invalid', 1234, false, '', 'key', ''),
            array_map(static fn(array $count): ConnectionDataCount => new ConnectionDataCount($count[0], $count[1]), $counts),
        );
    }
}
