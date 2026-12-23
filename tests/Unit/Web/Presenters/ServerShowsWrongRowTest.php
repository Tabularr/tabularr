<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\OrderPreview;
use App\Web\Presenters\ServerShowsWrongRow;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The dialog of the files a media server shows wrong and the cell a kept read counts judge a file
 * by the rule the cell of a sync's count uses, {@see \App\Library\EpisodeGuard\ShownEpisodeRepository::shownKnown()}:
 * a file is right only where the server shows it by the ID a proved match of that provider names.
 * Each file here holds The Amber Gate, which TMDB's match proves by its name.
 */
final class ServerShowsWrongRowTest extends TestCase
{
    /** The control: Plex shows TMDB's episode 1, which the proved match names, so nothing is listed. */
    public function testAFileShownByTheIdItsProvedMatchNamesIsRight(): void
    {
        $preview = self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'The Amber Gate', ids: ['tmdb' => ['1']], paths: ['/tv/S01E01.mkv']));

        self::assertSame([], ServerShowsWrongRow::listOf($preview));
        self::assertTrue(self::kept($preview)->allCorrect());
    }

    /**
     * Plex shows only TVDB's episode, whose match waits for a person, so nothing compared what Plex
     * shows with what Tabularr knows, and the file is not known because its match waits.
     */
    public function testAFileShownOnlyByAnIdOfAProviderWhoseMatchWaitsIsNotKnown(): void
    {
        $preview = self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'The Amber Gate', ids: ['tvdb' => ['901']], paths: ['/tv/S01E01.mkv']));

        $rows = ServerShowsWrongRow::listOf($preview);
        self::assertSame([['Not known', HeldEpisode::TO_CHECK]], array_map(static fn(ServerShowsWrongRow $row): array => [$row->shownAs, $row->why], $rows));
        self::assertSame(1, self::kept($preview)->unknown);
    }

    /** Plex shows another TMDB episode under a title that names none, so it is not known whether it is right. */
    public function testAFileShownAsAnotherEpisodeOfItsProvedProviderIsNotKnown(): void
    {
        $preview = self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'Episode 1', ids: ['tmdb' => ['77']], paths: ['/tv/S01E01.mkv']));

        self::assertSame([['Not known', HeldEpisode::UNCOMPARED]], array_map(static fn(ServerShowsWrongRow $row): array => [$row->shownAs, $row->why], ServerShowsWrongRow::listOf($preview)));
        self::assertSame(1, self::kept($preview)->unknown);
    }

    /** Plex shows only an IMDb episode, which no match of Tabularr names, so nothing compares the two. */
    public function testAFileShownOnlyByAProviderTabularrHoldsNoMatchOfIsNotCompared(): void
    {
        $preview = self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'The Amber Gate', ids: ['imdb' => ['tt9']], paths: ['/tv/S01E01.mkv']));

        self::assertSame([['Not known', HeldEpisode::UNCOMPARED]], array_map(static fn(ServerShowsWrongRow $row): array => [$row->shownAs, $row->why], ServerShowsWrongRow::listOf($preview)));
        self::assertSame(1, self::kept($preview)->unknown);
    }

    /**
     * The dialog gives the reason of a file Tabularr knows that Plex shows under another episode ID:
     * nothing compares the two. It never says that the file's match waits for a person, which it does not.
     */
    public function testTheDialogSaysNothingComparesAKnownFileShownUnderAnotherId(): void
    {
        $preview = self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'Episode 1', ids: ['tmdb' => ['77']], paths: ['/tv/S01E01.mkv']));

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/server-shows-wrong-modal.php', [
            'preview' => $preview, 'serverName' => 'Plex', 'typeLabel' => 'Plex', 'art' => null, 'rightText' => '',
        ]);

        self::assertStringContainsString('Files Tabularr Cannot Check in Plex', $html);
        self::assertStringContainsString('data-server-shows-uncompared', $html);
        self::assertStringContainsString('Tabularr knows which episode some of these files hold, but Plex shows them under episode IDs that no match of Tabularr names, so Tabularr cannot check them.', $html);
        self::assertStringNotContainsString('data-server-shows-to-check', $html);
        self::assertStringNotContainsString('wait for a person', $html);
    }

    /**
     * Emby shows each file by its file name with no episode ID, so the dialog lists
     * every file as Not known, and says in one sentence why, which it did not.
     */
    public function testTheDialogSaysWhyAServerThatShowsNoEpisodeIdsCannotBeChecked(): void
    {
        $preview = self::preview(new ServerEpisode('e1', 1, 1, '', 'The Amber Gate', paths: ['/tv/S01E01.mkv'], byFile: true));

        self::assertSame([['Not known', '']], array_map(static fn(ServerShowsWrongRow $row): array => [$row->shownAs, $row->why], ServerShowsWrongRow::listOf($preview)));
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/server-shows-wrong-modal.php', [
            'preview' => $preview, 'serverName' => 'Lab Emby', 'typeLabel' => 'Emby', 'art' => null, 'rightText' => '',
        ]);

        self::assertStringContainsString('Files Tabularr Cannot Check in Emby', $html);
        self::assertStringContainsString('data-server-shows-no-ids', $html);
        self::assertStringContainsString('Emby shows no episode ID for these files, so Tabularr cannot check which episode it shows for them.', $html);
    }

    /**
     * Found on Baywatch, 2026-12-12: the file name is the point everything is compared with.
     * A file named one episode off from Sonarr reads its own title, then Sonarr's and Plex's, each
     * once, and no cell joins names with "or". The sentence under the list says to rename the files
     * in Sonarr first and ends in Rename in Sonarr, which opens the dialog the card's warning opens.
     */
    public function testAFileNamedOneEpisodeOffFromSonarrShowsEachTitleOnceAndSendsToRenameInSonarr(): void
    {
        $held = new HeldEpisode('In Deep or Panic at Malibu Pier', ['In Deep'], [], ['tvdb' => ['2']], 1, titleNamed: true, disputed: ['Panic at Malibu Pier'], unproved: HeldEpisode::TO_CHECK, whyNot: ['tvdb' => HeldEpisode::TO_CHECK], sonarrName: 'In Deep', entryId: 1010);
        $preview = self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'In Deep', ids: ['tvdb' => ['2']], paths: ['/tv/Baywatch (1989) - S01E01 - Panic at Malibu Pier [HDTV-480p].mkv']), $held);

        $rows = ServerShowsWrongRow::listOf($preview);
        self::assertSame([['Panic at Malibu Pier', 'In Deep', 'In Deep', false, false, true]], array_map(static fn(ServerShowsWrongRow $row): array => [$row->fileTitle, $row->sonarr, $row->shows, $row->sonarrSame(), $row->serverSame(), $row->sonarrDiffers()], $rows));
        $html = self::dialog($preview);
        self::assertStringContainsString('<thead><tr><th>File</th><th>Title in Filename</th><th>Sonarr</th><th>Plex</th><th>Shown in Plex as</th></tr></thead>', $html);
        self::assertStringNotContainsString(' or ', strip_tags((string) preg_replace('~<div class="callout.*~s', '', $html)), 'No cell joins names with or.');
        self::assertStringContainsString(OptionName::marked(ServerShowsWrongRow::OUT_OF_DATE), $html);
        self::assertStringNotContainsString('cannot tell', $html, 'Sonarr has the file on its episode, so Tabularr knows which one the file holds.');
        self::assertStringContainsString('hx-get="/partials/title/1/rename-in-sonarr" hx-target="#task-log-modal-anchor" hx-swap="innerHTML"', $html);
        self::assertStringNotContainsString('data-server-shows-to-check', $html, 'A file Sonarr names otherwise is renamed first, so no sentence sends it to Choose Episodes.');
        self::assertStringNotContainsString('wait for a person', $html);
    }

    /**
     * Where Sonarr and the server give the file name's own title, each column says Same, compared as
     * Tabularr compares episode titles elsewhere, so case does not count, and the right row reads Same
     * and Same. Under All Files the right row is marked Right episode, and the toggle opens on Files
     * with a Problem, with the count of each.
     */
    public function testATitleThatIsTheFileNamesOwnSaysSameAndAllFilesMarksTheRightFileRight(): void
    {
        $held = new HeldEpisode('The Amber Gate', ['The Amber Gate'], ['2024-01-01'], ['tmdb' => ['1']], 1, unproved: HeldEpisode::BY_NUMBER, whyNot: ['tmdb' => HeldEpisode::BY_NUMBER], sonarrName: 'The Amber gate', entryId: 1010);
        $known = new HeldEpisode('The Long Road', ['The Long Road'], [], ['tmdb' => ['5']], 1, provedIds: ['tmdb' => ['5']], sonarrName: 'The Long Road', entryId: 1020);
        $show = new ServerShow('70', 'plex://show/1', 'Some Show', 2024, '7', 'TV', 'tmdbAiring', [], '', null, 1);
        $byNumber = new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'THE AMBER GATE', ids: ['tmdb' => ['1']], paths: ['/tv/Some Show - S01E01 - The Amber Gate.mkv']);
        $right = new ServerEpisode('e2', 1, 2, 'plex://episode/2', 'The Long Road', ids: ['tmdb' => ['5']], paths: ['/tv/Some Show - S01E02 - The Long Road.mkv']);
        $plan = new EpisodeOrderPlan(1, [$show], 'tmdbAiring', ['70' => [new PlannedEpisode($byNumber, $held, $byNumber, []), new PlannedEpisode($right, $known, $right, [])]]);
        $preview = new OrderPreview(1, 'Some Show', [$show], 'tmdbAiring', '', $plan);

        $all = ServerShowsWrongRow::allOf($preview);
        self::assertSame([[true, true, true, 'Not known'], [true, true, false, ServerShowsWrongRow::RIGHT]], array_map(static fn(ServerShowsWrongRow $row): array => [$row->sonarrSame(), $row->serverSame(), $row->problem, $row->shownAs], $all));
        $html = self::dialog($preview, 'themoviedb|aired:');
        self::assertSame(4, substr_count($html, '>Same</span>'), 'Each row reads Same and Same.');
        self::assertStringContainsString('data-action="server-shows-wrong.filter" data-fit="problem">Files with a Problem<span class="segmented-control__count">1</span>', $html);
        self::assertStringContainsString('data-action="server-shows-wrong.filter" data-fit="">All Files<span class="segmented-control__count">2</span>', $html);
        self::assertStringContainsString('<tr data-fit="right" hidden>', $html, 'All Files shows the right file, and the dialog opens on Files with a Problem.');
        self::assertMatchesRegularExpression('~<span class="badge[^"]*badge--success[^"]*">Right episode</span>~', $html);
        self::assertStringContainsString('Tabularr knows some of these files only by the episode number in their file names, which Plex read too, so it cannot check which episode Plex shows for them.', $html);
        self::assertStringContainsString('hx-get="/partials/title/1/choose-episodes?service=themoviedb&amp;order=aired%3A&amp;entries=1010"', $html, 'Choose Episodes opens on the order Plex shows, on the file Tabularr knows by its number alone.');
    }

    /**
     * A release name with no episode title, such as Goedam.S01E02.Bluray-1080p.mkv that Sonarr has on
     * S01E03, has only its number to be out of date by, and the dialog offers Rename in Sonarr for it as
     * the card's warning does.
     */
    public function testAFileWhoseNameNumbersAnotherEpisodeOffersRenameInSonarr(): void
    {
        $episode = new ServerEpisode('e1', 1, 2, 'plex://episode/2', 'Destination', ids: ['tvdb' => ['2']], paths: ['/tv/Goedam/Goedam.S01E02.Bluray-1080p.mkv']);
        $held = static fn(bool $numberedOther): HeldEpisode => new HeldEpisode('Special Guest', ['Special Guest'], [], ['tvdb' => ['3']], 1, provedIds: ['tvdb' => ['3']], sonarrName: 'Special Guest', entryId: 1020, managed: true, numberedOther: $numberedOther);

        self::assertStringContainsString(OptionName::marked(ServerShowsWrongRow::OUT_OF_DATE), self::dialog(self::preview($episode, $held(true))));
        self::assertStringNotContainsString(OptionName::marked(ServerShowsWrongRow::OUT_OF_DATE), self::dialog(self::preview($episode, $held(false))));
    }

    /**
     * Found on guest 1212 with Frasier: a number that ends the file name's title names the part the
     * other title gives in parentheses, as "Maris Returns 1" names "Maris Returns (1)", by the rule
     * the matcher reads a file's own title by, so both read Same and the file is not one Sonarr names
     * otherwise. Another number is still another episode.
     */
    public function testANumberThatEndsTheFileTitleIsThePartTheOtherTitleGives(): void
    {
        $row = static fn(string $file, string $other): ServerShowsWrongRow => new ServerShowsWrongRow('S11E07', $file, $other, $other, 'Not known', 'TV');

        self::assertSame([true, true, false], [$row('Maris Returns 1', 'Maris Returns (1)')->sonarrSame(), $row('Maris Returns 1', 'Maris Returns (1)')->serverSame(), $row('Maris Returns 1', 'Maris Returns (1)')->sonarrDiffers()]);
        self::assertTrue($row('Maris Returns (1)', 'Maris Returns 1')->sonarrSame());
        self::assertSame([false, true], [$row('Maris Returns 1', 'Maris Returns (2)')->sonarrSame(), $row('Maris Returns 1', 'Maris Returns (2)')->sonarrDiffers()]);
        self::assertFalse($row('Engineering Disasters 2', 'Engineering Disasters 3')->sonarrSame());
    }

    /**
     * Found on 2026-12-12: the Same chips and the sentence that ends in Rename in Sonarr compared the
     * titles by how alike they were, so a title one word off from Sonarr's read Same beside the card's
     * offer to rename it. They compare by the rule Rename in Sonarr counts the files by: the words
     * count, and letter case, punctuation, spacing, and a title cut short do not. A placeholder title
     * of Sonarr's, such as "Episode 1", is no Same and offers no rename (owner, 2026-12-12, "Skip
     * placeholders"), while a placeholder title of the file's differs from Sonarr's real one.
     */
    public function testTheSameChipsAndTheRenameSentenceCompareTitlesByTheRuleRenameInSonarrCountsBy(): void
    {
        $row = static fn(string $file, string $sonarr, string $shows): ServerShowsWrongRow => new ServerShowsWrongRow('S01E01', $file, $sonarr, $shows, 'Wrong episode', 'TV');
        $marks = static fn(ServerShowsWrongRow $row): array => [$row->sonarrSame(), $row->serverSame(), $row->sonarrDiffers()];

        self::assertSame([false, false, true], $marks($row('The Quicksand Girlfriends', 'The Quicksand Girlfriend', 'The Quicksand Girlfriend')));
        self::assertSame([true, true, false], $marks($row('Star Trek - The Cage', 'Star Trek: The Cage', 'STAR TREK THE CAGE')));
        self::assertSame([true, true, false], $marks($row('The Unbearable Lightness of...', 'The Unbearable Lightness of Being Leonard', 'The Unbearable Lightness of Being Leonard')));
        self::assertSame([false, false, false], $marks($row('Pilot', 'Episode 1', 'Episode 1')));
        self::assertSame([false, false, true], $marks($row('Episode 1', 'Pilot', 'Pilot')));
    }

    /**
     * A file of two episodes is listed once, and Sonarr's column says Same where the file name gives
     * Sonarr's titles of both episodes, joined as Sonarr joins them.
     */
    public function testAFileOfTwoEpisodesIsComparedWithSonarrsTitlesOfBoth(): void
    {
        $show = new ServerShow('70', 'plex://show/1', 'Some Show', 2024, '7', 'TV', 'tmdbAiring', [], '', null, 1);
        $path = ['/tv/Some Show - S01E01-E02 - Gold + Silver.mkv'];
        $gold = new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'Copper', ids: ['tmdb' => ['9']], paths: $path);
        $silver = new ServerEpisode('e2', 1, 2, 'plex://episode/2', 'Silver', ids: ['tmdb' => ['2']], paths: $path);
        $plan = new EpisodeOrderPlan(1, [$show], 'tmdbAiring', ['70' => [
            new PlannedEpisode($gold, new HeldEpisode('Gold', ['Gold'], [], ['tmdb' => ['1']], 1, provedIds: ['tmdb' => ['1']], sonarrName: 'Gold', entryId: 1010), $gold, []),
            new PlannedEpisode($silver, new HeldEpisode('Silver', ['Silver'], [], ['tmdb' => ['2']], 1, provedIds: ['tmdb' => ['2']], sonarrName: 'Silver', entryId: 1011), $silver, []),
        ]]);

        $rows = ServerShowsWrongRow::allOf(new OrderPreview(1, 'Some Show', [$show], 'tmdbAiring', '', $plan));
        self::assertSame([['Gold + Silver', 'Gold', true, false]], array_map(static fn(ServerShowsWrongRow $row): array => [$row->fileTitle, $row->sonarr, $row->sonarrSame(), $row->sonarrDiffers()], $rows));
    }

    /**
     * The file's title comes from its whole name where a server on Linux or a Mac gives a name with a
     * backslash in it, and a server on Windows separates its folders with one. This holds for a file the
     * server shows and for one it holds no episode of, whose name also gives its number.
     */
    public function testANameWithABackslashIsReadAsTheServersSystemReadsIt(): void
    {
        $shown = static function (string $path): array {
            $rows = ServerShowsWrongRow::allOf(self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'Other', ids: ['tmdb' => ['9']], paths: [$path])));

            return array_map(static fn(ServerShowsWrongRow $row): string => $row->fileTitle, $rows);
        };
        self::assertSame(['AC\\DC'], $shown('/tv/Show - S01E01 - AC\\DC.mkv'));
        self::assertSame(['The Amber Gate'], $shown('D:\\TV\\Show - S01E01 - The Amber Gate.mkv'));

        $show = new ServerShow('70', 'plex://show/1', 'Some Show', 2024, '7', 'TV', 'tmdbAiring', [], '', null, 0);
        $plan = new EpisodeOrderPlan(1, [$show], 'tmdbAiring', ['70' => []], notHeldFiles: ['/tv/Show - S01E09 - AC\\DC.mkv' => []]);
        $rows = ServerShowsWrongRow::allOf(new OrderPreview(1, 'Some Show', [$show], 'tmdbAiring', '', $plan));
        self::assertSame([['S01E09', 'AC\\DC']], array_map(static fn(ServerShowsWrongRow $row): array => [$row->code, $row->fileTitle], $rows));
    }

    /**
     * A file name with no episode title says so in faded text, and nothing then reads Same. A series
     * Sonarr has no record of has no Sonarr column.
     */
    public function testAFileNameWithNoTitleSaysSoAndNothingReadsSame(): void
    {
        $preview = self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'The Amber Gate', ids: ['tvdb' => ['901']], paths: ['/tv/S01E01.mkv']));

        $html = self::dialog($preview);
        self::assertStringContainsString('<td class="data-table__muted">No title in the file name</td>', $html);
        self::assertStringNotContainsString('>Same</span>', $html);
        self::assertStringNotContainsString('<th>Sonarr</th>', $html, 'Sonarr has no record of any file, so its column, which would compare nothing, is left out.');
    }

    /**
     * Found by 553 on Great Pretender: the dialog kept the title Files Plex Shows Wrong while its body
     * said Plex shows every file right. Its title is true in every state it opens in: it names the
     * problem files while there are some, says the server shows every file right, or names the files
     * on disk it holds no episode of, and only says what the server shows where the read failed, the
     * same for Plex, Jellyfin, and Emby.
     */
    public function testTheTitleIsTrueInEveryStateTheDialogOpensIn(): void
    {
        $right = self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'The Amber Gate', ids: ['tmdb' => ['1']], paths: ['/tv/S01E01.mkv']));
        $title = static fn(OrderPreview $preview, string $type): string => (string) preg_replace('~^.*id="server-shows-wrong-title">(?:<i[^>]*></i>)?([^<]*)</h2>.*$~s', '$1', self::dialog($preview, '', $type));

        foreach (['Plex', 'Jellyfin', 'Emby'] as $type) {
            self::assertSame($type . ' Shows Every File Right', $title($right, $type));
        }
        self::assertStringContainsString('Plex now shows every file of this series as the right episode.', self::dialog($right));
        self::assertStringNotContainsString('fa-triangle-exclamation', self::dialog($right), 'No warning icon stands beside a title that says nothing is wrong.');
        self::assertNotNull($right->plan);
        $show = $right->plan->show();
        $held = [new HeldEpisode('The Long Road', ['The Long Road'], [], ['tmdb' => ['5']], 1)];
        $missing = new OrderPreview(1, 'Some Show', [$show], 'tmdbAiring', '', new EpisodeOrderPlan(1, [$show], 'tmdbAiring', $right->plan->episodes, notHeldFiles: ['/tv/S01E02.mkv' => $held, '/tv/S01E03.mkv' => $held]));
        self::assertSame('Files Missing in Jellyfin', $title($missing, 'Jellyfin'));
        $gone = new ServerEpisode('e2', 1, 2, 'plex://episode/2', 'The Long Road', ids: ['tmdb' => ['5']], paths: ['/tv/Old S01E02.mkv']);
        $notOnDisk = new OrderPreview(1, 'Some Show', [$show], 'tmdbAiring', '', new EpisodeOrderPlan(1, [$show], 'tmdbAiring', ['70' => [...$right->plan->of(), new PlannedEpisode($gone, null, $gone, [], onDisk: false)]]));
        self::assertSame('Jellyfin Lists Files That Are Not on Disk', $title($notOnDisk, 'Jellyfin'));
        self::assertSame('What Emby Shows', $title(new OrderPreview(1, '', [], null, 'Emby did not answer.', null), 'Emby'));
        self::assertSame('Files Tabularr Cannot Check in Plex', $title(self::preview(new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'Episode 1', ids: ['tmdb' => ['77']], paths: ['/tv/S01E01.mkv'])), 'Plex'), 'A list of problem files keeps the title that names them.');
    }

    /**
     * Found on Lab Jellyfin with Foster's Home, 2026-12-12: after Rename in Sonarr, and before
     * Jellyfin scanned its library, Jellyfin still listed the renamed file under its old file name.
     * The cell counted the file twice, as missing at its new path and as not known at its old one,
     * and the dialog listed only the old path, as Not in Sonarr and Not known, under the sentence
     * that Tabularr is not sure which episode the file holds, though Sonarr manages it. The old path
     * is now marked Not on disk and counted nowhere, the renamed file is listed as Missing as the cell
     * counts it, and the sentence under the list says to scan the library in the server.
     */
    public function testAFileTheServerListsAtAPathNoLongerOnDiskIsCountedOnceAsMissing(): void
    {
        $show = new ServerShow('70', 'plex://show/1', 'Some Show', 2024, '7', 'TV', '', [], '', null, 1, numbersByFile: true);
        $old = new ServerEpisode('e1', 1, 1, '', 'The Amber Gate', ids: ['tmdb' => ['1']], paths: ['/tv/Some Show - S01E01 - Amber Gate.mkv'], byFile: true);
        $right = new ServerEpisode('e2', 1, 2, '', 'The Long Road', ids: ['tmdb' => ['5']], paths: ['/tv/Some Show - S01E02 - The Long Road.mkv'], byFile: true);
        $known = new HeldEpisode('The Long Road', ['The Long Road'], [], ['tmdb' => ['5']], 1, provedIds: ['tmdb' => ['5']], sonarrName: 'The Long Road', entryId: 1020, managed: true);
        $renamed = new HeldEpisode('The Amber Gate', ['The Amber Gate'], [], ['tmdb' => ['1']], 1, provedIds: ['tmdb' => ['1']], sonarrName: 'The Amber Gate', entryId: 1010, managed: true);
        $plan = new EpisodeOrderPlan(1, [$show], '', ['70' => [
            new PlannedEpisode($old, null, $old, [], true, onDisk: false),
            new PlannedEpisode($right, $known, $right, [], true),
        ]], notHeldFiles: ['/tv/Some Show - S01E01 - The Amber Gate.mkv' => [$renamed]]);
        $preview = new OrderPreview(1, 'Some Show', [$show], '', '', $plan);

        $cell = EpisodeServerShows::ofKeptRead($plan, 'Lab Jellyfin', 'Jellyfin');
        self::assertSame([1, 0, 0, 1], [$cell->files, $cell->unknown, $cell->another, $cell->notHeld], 'The renamed file is missing once, and its old path is no file.');
        self::assertSame(["1\u{a0}missing"], $cell->problemValues());
        $rows = ServerShowsWrongRow::allOf($preview);
        self::assertSame([
            ['S01E01', 'Amber Gate', null, ServerShowsWrongRow::NOT_ON_DISK, true, ''],
            ['S01E01', 'The Amber Gate', 'The Amber Gate', ServerShowsWrongRow::MISSING, true, ''],
            ['S01E02', 'The Long Road', 'The Long Road', ServerShowsWrongRow::RIGHT, false, ''],
        ], array_map(static fn(ServerShowsWrongRow $row): array => [$row->code, $row->fileTitle, $row->sonarr, $row->shownAs, $row->problem, $row->why], $rows));
        self::assertSame([true, false, 'No episode', 1010], [$rows[0]->onServer, $rows[1]->onServer, $rows[1]->shows, $rows[1]->entryId]);
        self::assertSame('', ServerShowsWrongRow::shownWrongFiles(ServerShowsWrongRow::listOf($preview)), 'No order puts a file right that the server does not hold.');

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/server-shows-wrong-modal.php', [
            'preview' => $preview, 'serverName' => 'Lab Jellyfin', 'typeLabel' => 'Jellyfin', 'art' => null, 'rightText' => '',
        ]);
        self::assertStringContainsString('Files Missing in Jellyfin', $html);
        self::assertStringContainsString('Lab Jellyfin lists 1 file at a path that is no longer on disk, and holds no episode of 1 file on disk. Scan the library in Lab Jellyfin.', str_replace('&nbsp;', ' ', $html));
        self::assertStringContainsString('data-server-shows-not-on-disk', $html);
        self::assertStringContainsString('<td class="data-table__muted">No file</td>', $html, 'Sonarr has no file at a path that is not on disk, which the Sonarr column says without naming Sonarr wrong.');
        self::assertStringNotContainsString('Not in Sonarr', $html);
        self::assertStringNotContainsString('<th>Library</th>', $html, 'A file the server holds no episode of is in none of its libraries, which adds no Library column.');
        foreach (['data-server-shows-to-check', 'data-server-shows-no-ids', 'data-server-shows-by-number', 'rename-in-sonarr', 'Choose Episodes', 'not sure'] as $absent) {
            self::assertStringNotContainsString($absent, $html);
        }
    }

    /**
     * A file the server lists and has matched to no episode is marked Not matched, and a file it
     * holds no episode of is marked Missing, so the sentence that names what puts the files right
     * names the first by its mark and never the second, which no order puts right.
     */
    public function testTheRightSentenceNamesTheFilesTheServerHasNotMatchedApartFromTheFilesItDoesNotHold(): void
    {
        $rows = [
            new ServerShowsWrongRow('S01E01', 'One', 'One', 'Two', 'Wrong episode', 'TV'),
            new ServerShowsWrongRow('S01E02', 'Two', 'Two', 'Not matched', ServerShowsWrongRow::NOT_MATCHED, 'TV', identified: false),
            new ServerShowsWrongRow('S01E03', 'Three', 'Three', 'No episode', ServerShowsWrongRow::MISSING, '', identified: false, onServer: false),
        ];

        self::assertSame('the files marked Wrong episode or Not matched', ServerShowsWrongRow::shownWrongFiles($rows));
        self::assertSame('these files', ServerShowsWrongRow::shownWrongFiles(array_slice($rows, 0, 2)));
        self::assertSame('the files marked Not matched', ServerShowsWrongRow::shownWrongFiles(array_slice($rows, 1)));
        self::assertSame('', ServerShowsWrongRow::shownWrongFiles(array_slice($rows, 2)));
    }

    /** A server finds the episode of a file named by its air date by that date, so the sentence under the list names no order for it. */
    public function testAFileShownWrongUnderItsAirDateIsToldFromOneWithANumber(): void
    {
        $at = static fn(string $file, ServerEpisode $shown): bool => ServerShowsWrongRow::namesAFileByItsAirDate(ServerShowsWrongRow::listOf(self::preview(new ServerEpisode('e1', 1, $shown->number, $shown->guid, $shown->title, ids: $shown->ids, paths: ['/tv/' . $file]))));
        $unmatched = new ServerEpisode('e1', 1, 0, 'local://e1', 'Episode 05-13');

        self::assertTrue($at('Some Show - 2004-05-13 - The Amber Gate.mkv', $unmatched));
        self::assertFalse($at('Some Show - S01E01 - 2004-05-13.mkv', $unmatched));
        self::assertFalse($at('Some Show - 2004-05-13 - The Amber Gate.mkv', new ServerEpisode('e1', 1, 1, 'plex://episode/1', 'Episode 1', ids: ['tmdb' => ['77']])), 'A file not known is not one the sentence speaks of.');
    }

    /** The sentence that says to scan the library in the server counts the files of each kind it names, and stands only where there are some. */
    public function testTheScanSentenceCountsTheFilesOfEachKind(): void
    {
        $gone = new ServerShowsWrongRow('S01E01', 'One', null, 'One', ServerShowsWrongRow::NOT_ON_DISK, 'TV');
        $absent = new ServerShowsWrongRow('S01E01', 'One', 'One', 'No episode', ServerShowsWrongRow::MISSING, '', identified: false, onServer: false);
        $text = static fn(ServerShowsWrongRow ...$rows): string => str_replace("\u{a0}", ' ', ServerShowsWrongRow::scanText(array_values($rows), 'Lab Jellyfin'));

        self::assertSame('Lab Jellyfin lists 9 files at paths that are no longer on disk. Scan the library in Lab Jellyfin.', $text(...array_fill(0, 9, $gone)));
        self::assertSame('Lab Jellyfin holds no episode of 2 files on disk. Scan the library in Lab Jellyfin.', $text($absent, $absent));
        self::assertSame('', $text(new ServerShowsWrongRow('S01E01', 'One', 'One', 'Two', 'Wrong episode', 'TV')));
    }

    /**
     * Emby gives a file of a series it looked up at no provider no episode ID, so the dialog says that, and not
     * that Emby shows the file under an ID no match names (lab guest 1346, 2026-12-15, Your Home).
     */
    public function testTheDialogSaysThatAServerShowsNoIdOfAFileSonarrManages(): void
    {
        $held = new HeldEpisode('The Amber Gate', ['The Amber Gate'], [], ['tmdb' => ['1']], 1, provedIds: ['tmdb' => ['1']], sonarrName: 'The Amber Gate', entryId: 1010, managed: true);
        $shown = static fn(ServerEpisode $now): string => self::dialog(self::preview($now, $held), type: 'Emby');
        $noId = $shown(new ServerEpisode('e1', 1, 1, 'local://e1', 'Some Show - 2020-12-04', '2020-12-04', paths: ['/tv/Some Show - 2020-12-04.mkv'], byFile: true));
        $unlinked = $shown(new ServerEpisode('e1', 1, 1, 'tmdb://77', 'Some Show - 2020-12-04', '2020-12-04', ['tmdb' => ['77']], paths: ['/tv/Some Show - 2020-12-04.mkv'], byFile: true));

        self::assertStringContainsString('Emby shows no episode ID for these files, so Tabularr cannot check which episode it shows for them.', $noId);
        self::assertStringNotContainsString('data-server-shows-uncompared', $noId);
        self::assertStringContainsString('data-server-shows-uncompared', $unlinked);
        self::assertStringNotContainsString('data-server-shows-no-ids', $unlinked);
    }

    private static function dialog(OrderPreview $preview, string $shownOrder = '', string $type = 'Plex'): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/server-shows-wrong-modal.php', [
            'preview' => $preview, 'serverName' => $type, 'typeLabel' => $type, 'art' => null, 'rightText' => '', 'shownOrder' => $shownOrder,
        ]);
    }

    /**
     * Emby and Jellyfin show a file of two episodes as one item, so nothing checks the second, and the
     * dialog says so with Sonarr's titles of both, not that the file is not in Sonarr.
     */
    public function testAFileOfTwoEpisodesTheServerShowsAsOneSaysSo(): void
    {
        $held = static fn(string $title): HeldEpisode => new HeldEpisode($title, [$title], [], [], 1, sonarrName: $title, managed: true);
        $now = new ServerEpisode('e1', 1, 1, 'tvdb://1', 'One', ids: ['tvdb' => ['1']], paths: ['/tv/Some Show - S01E01E02 - One + Two.mkv'], byFile: true);
        $show = new ServerShow('70', 'tvdb://70', 'Some Show', 2024, '7', 'TV', '', [], '', null, 1);
        $plan = new EpisodeOrderPlan(1, [$show], '', ['70' => [new PlannedEpisode($now, null, null, [], byFile: true, fileHolds: [$held('One'), $held('Two')])]]);
        $preview = new OrderPreview(1, 'Some Show', [$show], '', '', $plan);

        $row = ServerShowsWrongRow::listOf($preview)[0];
        self::assertSame(['One', ['One', 'Two'], HeldEpisode::SEVERAL], [$row->sonarr, $row->sonarrTitles, $row->why]);
        self::assertTrue($row->sonarrSame());
        $html = self::dialog($preview);
        self::assertStringContainsString('Some of these files hold several episodes, and Plex shows only one episode for each, so Tabularr cannot check them.', html_entity_decode($html, ENT_QUOTES));
        self::assertStringNotContainsString('Not in Sonarr', $html);
    }

    private static function preview(ServerEpisode $now, ?HeldEpisode $held = null): OrderPreview
    {
        $held ??= new HeldEpisode('The Amber Gate', ['The Amber Gate'], ['2024-01-01'], ['tmdb' => ['1']], 1, provedIds: ['tmdb' => ['1']], whyNot: ['tvdb' => HeldEpisode::TO_CHECK]);
        $show = new ServerShow('70', 'plex://show/1', 'Some Show', 2024, '7', 'TV', 'tmdbAiring', [], '', null, 1);
        $plan = new EpisodeOrderPlan(1, [$show], 'tmdbAiring', ['70' => [new PlannedEpisode($now, $held, $now, [])]]);

        return new OrderPreview(1, 'Some Show', [$show], 'tmdbAiring', '', $plan);
    }

    private static function kept(OrderPreview $preview): EpisodeServerShows
    {
        self::assertNotNull($preview->plan);

        return EpisodeServerShows::ofKeptRead($preview->plan, 'Plex', 'Plex');
    }
}
