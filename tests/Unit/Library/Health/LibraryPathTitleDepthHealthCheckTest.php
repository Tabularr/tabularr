<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Health;

use App\Core\Health\HealthSeverity;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Library\Health\LibraryPathTitleDepthHealthCheck;
use App\Library\Libraries\LibraryPathDepthFinding;
use App\Library\Libraries\TitleFolderEvidence;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;

/** The path depth health item names each path with its fix, links to it, and stays quiet without one. */
final class LibraryPathTitleDepthHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    /** A music path read directly under a Lidarr root folder names the option and the field it is in. */
    public function testOneMusicPathIsNamedWithItsFix(): void
    {
        $issues = self::check([new LibraryPathDepthFinding('/media/Music', 'music', 2, 1, 'Lidarr', 'artists')])->issues();

        self::assertCount(1, $issues);
        self::assertSame(LibraryPathTitleDepthHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('/media/Music reads its titles at the wrong depth', $issues[0]->title);
        self::assertSame(
            'Tabularr reads the titles under each path below at the wrong depth, so their files are grouped under the wrong titles.'
            . NameMark::fromStars(' Lidarr keeps artists in /media/Music, so its titles sit one folder down. Choose *One Folder Down* for its *Album Folders*.')
            . ' To change it, edit the library path on the ' . NameMark::of(SettingsPath::Libraries->value) . ' page.',
            $issues[0]->message,
        );
        self::assertSame('/settings/libraries?title_depth=%2Fmedia%2FMusic', $issues[0]->actionUrl);
        self::assertSame('Edit Path', $issues[0]->actionLabel);
        self::assertTrue($issues[0]->dismissable);
        self::assertSame('/media/music=2', strtolower($issues[0]->fingerprint));
    }

    /** Two paths are counted, each with its own field, and link to the libraries page. */
    public function testTwoPathsAreCounted(): void
    {
        $issue = self::check([
            new LibraryPathDepthFinding('/media/TV', 'series', 1, 2, 'Sonarr', 'series'),
            new LibraryPathDepthFinding('/media/Other', 'unknown', 1, 3, 'Radarr', 'movies'),
        ])->issues()[0];

        self::assertSame('2 library paths read their titles at the wrong depth', $issue->title);
        self::assertStringContainsString(NameMark::fromStars('Sonarr keeps series in /media/TV, so its titles sit directly under it. Choose *Directly Under Path* for its *Series Folders*.'), $issue->message);
        self::assertStringContainsString(NameMark::fromStars('Choose *Directly Under Path* for its *Title Folders*.') . ' To change them, edit each library path on the ' . NameMark::of(SettingsPath::Libraries->value) . ' page.', $issue->message);
        self::assertSame('/settings/libraries', $issue->actionUrl);
        self::assertSame('Review Library Paths', $issue->actionLabel);
        self::assertSame(['/media/other=1', '/media/tv=1'], explode(',', strtolower($issue->fingerprint)));
    }

    /** Past five paths the message counts the rest. */
    public function testTheMessageSummarizesPastFivePaths(): void
    {
        $findings = [];
        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $folder) {
            $findings[] = new LibraryPathDepthFinding('/media/' . $folder, 'movie', 1, 2, 'Radarr', 'movies');
        }

        $issue = self::check($findings)->issues()[0];

        self::assertStringContainsString('1 more path reads the same way.', $issue->message);
        self::assertStringNotContainsString('/media/F', $issue->message);
        self::assertCount(6, explode(',', $issue->fingerprint));
    }

    /** No finding raises nothing. */
    public function testNoFindingRaisesNothing(): void
    {
        self::assertSame([], self::check([])->issues());
    }

    /** Evidence that did not read keeps Settings, Status from saying that no problem was detected. */
    public function testEvidenceThatDidNotReadIsNotChecked(): void
    {
        self::assertNotChecked(self::check(null)->issues(), LibraryPathTitleDepthHealthCheck::KEY);
    }

    /** @param list<LibraryPathDepthFinding>|null $findings */
    private static function check(?array $findings): LibraryPathTitleDepthHealthCheck
    {
        $evidence = self::createStub(TitleFolderEvidence::class);
        $evidence->method('pathFindings')->willReturn($findings);

        return new LibraryPathTitleDepthHealthCheck($evidence);
    }
}
