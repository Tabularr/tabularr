<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Health;

use App\Core\Health\HealthSeverity;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Library\Health\TitleFoldersHoldTitlesHealthCheck;
use App\Library\Libraries\TitleFolderEvidence;
use App\Library\Libraries\TitleFolderFinding;
use App\Library\Libraries\TitleFolderSignal;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;

/** The title folder health item fires on each finding, names its fix, and stays quiet without one. */
final class TitleFoldersHoldTitlesHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    /** One folder is named with its fix and links to its path's exceptions. */
    public function testOneFolderIsNamedAndLinksToItsPath(): void
    {
        $issues = self::check([new TitleFolderFinding('/media/TV', 'Kids', 1, TitleFolderSignal::RootFolder, 'Sonarr', 'series')])->issues();

        self::assertCount(1, $issues);
        self::assertSame(TitleFoldersHoldTitlesHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('Kids is read as one title', $issues[0]->title);
        self::assertStringContainsString(
            NameMark::fromStars('Kids in /media/TV holds titles of its own, because Sonarr keeps series in it. Choose *Directly Under Folder* for it.')
            . ' To change it, edit the library path on the ' . NameMark::of(SettingsPath::Libraries->value) . NameMark::fromStars(' page and add the folder under *Title Folder Exceptions*.'),
            $issues[0]->message,
        );
        self::assertSame('/settings/libraries?title_folders=%2Fmedia%2FTV', $issues[0]->actionUrl);
        self::assertSame('Edit Exceptions', $issues[0]->actionLabel);
        self::assertTrue($issues[0]->dismissable);
        self::assertSame('/media/tv/kids=1', strtolower($issues[0]->fingerprint));
    }

    /** Folders under two paths are counted, point at the Title Folders setting, and link to the libraries page. */
    public function testFoldersUnderTwoPathsAreCounted(): void
    {
        $issues = self::check([
            new TitleFolderFinding('/media/TV', 'Kids', 1, TitleFolderSignal::RootFolder, 'Sonarr', 'series'),
            new TitleFolderFinding('/media/Movies', 'Kids', 1, TitleFolderSignal::FolderIds, 'Film (2000) {tmdb-1}'),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertSame('2 folders are each read as one title', $issues[0]->title);
        self::assertStringContainsString(NameMark::fromStars('change the path\'s *Title Folders* setting instead'), $issues[0]->message);
        self::assertSame('/settings/libraries', $issues[0]->actionUrl);
    }

    /** Past five folders the message counts the rest, and the fingerprint names every one. */
    public function testTheMessageSummarizesPastFiveFolders(): void
    {
        $findings = [];
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G'] as $folder) {
            $findings[] = new TitleFolderFinding('/media/Movies', $folder, 1, TitleFolderSignal::RootFolder, 'Radarr', 'movies');
        }

        $issue = self::check($findings)->issues()[0];

        self::assertStringContainsString('2 more folders read the same way.', $issue->message);
        self::assertStringNotContainsString('F in /media/Movies', $issue->message);
        self::assertCount(7, explode(',', $issue->fingerprint));
    }

    /**
     * A folder the layout reads below itself is not one title, as a Lidarr root folder under a
     * music path reads each artist as one, so the item says the depth is wrong instead.
     */
    public function testAFolderReadBelowItselfIsNotCalledOneTitle(): void
    {
        $issue = self::check([new TitleFolderFinding('/media/Music', 'Lossless', 2, TitleFolderSignal::RootFolder, 'Lidarr', 'artists', 1)])->issues()[0];

        self::assertSame('Lossless reads its titles at the wrong depth', $issue->title);
        self::assertStringStartsWith('Tabularr reads the titles in each folder below at the wrong depth, so their files are grouped under the wrong titles. ', $issue->message);
        self::assertStringContainsString(NameMark::fromStars('Lossless in /media/Music holds titles of its own, because Lidarr keeps artists in it. Choose *One Folder Down* for it.'), $issue->message);
    }

    /** One folder read as one title among others read below themselves takes the wording that fits them all. */
    public function testMixedFindingsTakeTheWrongDepthWording(): void
    {
        $issue = self::check([
            new TitleFolderFinding('/media/TV', 'Kids', 1, TitleFolderSignal::RootFolder, 'Sonarr', 'series', 0),
            new TitleFolderFinding('/media/Music', 'Lossless', 2, TitleFolderSignal::RootFolder, 'Lidarr', 'artists', 1),
        ])->issues()[0];

        self::assertSame('2 folders read their titles at the wrong depth', $issue->title);
    }

    /** No finding raises nothing. */
    public function testNoFindingRaisesNothing(): void
    {
        self::assertSame([], self::check([])->issues());
    }

    /** Evidence that did not read keeps Settings, Status from saying that no problem was detected. */
    public function testEvidenceThatDidNotReadIsNotChecked(): void
    {
        self::assertNotChecked(self::check(null)->issues(), TitleFoldersHoldTitlesHealthCheck::KEY);
    }

    /** @param list<TitleFolderFinding>|null $findings */
    private static function check(?array $findings): TitleFoldersHoldTitlesHealthCheck
    {
        $evidence = self::createStub(TitleFolderEvidence::class);
        $evidence->method('findings')->willReturn($findings);

        return new TitleFoldersHoldTitlesHealthCheck($evidence);
    }
}
