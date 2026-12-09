<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Connections\Registry\Connection;
use App\Core\Utils\DateFormatter;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Help\HelpSubject;
use App\Web\Help\HelpTopics;
use App\Web\Presenters\OrderPreview;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The links that answer a question a dialog raises, each with the question as its text, which open
 * the help panel at the heading that answers it.
 */
final class HelpQuestionLinksTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /** The texts the subjects are asked with, and the page and heading that answer each one. */
    private const array ASKED = [
        'episode-order-watch-history'          => ['site/content/manual/system-tasks/set-episode-order-in-media-servers.md', 'why-do-i-need-to-save-watch-history'],
        'episode-order-not-offered'            => ['site/content/manual/system-tasks/set-episode-order-in-media-servers.md', 'plex-lists-only-some-of-tmdbs-orders'],
        'episode-order-unread-accounts'        => ['site/content/manual/system-tasks/set-episode-order-in-media-servers.md', 'accounts-that-cannot-be-put-back'],
        'episode-order-two-libraries'          => ['site/content/manual/system-tasks/set-episode-order-in-media-servers.md', 'a-series-in-two-libraries'],
        'rename-keeps-watch-history'           => ['site/content/manual/rename-tasks/rename-files-to-episode-order.md', 'keep-watch-history'],
        'write-plexmatch-keeps-watch-history'  => ['site/content/manual/metadata-tasks/write-plexmatch-files.md', 'keep-watch-history'],
        'remove-plexmatch-keeps-watch-history' => ['site/content/manual/metadata-tasks/remove-plexmatch-files.md', 'keep-watch-history'],
        'watch-mark-dated-today'               => ['site/content/manual/system-tasks/restore-watch-history.md', 'plex-dates-it-today'],
        'connection-permissions'               => ['site/content/manual/settings/connections.md', 'what-each-permission-changes'],
        'new-subtitle-waits-again'             => ['site/content/manual/media-table/new-subtitles.md', 'when-a-checked-subtitle-waits-again'],
    ];

    public function testSetEpisodeOrderAsksWhyPlexDoesNotOfferAnOrderAndWhatTwoLibrariesMean(): void
    {
        $shows = [self::show('100', 'Series'), self::show('200', 'Series 4K')];
        $html = $this->render('partials/set-episode-order/series.php', [
            'preview'    => new OrderPreview(7, 'Show', $shows, 'tmdbDvd', '', new EpisodeOrderPlan(7, $shows, 'tmdbDvd', []), best: 'TMDB DVD Order'),
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);

        self::assertStringContainsString(self::link(HelpSubject::EpisodeOrderNotOffered, 'Why does Plex not offer this order?'), $html);
        self::assertStringContainsString(self::link(HelpSubject::EpisodeOrderTwoLibraries, 'What does a series in two libraries mean?'), $html);
    }

    public function testASeriesInThreeLibrariesIsAskedAboutAsSeveral(): void
    {
        $shows = [self::show('100', 'Series'), self::show('200', 'Series 4K'), self::show('300', 'Series Kids')];
        $html = $this->render('partials/set-episode-order/series.php', [
            'preview'    => new OrderPreview(7, 'Show', $shows, 'tmdbDvd', '', new EpisodeOrderPlan(7, $shows, 'tmdbDvd', [])),
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);

        self::assertStringContainsString(self::link(HelpSubject::EpisodeOrderTwoLibraries, 'What does a series in several libraries mean?'), $html);
    }

    /** The dialog reads no account, so Preserve Watch History asks why an account can be left out, before Set Order names one. */
    public function testPreserveWatchHistoryAsksWhyAnAccountCannotBePutBack(): void
    {
        $connection = new Connection('plex_main', 'Plex', 'plex', true, '127.0.0.1', 32400, false, '', 'key', '');
        $html = $this->render('partials/set-episode-order/dialog.php', [
            'mode'         => SetEpisodeOrderController::SET,
            'group'        => null,
            'titleIds'     => [7],
            'connections'  => [$connection],
            'connection'   => $connection,
            'targets'      => [new OrderTarget(7, 'Show', ['100'], '')],
            'art'          => null,
            'wish'         => '',
            'kept'         => [],
            'checked'      => [],
            'pageSize'     => 20,
            'refusal'      => '',
            'putBackNote'  => '',
            'putBackPlace' => '',
            'dates'        => new DateFormatter(),
        ]);

        self::assertStringContainsString(self::link(HelpSubject::EpisodeOrderUnreadAccounts, 'Why can some accounts not be put back?'), $html);
    }

    public function testARestoreToAServerThatTakesNoDateAsksWhyAMarkShowsWatchedToday(): void
    {
        $save = new WatchHistorySave('save-1', 'plex_main', 'Plex', 'plex', 1_700_000_000, 1_700_000_000, 'by hand', [], [], [], [], []);
        $html = $this->render('partials/settings/backups/watch-history-restore-dialog.php', ['save' => $save, 'service' => 'Plex', 'titles' => [], 'refusal' => '', 'otherDatabase' => '', 'connected' => true, 'keepsDates' => false]);

        self::assertStringContainsString(self::link(HelpSubject::WatchMarkDatedToday, 'Why does a mark put back show as watched today?'), $html);
    }

    public function testASubtitleThatWaitsAgainAsksWhyInTheReviewStrip(): void
    {
        $html = $this->render('partials/new-subtitles-strip.php', [
            'newSubtitleId' => 7,
            'alerts'        => [],
            'reason'        => 'The video changed since you checked this subtitle.',
            'state'         => '',
            'waiting'       => true,
        ]);
        $new = $this->render('partials/new-subtitles-strip.php', ['newSubtitleId' => 8, 'alerts' => [], 'reason' => '', 'state' => '', 'waiting' => true]);

        self::assertStringContainsString(self::link(HelpSubject::NewSubtitleWaitsAgain, 'Why does a checked subtitle wait again?'), $html);
        self::assertStringNotContainsString(HelpSubject::NewSubtitleWaitsAgain->topic(), $new, 'A subtitle that waits for its first check has nothing to ask.');
    }

    /** Every subject a dialog or an option asks about is used in the code, and a page claims it at the heading that answers it. */
    public function testEverySubjectIsAskedAndClaimedAtItsAnswer(): void
    {
        $code = '';
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code .= $file->getExtension() === 'php' && !str_ends_with($file->getPathname(), 'HelpSubject.php') ? (string) file_get_contents($file->getPathname()) : '';
        }
        foreach (HelpSubject::cases() as $subject) {
            if (!isset(self::ASKED[$subject->value])) {
                continue;
            }
            [$page, $anchor] = self::ASKED[$subject->value];
            $source = (string) file_get_contents(self::ROOT . '/' . $page);
            self::assertTrue(str_contains($code, 'HelpSubject::' . $subject->name) || str_contains($code, "'" . $subject->topic() . "'"), $subject->value . ' is asked nowhere.');
            self::assertStringContainsString('  - ' . $subject->topic() . '#' . $anchor . "\n", $source, $page . ' claims ' . $subject->topic() . ' at #' . $anchor . '.');
        }
    }

    /** @param array<string, mixed> $data */
    private function render(string $view, array $data): string
    {
        $renderer = new CheckedViewRenderer(self::ROOT . '/src/Web/Views');
        $renderer->setGlobal('helpTopics', new HelpTopics(array_map(static fn(HelpSubject $subject): string => $subject->topic(), HelpSubject::cases())));

        return $renderer->render($view, $data);
    }

    private static function link(HelpSubject $subject, string $question): string
    {
        return '<button type="button" class="btn btn--link" data-action="help.open" data-help-topic="' . $subject->topic() . '">' . $question . '</button>';
    }

    private static function show(string $remoteId, string $library): ServerShow
    {
        return new ServerShow($remoteId, 'plex://show/abc', 'Show', 2001, $remoteId, $library, '', [new ShowOrder('tmdbAiring', 'The Movie Database (Aired)', 'aired')], 'tmdbAiring', null, 10);
    }
}
