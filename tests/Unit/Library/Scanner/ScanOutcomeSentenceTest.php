<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Library\Models\EnrichmentOutcome;
use App\Library\Models\ScanStats;
use App\Library\Scanner\ScanOutcomeSentence;
use App\Library\ValueObjects\LeftFolder;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\UnreachableDirectory;
use App\MediaManager\UnlistedTitles;
use App\MetadataProvider\MetadataProviderFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;

/**
 * The one sentence a finished scan owes the user beyond "done".
 *
 * Shared because there are two ways to finish a scan and they had already drifted: the
 * task engine said the refusals out loud, and the CLI's own owned job
 * ({@see \App\Tasks\Cli\LibraryScanCliRunner}) finalized as `completed` with a
 * hardcoded null message and never consulted the stats at all. So `bin/library-scan.php`
 * run directly closed bare over a scan that had indexed nothing.
 */
final class ScanOutcomeSentenceTest extends TestCase
{
    private function statsWithUnowned(int $unowned): ScanStats
    {
        $stats = new ScanStats();
        for ($i = 0; $i < $unowned; $i++) {
            $stats->incrementUnownedFiles();
        }

        return $stats;
    }

    /**
     * Null, not a cheerful string: the ordinary run has nothing to add, and a caller that
     * finalizes with null keeps the behavior it always had.
     */
    public function testAnOrdinaryRunHasNothingToAdd(): void
    {
        $this->assertNull(ScanOutcomeSentence::forStats($this->statsWithUnowned(0)));
    }

    /**
     * A recheck names what each source checked and corrected, so a clean library is seen to come
     * back clean, and leaves MediaInfo out, which it reads only where it is missing.
     */
    public function testARecheckSaysWhatEachSourceCheckedAndCorrected(): void
    {
        $stats = new ScanStats();
        $stats->recordRecheck();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhase::nfo(), 48, 0, 1));
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhase::mediaInfo(), 3));
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 120, 0, 0));
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('plex'), 1, 2, 1));

        self::assertSame(
            '48 files checked against NFO files, 1 corrected; 120 titles checked against Sonarr, none corrected; '
                . '1 title checked against Plex, 1 corrected, 2 could not be checked.',
            ScanOutcomeSentence::forStats($stats),
        );
        $stats->incrementUnownedFiles();
        self::assertStringStartsWith('48 files checked against NFO files, 1 corrected; 120 titles checked against Sonarr, none corrected; 1 title checked against Plex, 1 corrected, 2 could not be checked, but 1 file was not indexed', (string) ScanOutcomeSentence::forStats($stats));
    }

    /**
     * The recheck's sentence replaces the counts a walk closes with, "4 checked of 4", so it says
     * first what the walk found on disk.
     */
    public function testARecheckSaysWhatItsWalkFoundOnDiskFirst(): void
    {
        $stats = new ScanStats();
        $stats->recordRecheck();
        for ($i = 0; $i < 4; $i++) {
            $stats->incrementTotalScanned();
        }
        $stats->incrementNewFiles();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 3, 0, 0));

        self::assertSame(
            '4 files checked on disk, 1 changed; 3 titles checked against Sonarr, none corrected.',
            ScanOutcomeSentence::forStats($stats),
        );

        $clean = new ScanStats();
        $clean->recordRecheck();
        $clean->incrementTotalScanned();

        self::assertSame('1 file checked on disk, none changed; no source had anything to check.', ScanOutcomeSentence::forStats($clean));
    }

    /**
     * A source that had no title in the scope, such as a Lidarr that serves no library of the
     * scan, is left out, because "0 titles checked against Lidarr" reads as a check that failed.
     */
    public function testARecheckLeavesOutASourceThatHadNothingToCheck(): void
    {
        $stats = new ScanStats();
        $stats->recordRecheck();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 22, 0, 0));
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('lidarr'), 0, 0, 0));

        self::assertSame('22 titles checked against Sonarr, none corrected.', ScanOutcomeSentence::forStats($stats));
    }

    /**
     * A provider that stopped partway checked only part of the scope, so the sentence says the rest
     * was not checked and why, and a provider that stopped before its first answer is not left out
     * as one that had nothing to check.
     */
    public function testARecheckSaysWhenAProviderStoppedBeforeItCheckedEveryTitle(): void
    {
        $stats = new ScanStats();
        $stats->recordRecheck();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('themoviedb'), 40, 0, 0, MetadataProviderFailure::RateLimited));
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('thetvdb'), 0, 12, 0, MetadataProviderFailure::Unreachable));

        self::assertSame(
            'No title checked against TVDB, 12 could not be checked, and the rest were not checked, because no answer '
                . NameMark::fromStars('arrived from TVDB, so the next *Deep Scan & Update* checks them; ')
                . '40 titles checked against TMDB, none corrected, and the rest were not checked, because TMDB still answered '
                . NameMark::fromStars('that it had too many requests after every retry, so the next *Deep Scan & Update* checks them.'),
            ScanOutcomeSentence::forStats($stats),
        );

        $empty = new ScanStats();
        $empty->recordRecheck();
        $empty->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('thetvdb'), 0, 0, 0, MetadataProviderFailure::Unreachable));
        self::assertSame(
            NameMark::fromStars('No title checked against TVDB, because no answer arrived from TVDB, so the next *Deep Scan & Update* checks its titles.'),
            ScanOutcomeSentence::forStats($empty),
        );
    }

    public function testItNamesTheCountTheCauseAndTheFix(): void
    {
        $sentence = (string) ScanOutcomeSentence::forStats($this->statsWithUnowned(942));

        $this->assertStringContainsString('942 files were not indexed', $sentence);
        $this->assertStringContainsString('no configured library path owns them', $sentence);
        // The fix, not just the symptom. A bare count is not something a user can act on.
        $this->assertStringContainsString('Check the paths in ' . NameMark::of(SettingsPath::Libraries->value), $sentence);
    }

    public function testASingleRefusalIsWordedInTheSingular(): void
    {
        $sentence = (string) ScanOutcomeSentence::forStats($this->statsWithUnowned(1));

        $this->assertStringContainsString('1 file was not indexed', $sentence);
        $this->assertStringContainsString('owns it', $sentence);
    }

    /**
     * A share cut while the walk was in it held the scan for as long as the cut lasted, 254 s on
     * a lab guest, and the scan then closed with a bare "Completed.", so the sentence says which
     * library path did not answer and for how long.
     */
    public function testAWalkThatWaitedForAShareSaysWhichPathAndHowLong(): void
    {
        $stats = new ScanStats();
        $stats->recordWalkWaits(['/mnt/nfs' => 254.4, '/mnt/smb' => 61.0]);

        self::assertSame(
            '/mnt/nfs did not answer for 4 minutes 14 seconds while the walk was in it, so the scan waited and went on once it answered. '
            . '/mnt/smb did not answer for 1 minute 1 second while the walk was in it, so the scan waited and went on once it answered.',
            ScanOutcomeSentence::forStats($stats),
        );
    }

    /**
     * A wait for a library path at the start of a scan is named in the closing line as a wait
     * during the walk is, because a scan that waited 45 seconds for NFS closed with a bare
     * "Completed." on a lab guest.
     */
    public function testAWaitAtTheStartOfTheScanSaysWhichPathAndHowLong(): void
    {
        $stats = new ScanStats();
        $stats->recordStartWaits(['/mnt/nfs' => 45.2]);
        $stats->recordWalkWaits(['/mnt/smb' => 61.0]);

        self::assertSame(
            '/mnt/nfs did not answer for 45 seconds when the scan began, so the scan waited and went on once it answered. '
            . '/mnt/smb did not answer for 1 minute 1 second while the walk was in it, so the scan waited and went on once it answered.',
            ScanOutcomeSentence::forStats($stats),
        );
    }

    /** No task prefix. Each caller wears its own. */
    public function testTheSentenceCarriesNoTaskPrefix(): void
    {
        $sentence = (string) ScanOutcomeSentence::forStats($this->statsWithUnowned(3));

        $this->assertStringNotContainsString('Completed', $sentence, 'The status beside the line says the run completed.');
    }

    // One directory the filesystem showed twice

    /**
     * A collided pair is named with both spellings and its own reason, and it does not also
     * appear in the permissions clause, where it would send a reader to check the mode bits of
     * a folder that reads perfectly.
     */
    public function testACollidedPairIsNamedWithItsOwnReasonAndNotAsAPermissionProblem(): void
    {
        $stats = new ScanStats();
        $stats->recordUnreadableDirectories(['/media/Series/56 days']);
        $stats->recordCollidedDirectories(['/media/Series/56 days' => '/media/Series/56 Days']);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        self::assertStringContainsString('two spellings that differ only in capitalization', $sentence);
        self::assertStringContainsString('"/media/Series/56 Days" and "/media/Series/56 days"', $sentence);
        self::assertStringContainsString('Rename one of each pair', $sentence);
        self::assertStringNotContainsString('ownership/permissions', $sentence);
    }

    /**
     * A run with both kinds says both things. The collision is named as a collision and the
     * genuinely unreadable directory is still named as one.
     */
    public function testAPermissionProblemBesideACollisionKeepsItsOwnClause(): void
    {
        $stats = new ScanStats();
        $stats->recordUnreadableDirectories(['/media/Series/56 days', '/media/Series/Locked']);
        $stats->recordCollidedDirectories(['/media/Series/56 days' => '/media/Series/56 Days']);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        self::assertStringContainsString('two spellings that differ only in capitalization', $sentence);
        self::assertStringContainsString('ownership/permissions', $sentence);
        self::assertStringContainsString('/media/Series/Locked', $sentence);
        // One directory could not be read for permissions, not two.
        self::assertStringContainsString('1 folder could not be read', $sentence);
    }

    /**
     * A share macOS refused is named with the Files & Folders switch and kept out of the
     * permissions clause, because its mode bits already allow the read.
     */
    public function testAPrivacyRefusedShareNamesTheSwitchAndNotThePermissions(): void
    {
        $stats = new ScanStats();
        $stats->recordUnreadableDirectories(['/Volumes/Media', '/media/Series/Locked']);
        $stats->recordPrivacyRefusedDirectories(['/Volumes/Media']);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        self::assertStringContainsString(
            '1 folder could not be read: /Volumes/Media. macOS has not allowed Tabularr to read it.',
            $sentence,
        );
        self::assertStringContainsString('Network Volumes for a share', $sentence);
        // The permissions clause names only the folder whose mode bits refused.
        self::assertStringContainsString('could not be read (check ownership/permissions): /media/Series/Locked.', $sentence);
    }

    /** A Linux folder whose path passes 4,096 bytes is named as too long, not as a permissions problem. */
    public function testALinuxFolderPastThePathLimitIsNamedAsTooLongAndNotAsPermissions(): void
    {
        $deep = '/media/TV/Show/' . str_repeat('Deep Folder Name ', 260);
        $stats = new ScanStats();
        $stats->recordUnreadableDirectories([$deep, '/media/Series/Locked']);
        $stats->recordPathTooLongDirectories([$deep]);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        self::assertStringContainsString('1 folder could not be read because its path is 4,096 bytes or longer, the most Linux opens: ' . $deep . '. Shorten the folder names.', $sentence);
        self::assertStringContainsString('could not be read (check ownership/permissions): /media/Series/Locked.', $sentence);
        self::assertStringNotContainsString('permissions): ' . $deep, $sentence);
    }

    /**
     * A share that dropped mid-scan keeps its rows, and the sentence says how many and that
     * none were marked missing. Measured on macOS 27: a share silenced during a rescan of 2,008
     * files left 1,642 of them looking deleted.
     */
    public function testARootLostDuringTheScanSaysItsFilesWereKept(): void
    {
        $stats = new ScanStats();
        $stats->recordRootsLostDuringScan(['/Volumes/Media'], 1642);

        self::assertSame(
            '/Volumes/Media stopped answering or emptied during the scan, so 1,642 files indexed there'
            . ' were kept and none marked missing. Scan again once it is back.',
            ScanOutcomeSentence::forStats($stats),
        );
    }

    /** A share that is not mounted says what says it belongs there. */
    public function testAnUnmountedFstabShareSaysFstabMountsAShareThere(): void
    {
        $stats = new ScanStats();
        $stats->recordRootsLostDuringScan(
            ['/media/films/nas'],
            10,
            ['/media/films/nas' => \App\Library\ValueObjects\LostRootReason::FstabUnmounted],
        );

        self::assertSame(
            '/media/films/nas has nothing mounted on it, though /etc/fstab mounts a share there,'
            . ' so 10 files indexed there were kept and none marked missing. Scan again once it is back.',
            ScanOutcomeSentence::forStats($stats),
        );
    }

    public function testNoCollisionAddsNoClause(): void
    {
        $stats = new ScanStats();
        $stats->recordCollidedDirectories([]);

        self::assertNull(ScanOutcomeSentence::forStats($stats));
    }

    // Titles a move left holding nothing

    /**
     * A correct run whose moves left names behind. Every counter is right and the library has
     * folders in it that hold nothing, which only this sentence says.
     */
    public function testEmptiedTitlesAreNamedWithTheirCountAndTheActionThatRemovesThem(): void
    {
        $stats = new ScanStats();
        $stats->recordTitlesEmptiedByMoves(8);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        self::assertStringContainsString('8 titles holding no files at all', $sentence);
        // Nothing was removed, because identity is durable, and the sentence has to say so
        // before a user goes looking for what the scan deleted.
        self::assertStringContainsString('Nothing was removed', $sentence);
        // The action, not just the symptom, under the name its row on the page carries.
        self::assertStringContainsString(NameMark::fromStars('*Remove Empty Titles* in ') . NameMark::of(SettingsPath::Database->value), $sentence);
        self::assertStringContainsString(
            '<strong>Remove Empty Titles</strong>',
            (string) file_get_contents(__DIR__ . '/../../../../src/Web/Views' . '/partials/settings/database/section-maintenance.php'),
        );
    }

    /**
     * Titles a scan left with no file row at all, because it placed their files in another title,
     * are counted with the action that removes them, which the counts of moves never named.
     */
    public function testTitlesLeftWithoutFilesAreCountedWithTheActionThatRemovesThem(): void
    {
        $stats = new ScanStats();
        $stats->recordTitlesLeftWithoutFiles(3);

        self::assertSame(
            'The files this scan placed in another title left 3 titles with no file at all. Nothing was removed,'
            . NameMark::fromStars(' because a title outlives the files that leave it. *Remove Empty Titles* in ') . NameMark::of(SettingsPath::Database->value)
            . ' lists them before it removes anything.',
            ScanOutcomeSentence::forStats($stats),
        );
    }

    /** One title is worded in the singular, and none adds no clause. */
    public function testOneTitleLeftWithoutFilesIsSingularAndNoneSaysNothing(): void
    {
        $stats = new ScanStats();
        $stats->recordTitlesLeftWithoutFiles(1);
        self::assertStringContainsString('left 1 title with no file at all', (string) ScanOutcomeSentence::forStats($stats));

        $stats->recordTitlesLeftWithoutFiles(0);
        self::assertNull(ScanOutcomeSentence::forStats($stats));
    }

    /** The way past the guard is the setting's own label on the page that shows it. */
    public function testARefusedReconcileNamesTheSettingAsItsPageDoes(): void
    {
        $stats = new ScanStats();
        $stats->recordRefusedMissing(60, 100);

        $label = (new \App\Web\Services\SettingsSearchIndex(__DIR__ . '/../../../../src/Web/Views'))->labelOf('library.bulk_delete_guard_percent');
        self::assertNotSame('library.bulk_delete_guard_percent', $label);
        self::assertStringContainsString('raise ' . NameMark::of($label) . ' in ' . NameMark::of(SettingsPath::Scanning->value), (string) ScanOutcomeSentence::forStats($stats));
    }

    public function testASingleEmptiedTitleIsWordedInTheSingular(): void
    {
        $stats = new ScanStats();
        $stats->recordTitlesEmptiedByMoves(1);

        self::assertStringContainsString('1 title holding no files', (string) ScanOutcomeSentence::forStats($stats));
    }

    /** Zero is the normal value and says nothing, as every other clause here does. */
    public function testNoEmptiedTitleAddsNoClause(): void
    {
        $stats = new ScanStats();
        $stats->recordTitlesEmptiedByMoves(0);

        self::assertNull(ScanOutcomeSentence::forStats($stats));
    }

    // Roots the scan could not open

    // The pre-flight drops an unreachable root and leaves its indexed rows alone, which is
    // the behavior that stops an offline mount emptying a library. It is also what makes
    // the run silent: it succeeds over what remains, with numbers that look exactly like a
    // healthy scan of a smaller library.

    /**
     * Skipped roots with no reason attached. The shape most of these cases care about,
     * since the wording of a reason is PathReachability's business and is pinned there.
     *
     * @param list<string> $roots
     */
    private function statsWithSkippedRoots(array $roots): ScanStats
    {
        $stats = new ScanStats();
        $stats->recordSkippedRoots(array_map(
            static fn(string $root): UnreachableDirectory => new UnreachableDirectory($root),
            $roots,
        ));

        return $stats;
    }

    public function testASkippedRootIsNamedRatherThanCounted(): void
    {
        $sentence = (string) ScanOutcomeSentence::forStats(
            $this->statsWithSkippedRoots(['Z:/Videos/Anime']),
        );

        $this->assertStringNotContainsString('Completed', $sentence, 'The status beside the line says the run completed.');
        $this->assertStringContainsString('1 configured path was skipped', $sentence);
        // WHICH path is the only useful thing to say about it.
        $this->assertStringContainsString('Z:/Videos/Anime', $sentence);
    }

    /**
     *  Without this half the sentence is alarming rather than informative: a user told
     * their library path was skipped has every reason to assume the files went with it.
     */
    public function testASkippedRootPromisesNothingWasRemoved(): void
    {
        $sentence = (string) ScanOutcomeSentence::forStats(
            $this->statsWithSkippedRoots(['//nas/media']),
        );

        $this->assertStringContainsString('left untouched, not removed', $sentence);
    }

    public function testSeveralSkippedRootsAreAllNamedAndWordedInThePlural(): void
    {
        $sentence = (string) ScanOutcomeSentence::forStats(
            $this->statsWithSkippedRoots(['Z:/Videos', '//nas/media']),
        );

        $this->assertStringContainsString('2 configured paths were skipped', $sentence);
        $this->assertStringContainsString('Z:/Videos', $sentence);
        $this->assertStringContainsString('//nas/media', $sentence);
    }

    /**
     * Both can be true at once. A scan with one mount down and, among what it could
     * reach, files under no configured library. Each is said once, under one opening.
     */
    public function testBothOutcomesAreReportedTogetherUnderOneOpening(): void
    {
        $stats = $this->statsWithUnowned(3);
        $stats->recordSkippedRoots([new UnreachableDirectory('Z:/Videos')]);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringContainsString('1 configured path was skipped', $sentence);
        $this->assertStringContainsString('3 files were not indexed', $sentence);
        $this->assertStringNotContainsString('Completed', $sentence, 'The status beside the line says the run completed.');
    }

    /**
     * The measured refusal quotes the share it stopped over.
     */
    public function testARefusedReconcileStatesTheShareItStoppedOver(): void
    {
        $stats = new ScanStats();
        $stats->recordRefusedMissing(600, 1000);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringContainsString('600 of 1,000 indexed files (60.0%)', $sentence);
        $this->assertStringContainsString('more of the library than one unattended pass may remove', $sentence);
    }

    /** Stopped by the scans before it, so the sentence carries its own count and theirs. */
    public function testARefusalOverEarlierScansGivesBothCounts(): void
    {
        $stats = new ScanStats();
        $stats->recordRefusedMissing(2, 30, 30);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringContainsString('stopped before marking 2 files as missing', $sentence);
        $this->assertStringContainsString('Automatic scans marked 30 more missing in the last 24 hours', $sentence);
        $this->assertStringContainsString('53.3% of the 60 indexed files', $sentence);
        $this->assertStringContainsString('scan the libraries yourself to confirm it', $sentence);
    }

    /** A walk taken in during a scan can be refused when the scan's own was not. */
    public function testARefusedWalkTakenInIsStated(): void
    {
        $taken = new ScanStats();
        $taken->recordRefusedMissing(2, 30, 30);
        $stats = new ScanStats();
        $stats->addChangesFrom($taken);

        $this->assertStringContainsString('marking 2 files as missing', (string) ScanOutcomeSentence::forStats($stats));
    }

    /**
     * The unmeasured refusal says so instead of quoting a share it never took.
     *
     * A live total of 0 is how the reconcile records a guard that could not read the
     * count. The old wording claimed the deletion was too large, which is a different
     * fault with a different fix.
     */
    public function testAnUnmeasuredRefusalNamesTheReadFailureRatherThanAShare(): void
    {
        $stats = new ScanStats();
        $stats->recordRefusedMissing(12, 0);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringContainsString('indexed-file count could not be read', $sentence);
        $this->assertStringNotContainsString('%', $sentence);
        $this->assertStringContainsString('nothing was deleted', $sentence);
    }

    /** No roots skipped and nothing refused is still the ordinary, silent run. */
    public function testNoSkippedRootsAddsNothing(): void
    {
        $this->assertNull(ScanOutcomeSentence::forStats($this->statsWithSkippedRoots([])));
    }

    // -- files the walk found but could not read ------------------------------

    private function statsWithUnreadable(int $tooLong, int $other = 0): ScanStats
    {
        $stats = new ScanStats();
        for ($i = 0; $i < $tooLong; $i++) {
            $stats->incrementUnreadableFiles(true);
        }
        for ($i = 0; $i < $other; $i++) {
            $stats->incrementUnreadableFiles(false);
        }

        return $stats;
    }

    // Files indexed without media info

    // A DIFFERENT failure from the one above, and the distinction is the point: those files
    // never got into the library because the walk could not open them. These did. Measured
    // on the test root. 11 anime files whose paths ran past Windows' MAX_PATH were
    // walked, indexed and given identity, and got no mediainfo rows at all, while the run
    // reported a clean success with `path_too_long=0`. The walk read them perfectly well;
    // only the external tool could not, and it said so by exiting 0 with an empty payload.

    private function statsWithMediaInfoFailures(int $failures): ScanStats
    {
        $stats = new ScanStats();
        $stats->addMediaInfoFailures($failures);

        return $stats;
    }

    /**
     * Long share paths PHP could not open are counted with their cause and their remedy,
     * because a user told a number and not a cause cannot act on it. The sentence names no
     * Windows setting, because `LongPathsEnabled` changes nothing PHP opens.
     */
    public function testLongSharePathsAreNamedWithTheirRemedy(): void
    {
        $sentence = (string) ScanOutcomeSentence::forStats($this->statsWithUnreadable(37));

        $this->assertStringContainsString('37 files were not indexed', $sentence);
        $this->assertStringContainsString('path on a share is 260 characters or longer', $sentence);
        $this->assertStringContainsString('PHP could not open them', $sentence);
        $this->assertStringContainsString('shorten the folder and file names', $sentence);
        $this->assertStringNotContainsString('Enable long paths', $sentence);
    }

    /** One file reads as one file, not "1 files". */
    public function testTheSingularReadsProperly(): void
    {
        $sentence = (string) ScanOutcomeSentence::forStats($this->statsWithUnreadable(1));

        $this->assertStringContainsString('1 file was not indexed because its path', $sentence);
    }

    /**
     * A stat failure with a short path gets the vaguer sentence on purpose.
     *
     * Permissions, a mount that dropped and a file deleted mid-walk are indistinguishable
     * from here, and inventing a cause would send the reader after the wrong thing.
     */
    public function testAnUnreadableFileWithAShortPathDoesNotBlameTheLengthLimit(): void
    {
        $sentence = (string) ScanOutcomeSentence::forStats($this->statsWithUnreadable(0, 2));

        $this->assertStringContainsString('2 files were found but could not be read', $sentence);
        $this->assertStringNotContainsString('260', $sentence);
    }

    /** Both kinds at once: the loud one must not swallow the other's count. */
    public function testTheTwoKindsOfUnreadableAreCountedSeparately(): void
    {
        $sentence = (string) ScanOutcomeSentence::forStats($this->statsWithUnreadable(37, 3));

        $this->assertStringContainsString('37 files were not indexed', $sentence);
        $this->assertStringContainsString('A further 3', $sentence);
    }

    /** And it joins the other clauses under the one opening, like they do. */
    public function testItSharesTheOpeningWithTheOtherClauses(): void
    {
        $stats = $this->statsWithUnreadable(2);
        $stats->incrementUnownedFiles();
        $stats->recordSkippedRoots([new UnreachableDirectory('Z:/Videos')]);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringNotContainsString('Completed', $sentence, 'The status beside the line says the run completed.');
        $this->assertStringContainsString('1 configured path was skipped', $sentence);
        $this->assertStringContainsString('1 file was not indexed: no configured library path owns', $sentence);
        $this->assertStringContainsString('2 files were not indexed because their path', $sentence);
    }

    public function testFilesLeftWithoutMediaInfoAreReported(): void
    {
        $sentence = (string) ScanOutcomeSentence::forStats($this->statsWithMediaInfoFailures(11));

        $this->assertStringNotContainsString('Completed', $sentence, 'The status beside the line says the run completed.');
        $this->assertStringContainsString('11 indexed files have no media info', $sentence);
        // The distinction that matters: these were found, unlike the two clauses above.
        $this->assertStringContainsString('could not be read', $sentence);
        $this->assertStringContainsString('The log names each one.', $sentence);
        // The noun, not just its verb. Only the verb used to be pluralized, so a plural
        // run read "the file were found". Printed to a NAS operator over 1,827 files.
        $this->assertStringContainsString('the files were found', $sentence);
        $this->assertStringNotContainsString('the file were found', $sentence);
    }

    public function testASingleMediaInfoFailureIsWordedInTheSingular(): void
    {
        $sentence = (string) ScanOutcomeSentence::forStats($this->statsWithMediaInfoFailures(1));

        $this->assertStringContainsString('1 indexed file has no media info', $sentence);
        $this->assertStringContainsString('the file was found', $sentence);
    }

    public function testNoMediaInfoFailuresAddsNothing(): void
    {
        $this->assertNull(ScanOutcomeSentence::forStats($this->statsWithMediaInfoFailures(0)));
    }

    /**
     *  All four can be true at once, and the two that both talk about unreadable files
     * must stay distinguishable: one names files that never got in, the other files that
     * did. Each is said once, under one opening.
     */
    public function testEveryOutcomeSharesOneOpeningAndStaysDistinct(): void
    {
        $stats = $this->statsWithUnowned(3);
        $stats->recordSkippedRoots([new UnreachableDirectory('Z:/Videos')]);
        $stats->incrementUnreadableFiles(true);
        $stats->addMediaInfoFailures(11);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringContainsString('1 configured path was skipped', $sentence);
        $this->assertStringContainsString('3 files were not indexed', $sentence);
        $this->assertStringContainsString('1 file was not indexed because its path', $sentence);
        $this->assertStringContainsString('11 indexed files have no media info', $sentence);
        $this->assertStringNotContainsString('Completed', $sentence, 'The status beside the line says the run completed.');
    }

    /** A scan runs several media-info passes; the sentence is about the whole run. */
    public function testFailuresFromSeveralPassesAccumulate(): void
    {
        $stats = new ScanStats();
        $stats->addMediaInfoFailures(4);
        $stats->addMediaInfoFailures(7);

        $this->assertSame(11, $stats->getMediaInfoFailures());
    }

    // -- folders that had been deleted ----------------------------------------

    // The mirror image of the skipped root above, and silent for the opposite reason: a
    // scan of a folder that no longer exists walks nothing, so every counter it reports
    // is zero whether it just marked six hundred files missing or did nothing at all.

    public function testADeletedFolderIsNamedRatherThanCounted(): void
    {
        $stats = new ScanStats();
        $stats->recordVanishedRoots(['Z:/Videos/Anime/Second Time is a Charm (2019)']);
        $stats->noteFoldersFoundMissing(['Z:/Videos/Anime/Second Time is a Charm (2019)']);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringNotContainsString('Completed', $sentence, 'The status beside the line says the run completed.');
        $this->assertStringContainsString('1 scanned folder is no longer on disk', $sentence);
        $this->assertStringContainsString('Z:/Videos/Anime/Second Time is a Charm (2019)', $sentence);
    }

    /**
     *  Without this half the sentence reads as data loss. A soft-delete keeps identity,
     * history and the row id, and putting the folder back restores every one of them,
     * which nobody knows from the phrase "marked missing" alone.
     */
    public function testADeletedFolderSaysTheFilesCanComeBack(): void
    {
        $stats = new ScanStats();
        $stats->recordVanishedRoots(['Z:/Videos/Anime/Gone (2019)']);
        $stats->noteFoldersFoundMissing(['Z:/Videos/Anime/Gone (2019)']);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringContainsString('marked missing', $sentence);
        $this->assertStringContainsString('Identity and history are kept', $sentence);
    }

    /**
     * A scan the Bulk Delete Guard stopped marked nothing, so the folders it found gone still
     * have their files in the library, and the sentence must not say they were marked missing
     * two sentences after it says nothing was marked.
     */
    public function testADeletedFolderInAScanTheGuardStoppedSaysItsFilesAreStillThere(): void
    {
        $one = new ScanStats();
        $one->recordRefusedMissing(3, 41, 31);
        $one->recordVanishedRoots(['/srv/local/TV/Show C1 (2010)']);
        $one->noteFoldersFoundMissing(['/srv/local/TV/Show C1 (2010)']);
        $several = new ScanStats();
        $several->recordRefusedMissing(9, 41, 31);
        $several->recordVanishedRoots(['/srv/local/TV/Show C1 (2010)', '/srv/local/TV/Show C2 (2010)']);
        $several->noteFoldersFoundMissing(['/srv/local/TV/Show C1 (2010)', '/srv/local/TV/Show C2 (2010)']);

        $sentence = (string) ScanOutcomeSentence::forStats($one);
        $plural = (string) ScanOutcomeSentence::forStats($several);

        $this->assertStringContainsString('Nothing was marked', $sentence);
        $this->assertStringNotContainsString('were marked missing', $sentence);
        $this->assertStringContainsString(
            '1 scanned folder is no longer on disk: /srv/local/TV/Show C1 (2010). Its files are still in the library,'
            . ' because this scan stopped before marking them missing.',
            $sentence,
        );
        $this->assertStringNotContainsString('were marked missing', $plural);
        $this->assertStringContainsString('Their files are still in the library, because this scan stopped before marking them missing.', $plural);
    }

    public function testSeveralDeletedFoldersAreAllNamedAndWordedInThePlural(): void
    {
        $stats = new ScanStats();
        $stats->recordVanishedRoots(['Z:/Videos/One (2019)', 'Z:/Videos/Two (2020)']);
        $stats->noteFoldersFoundMissing(['Z:/Videos/One (2019)', 'Z:/Videos/Two (2020)']);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringContainsString('2 scanned folders are no longer on disk', $sentence);
        $this->assertStringContainsString('Z:/Videos/One (2019)', $sentence);
        $this->assertStringContainsString('Z:/Videos/Two (2020)', $sentence);
    }

    /**
     * The two halves of one classification, both true in a single run: one library path
     * offline and, inside a library that IS mounted, a folder the user deleted. Saying
     * only one of them is how "your files were removed" and "your files were kept" get
     * confused for each other.
     */
    public function testASkippedRootAndADeletedFolderAreBothSaidUnderOneOpening(): void
    {
        $stats = new ScanStats();
        $stats->recordSkippedRoots([new UnreachableDirectory('Z:/Videos')]);
        $stats->recordVanishedRoots(['//nas/media/Gone (2019)']);
        $stats->noteFoldersFoundMissing(['//nas/media/Gone (2019)']);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringContainsString('1 configured path was skipped', $sentence);
        $this->assertStringContainsString('1 scanned folder is no longer on disk', $sentence);
        $this->assertStringContainsString('left untouched, not removed', $sentence);
        $this->assertStringNotContainsString('Completed', $sentence, 'The status beside the line says the run completed.');
    }

    /** Nothing deleted is still the ordinary, silent run. */
    public function testNoDeletedFoldersAddsNothing(): void
    {
        $stats = new ScanStats();
        $stats->recordVanishedRoots([]);

        $this->assertNull(ScanOutcomeSentence::forStats($stats));
    }

    // -- directories the walk could not open ----------------------------------

    // The finding this clause was added for: on TrueNAS, a library root owned by uid 3000
    // mode 0750 with the app running as 568. The walk stepped over it (correctly. One
    // unreadable share must not end the scan of every other), indexed nothing, and the
    // task closed on "No files were found in the selected location" while
    // Status said "No problems detected".

    public function testAnUnreadableDirectoryIsNamedWithTheFix(): void
    {
        $stats = new ScanStats();
        $stats->recordUnreadableDirectories(['/mnt/tank/media']);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringNotContainsString('Completed', $sentence, 'The status beside the line says the run completed.');
        $this->assertStringContainsString('1 folder could not be read', $sentence);
        $this->assertStringContainsString('(check ownership/permissions)', $sentence);
        $this->assertStringContainsString('/mnt/tank/media', $sentence);
    }

    /**
     *  The half that stops the sentence reading as data loss. An unreadable directory
     * leaves its indexed rows alone, that is the behavior that keeps a share going
     * offline from emptying a library, and nobody knows it from the first half.
     */
    public function testAnUnreadableDirectorySaysTheIndexedRowsWereKept(): void
    {
        $stats = new ScanStats();
        $stats->recordUnreadableDirectories(['/mnt/tank/media']);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringContainsString('kept, not deleted', $sentence);
    }

    public function testSeveralUnreadableDirectoriesAreWordedInThePlural(): void
    {
        $stats = new ScanStats();
        $stats->recordUnreadableDirectories(['/mnt/tank/movies', '/mnt/tank/tv']);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringContainsString('2 folders could not be read', $sentence);
        $this->assertStringContainsString('/mnt/tank/movies', $sentence);
        $this->assertStringContainsString('/mnt/tank/tv', $sentence);
    }

    /**
     * One share with the wrong group contributes a directory per folder beneath it. The
     * count stays true, and the list names three, because the sentence is also the Events row
     * and every notification.
     */
    public function testALongListIsCappedButTheCountIsNot(): void
    {
        $stats = new ScanStats();
        $stats->recordUnreadableDirectories(self::paths('/mnt/tank/media/show-', 14));

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringContainsString('14 folders could not be read', $sentence);
        $this->assertStringContainsString('/mnt/tank/media/show-1, /mnt/tank/media/show-2, /mnt/tank/media/show-3, and 11 more.', $sentence);
        $this->assertStringNotContainsString('/mnt/tank/media/show-4', $sentence);
    }

    /** Skipped roots, vanished folders and collided pairs each name three and count the rest. */
    public function testEveryPathListNamesThreeAndCountsTheRest(): void
    {
        $skipped = new ScanStats();
        $skipped->recordSkippedRoots(array_map(static fn(string $path): UnreachableDirectory => new UnreachableDirectory($path), self::paths('/media/root-', 21)));
        $vanished = new ScanStats();
        $vanished->recordVanishedRoots(self::paths('/media/gone-', 5));
        $vanished->noteFoldersFoundMissing(self::paths('/media/gone-', 5));
        $collided = new ScanStats();
        $pairs = [];
        foreach (range(1, 4) as $i) {
            $pairs['/media/Show-' . $i] = '/media/show-' . $i;
        }
        $collided->recordUnreadableDirectories(array_keys($pairs));
        $collided->recordCollidedDirectories($pairs);

        $this->assertStringContainsString('cannot open them: /media/root-1, /media/root-2, /media/root-3, and 18 more.', (string) ScanOutcomeSentence::forStats($skipped));
        $this->assertStringContainsString('no longer on disk: /media/gone-1, /media/gone-2, /media/gone-3, and 2 more.', (string) ScanOutcomeSentence::forStats($vanished));
        $this->assertStringContainsString(
            'one folder shown twice: "/media/show-1" and "/media/Show-1", "/media/show-2" and "/media/Show-2", "/media/show-3" and "/media/Show-3", and 1 more.',
            (string) ScanOutcomeSentence::forStats($collided),
        );
    }

    /** @return list<string> */
    private static function paths(string $prefix, int $count): array
    {
        return array_map(static fn(int $i): string => $prefix . $i, range(1, $count));
    }

    /** No unreadable directory is still the ordinary, silent run. */
    public function testNoUnreadableDirectoriesAddsNothing(): void
    {
        $stats = new ScanStats();
        $stats->recordUnreadableDirectories([]);

        $this->assertNull(ScanOutcomeSentence::forStats($stats));
    }

    /**
     * The order that matters: what the run did not LOOK at comes before what it did not
     * find. A user reading one line needs "part of your library was not visited" before
     * any count, because every count below it describes the part that was.
     */
    public function testScopeClausesComeBeforeFileCounts(): void
    {
        $stats = $this->statsWithUnowned(3);
        $stats->recordUnreadableDirectories(['/mnt/tank/media']);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertLessThan(
            (int) strpos($sentence, '3 files were not indexed'),
            (int) strpos($sentence, 'could not be read'),
        );
        $this->assertStringNotContainsString('Completed', $sentence, 'The status beside the line says the run completed.');
    }

    // A run that walked no files

    /**
     * @param list<EnrichmentOutcome> $outcomes
     */
    private function statsWithoutAWalk(array $outcomes): ScanStats
    {
        $stats = new ScanStats();
        $stats->recordEnrichmentOnly();
        foreach ($outcomes as $outcome) {
            $stats->addEnrichmentOutcome($outcome);
        }

        return $stats;
    }

    /**
     * The lab case, jobs 8 and 10 on build 0.1.0.6472: one title folder, Sonarr answered it
     * unchanged, and the run closed on "no files were found in the selected location".
     * Radarr and Lidarr ran over a TV folder and found nothing, which is not worth saying.
     */
    public function testAForceServarrRunNamesTheTitlesItRefreshed(): void
    {
        $sentence = ScanOutcomeSentence::forStats($this->statsWithoutAWalk([
            new EnrichmentOutcome(ScanPhases::of('sonarr'), 1, 0, 0),
            new EnrichmentOutcome(ScanPhases::of('radarr'), 0, 0, 0),
            new EnrichmentOutcome(ScanPhases::of('lidarr'), 0, 0, 0),
        ]));

        $this->assertSame('1 title refreshed from Sonarr, none changed.', $sentence);
    }

    public function testEachPhaseThatTouchedSomethingIsNamedWithItsCounts(): void
    {
        $sentence = ScanOutcomeSentence::forStats($this->statsWithoutAWalk([
            new EnrichmentOutcome(ScanPhases::of('plex'), 1204),
            new EnrichmentOutcome(ScanPhases::of('sonarr'), 40, 2, 3),
            new EnrichmentOutcome(ScanPhase::mediaInfo(), 1),
        ]));

        $this->assertSame(
            '1 file refreshed from MediaInfo; 40 titles refreshed from Sonarr, 3 changed,'
            . ' 2 could not be refreshed; 1,204 titles refreshed from Plex.',
            $sentence,
        );
    }

    public function testAPhaseThatRefreshedNothingButFailedSaysSo(): void
    {
        $sentence = ScanOutcomeSentence::forStats($this->statsWithoutAWalk([
            new EnrichmentOutcome(ScanPhases::of('radarr'), 0, 1, 0),
        ]));

        $this->assertSame('1 title could not be refreshed from Radarr.', $sentence);
    }

    /**
     * A title the media manager answered it does not have is no failure, and each connection is named
     * with its own count, because another Sonarr may have the series.
     */
    public function testTheTitlesEachMediaManagerDoesNotHaveAreCounted(): void
    {
        $sentence = ScanOutcomeSentence::forStats($this->statsWithoutAWalk([
            new EnrichmentOutcome(ScanPhases::of('sonarr'), 40, 2, 3, unlisted: (new UnlistedTitles())->add('Lab Sonarr')->add('Anime Sonarr', 1200)),
            new EnrichmentOutcome(ScanPhases::of('radarr'), 0, 0, 0, unlisted: (new UnlistedTitles())->add('Radarr')),
            new EnrichmentOutcome(ScanPhases::of('lidarr'), 0, 1, 0, unlisted: (new UnlistedTitles())->add('Lidarr', 5)),
        ]));

        self::assertSame(
            '1 title is not in Radarr; 40 titles refreshed from Sonarr, 3 changed, 2 could not be refreshed;'
            . ' 1 title is not in Lab Sonarr; 1,200 titles are not in Anime Sonarr;'
            . ' 1 title could not be refreshed from Lidarr; 5 titles are not in Lidarr.',
            $sentence,
        );
    }

    /**
     * A wrong path mapping has a connection answer that it has none of the titles of a run or of a
     * library folder, which the line says with the count and where to look, and no title is counted twice.
     *
     * @param list<EnrichmentOutcome> $outcomes
     */
    #[DataProvider('managersWithoutTheirTitles')]
    public function testAManagerThatHasNoneOfItsTitlesIsSaidWithItsCause(array $outcomes, string $expected): void
    {
        self::assertSame(
            $expected . ' The usual cause is a missing or wrong path mapping. Check ' . SettingsPath::Connections->then('Path Mappings') . '.',
            ScanOutcomeSentence::forStats($this->statsWithoutAWalk($outcomes)),
        );
    }

    /** @return iterable<string, array{list<EnrichmentOutcome>, string}> */
    public static function managersWithoutTheirTitles(): iterable
    {
        $radarr = static fn(int $refreshed, UnlistedTitles $unlisted): EnrichmentOutcome => new EnrichmentOutcome(ScanPhases::of('radarr'), $refreshed, 0, 0, unlisted: $unlisted);
        $none = static fn(string $connection, int $titles): UnlistedTitles => (new UnlistedTitles())->add($connection, $titles)->noteNone($connection);
        $sonarr = new EnrichmentOutcome(ScanPhases::of('sonarr'), 40, 0, 3);

        yield 'none of any' => [[$radarr(0, $none('Lab Radarr', 12))], 'Lab Radarr has none of the 12 titles Tabularr asked it about.'];
        yield 'none of any, beside a manager that has its own' => [
            [$sonarr, $radarr(0, $none('Lab Radarr', 1200))],
            '40 titles refreshed from Sonarr, 3 changed, but Lab Radarr has none of the 1,200 titles Tabularr asked it about.',
        ];
        yield 'two managers' => [
            [$radarr(0, $none('Lab Radarr', 12)), new EnrichmentOutcome(ScanPhases::of('sonarr'), 0, 0, 0, unlisted: $none('Lab Sonarr', 14))],
            'Lab Radarr has none of the 12 titles Tabularr asked it about, and Lab Sonarr has none of the 14 titles Tabularr asked it about.',
        ];
        yield 'one folder' => [
            [$radarr(10, (new UnlistedTitles())->add('Lab Radarr', 12, '/media/Kids')->noteSome('Lab Radarr', '/media/Movies')->noteFolder('Lab Radarr', '/media/Kids'))],
            '10 titles refreshed from Radarr, none changed, but Lab Radarr has none of the 12 titles in /media/Kids.',
        ];
        yield 'one folder and a title of another' => [
            [$radarr(10, (new UnlistedTitles())->add('Lab Radarr', 12, '/media/Kids')->add('Lab Radarr', 1, '/media/Movies')->noteSome('Lab Radarr', '/media/Movies')->noteFolder('Lab Radarr', '/media/Kids'))],
            '10 titles refreshed from Radarr, none changed; 1 title in another folder is not in Lab Radarr, but Lab Radarr has none of the 12 titles in /media/Kids.',
        ];
        yield 'two folders' => [
            [$radarr(10, (new UnlistedTitles())->add('Lab Radarr', 12, '/media/Kids')->add('Lab Radarr', 15, '/media/Old')->noteSome('Lab Radarr', '/media/Movies')->noteFolder('Lab Radarr', '/media/Kids')->noteFolder('Lab Radarr', '/media/Old'))],
            '10 titles refreshed from Radarr, none changed, but Lab Radarr has none of the 27 titles in /media/Kids and /media/Old.',
        ];
        yield 'a run that could not read something else as well' => [
            [new EnrichmentOutcome(ScanPhases::of('plex'), 5, unreadPages: 2), $radarr(0, $none('Lab Radarr', 12))],
            '5 titles refreshed from Plex, but 2 pages that Plex was asked for could not be read, so the next run reads their libraries again.'
            . ' Lab Radarr has none of the 12 titles Tabularr asked it about.',
        ];
    }

    /**
     * Where the manager's own list shows it has such titles under another path, the line names that
     * path, which proves the path mapping wrong, so it says no usual cause for them.
     *
     * @param list<EnrichmentOutcome> $outcomes
     */
    #[DataProvider('managersWithTheirTitlesElsewhere')]
    public function testAManagerThatHasTheTitlesUnderAnotherPathIsSaidWithThatPath(array $outcomes, string $expected): void
    {
        self::assertSame($expected . ' Check ' . SettingsPath::Connections->then('Path Mappings') . '.', ScanOutcomeSentence::forStats($this->statsWithoutAWalk($outcomes)));
    }

    /** @return iterable<string, array{list<EnrichmentOutcome>, string}> */
    public static function managersWithTheirTitlesElsewhere(): iterable
    {
        $radarr = static fn(int $refreshed, UnlistedTitles $unlisted): EnrichmentOutcome => new EnrichmentOutcome(ScanPhases::of('radarr'), $refreshed, 0, 0, unlisted: $unlisted);
        $kids = static fn(int $elsewhere): UnlistedTitles => (new UnlistedTitles())->add('Lab Radarr', 12, '/media/Kids')->noteSome('Lab Radarr', '/media/Movies')
            ->noteFolder('Lab Radarr', '/media/Kids')->noteElsewhere('Lab Radarr', '/media/Kids', $elsewhere, ['/movies/Kids']);

        yield 'every title of one folder' => [[$radarr(0, $kids(12))], 'Lab Radarr has the 12 titles in /media/Kids under another folder, /movies/Kids.'];
        yield 'some titles of one folder' => [[$radarr(10, $kids(9))], '10 titles refreshed from Radarr, none changed, but Lab Radarr has 9 of the 12 titles in /media/Kids under another folder, /movies/Kids, and does not have the other 3.'];
        yield 'a whole connection' => [
            [$radarr(0, (new UnlistedTitles())->add('Lab Radarr', 12, '/media/Kids')->noteNone('Lab Radarr')->noteElsewhere('Lab Radarr', '', 12, ['/movies/Kids', '/movies/Old']))],
            'Lab Radarr has the 12 titles Tabularr asked it about under other folders, /movies/Kids and /movies/Old.',
        ];
        yield 'one folder under another path and one that cannot be told' => [
            [$radarr(10, $kids(12)->add('Lab Radarr', 15, '/media/Old')->noteFolder('Lab Radarr', '/media/Old'))],
            '10 titles refreshed from Radarr, none changed, but Lab Radarr has the 12 titles in /media/Kids under another folder, /movies/Kids.'
            . ' Lab Radarr has none of the 15 titles in /media/Old. The usual cause is a missing or wrong path mapping.',
        ];
        yield 'two managers' => [
            [$radarr(0, $kids(12)), new EnrichmentOutcome(ScanPhases::of('sonarr'), 0, 0, 0, unlisted: (new UnlistedTitles())->add('Lab Sonarr', 14, '/media/TV')->noteNone('Lab Sonarr')->noteElsewhere('Lab Sonarr', '', 14, ['/tv']))],
            'Lab Radarr has the 12 titles in /media/Kids under another folder, /movies/Kids. Lab Sonarr has the 14 titles Tabularr asked it about under another folder, /tv.',
        ];
    }

    /** A folder whose titles the manager does not have at all is no path mapping, so the line counts its titles as any title the manager does not have. */
    public function testAFolderTheManagerDoesNotHaveIsCountedAsAnyTitle(): void
    {
        $stats = $this->statsWithoutAWalk([new EnrichmentOutcome(ScanPhases::of('radarr'), 10, 0, 0, unlisted: (new UnlistedTitles())->add('Lab Radarr', 12, '/media/Kids')->noteSome('Lab Radarr', '/media/Movies'))]);

        self::assertSame('10 titles refreshed from Radarr, none changed; 12 titles are not in Lab Radarr.', ScanOutcomeSentence::forStats($stats));
    }

    /** One pass of a scan found none of the titles and another found some, so the manager does not lack them all, and only the count stands. */
    public function testAManagerThatHadATitleInAnotherPassIsNotSaidToHaveNone(): void
    {
        $stats = $this->statsWithoutAWalk([
            new EnrichmentOutcome(ScanPhases::of('radarr'), 0, 0, 0, unlisted: (new UnlistedTitles())->add('Lab Radarr', 12)->noteNone('Lab Radarr')),
            new EnrichmentOutcome(ScanPhases::of('radarr'), 3, 0, 0, unlisted: (new UnlistedTitles())->noteSome('Lab Radarr')),
        ]);

        self::assertSame('3 titles refreshed from Radarr, none changed; 12 titles are not in Lab Radarr.', ScanOutcomeSentence::forStats($stats));
    }

    /** A recheck and a scan that walked files say the same of a manager that has none of its titles. */
    public function testARecheckAndAPlainScanSayTheSameOfAManagerThatHasNone(): void
    {
        $says = 'Lab Radarr has none of the 12 titles Tabularr asked it about. The usual cause is a missing or wrong path mapping. Check ' . SettingsPath::Connections->then('Path Mappings') . '.';
        $outcome = new EnrichmentOutcome(ScanPhases::of('radarr'), 0, 0, 0, unlisted: (new UnlistedTitles())->add('Lab Radarr', 12)->noteNone('Lab Radarr'));
        $plain = new ScanStats();
        $plain->addEnrichmentOutcome($outcome);
        $recheck = new ScanStats();
        $recheck->recordRecheck();
        $recheck->addEnrichmentOutcome($outcome);

        self::assertSame([$says, $says], [ScanOutcomeSentence::forStats($plain), ScanOutcomeSentence::forStats($recheck)]);
    }

    public function testARecheckCountsTheTitlesAMediaManagerDoesNotHaveApart(): void
    {
        $stats = new ScanStats();
        $stats->recordRecheck();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 120, 1, 0, unlisted: (new UnlistedTitles())->add('Sonarr', 3)));
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('radarr'), 0, 0, 0, unlisted: (new UnlistedTitles())->add('Radarr')));

        self::assertSame(
            '1 title is not in Radarr; 120 titles checked against Sonarr, none corrected, 1 could not be checked; 3 titles are not in Sonarr.',
            ScanOutcomeSentence::forStats($stats),
        );
    }

    public function testPhasesThatAllFoundNothingAreNamed(): void
    {
        $sentence = ScanOutcomeSentence::forStats($this->statsWithoutAWalk([
            new EnrichmentOutcome(ScanPhases::of('sonarr'), 0, 0, 0),
            new EnrichmentOutcome(ScanPhases::of('radarr'), 0, 0, 0),
            new EnrichmentOutcome(ScanPhases::of('lidarr'), 0, 0, 0),
        ]));

        $this->assertSame(
            'Nothing in the selected location was refreshed from Radarr, Sonarr, or Lidarr.',
            $sentence,
        );
    }

    /** No phase ran when no connection of the kind the run asked for is enabled. */
    public function testARunWithNoPhaseSaysNoConnectionIsEnabled(): void
    {
        $this->assertSame(
            'Nothing was refreshed, because no connection that this task reads is enabled.',
            ScanOutcomeSentence::forStats($this->statsWithoutAWalk([])),
        );
    }

    /** An enabled connection that only lacks its key is named, beside the apps left out. */
    public function testARunWhoseConnectionHasNoApiKeyNamesIt(): void
    {
        $stats = new ScanStats();
        $stats->recordEnrichmentOnly('the connection "Plex Den" has no API key');
        $this->assertSame(
            'Nothing was refreshed, because the connection "Plex Den" has no API key.',
            ScanOutcomeSentence::forStats($stats),
        );

        $stats->addPhaseLeftOut(ScanPhases::of('emby'));
        $this->assertSame(
            'Nothing was refreshed, because no Emby connection serves the selected location and the connection "Plex Den" has no API key.',
            ScanOutcomeSentence::forStats($stats),
        );

        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 1, 0, 0));
        $this->assertSame('1 title refreshed from Sonarr, none changed.', ScanOutcomeSentence::forStats($stats));
    }

    /** A run whose every app was left out names them, because their connections are enabled. */
    public function testARunThatLeftEveryAppOutSaysTheyDoNotServeTheLocation(): void
    {
        $stats = $this->statsWithoutAWalk([]);
        $stats->addPhaseLeftOut(ScanPhases::of('emby'));
        $this->assertSame(
            'Nothing was refreshed, because no Emby connection serves the selected location.',
            ScanOutcomeSentence::forStats($stats),
        );

        $stats->addPhaseLeftOut(ScanPhases::of('sonarr'));
        $stats->addPhaseLeftOut(ScanPhases::of('radarr'));
        $this->assertSame(
            'Nothing was refreshed, because no Radarr, Sonarr, or Emby connection serves the selected location.',
            ScanOutcomeSentence::forStats($stats),
        );
    }

    /** The other clauses still apply, after what the run did. */
    public function testAnUnreachableRootFollowsTheRefreshCounts(): void
    {
        $stats = $this->statsWithoutAWalk([new EnrichmentOutcome(ScanPhases::of('sonarr'), 2, 0, 1)]);
        $stats->recordSkippedRoots([new UnreachableDirectory('/mnt/offline')]);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertStringStartsWith('2 titles refreshed from Sonarr, 1 changed, but 1 configured path was skipped', $sentence);
        $this->assertStringNotContainsString('Completed, but', $sentence);
    }

    /** A run that walked files keeps its file wording, whatever its phases refreshed. */
    public function testARunThatWalkedFilesIsNotDescribedByItsEnrichment(): void
    {
        $stats = new ScanStats();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 5, 0, 5));

        $this->assertNull(ScanOutcomeSentence::forStats($stats));
    }

    /**
     * A file Sonarr or Radarr replaced while a long scan ran is not unreadable, so it is said
     * apart from the failures, with what became of the copy that replaced it.
     */
    public function testGoneFilesAreNotCalledFailuresAndSayWhatIndexesTheirReplacements(): void
    {
        $stats = new ScanStats();
        $stats->addMediaInfoGone(3);

        $sentence = (string) ScanOutcomeSentence::forStats($stats);

        $this->assertSame(
            '3 files were replaced or removed before their media info was read; '
            . 'the next scan indexes what replaced them.',
            $sentence,
        );
        $this->assertStringNotContainsString('no media info', $sentence);
    }

    public function testGoneFilesThisScanWalkedAgainSayThisScanIndexedTheirReplacements(): void
    {
        $stats = new ScanStats();
        $stats->addMediaInfoGone(1);
        $stats->recordMediaInfoGoneRewalked();

        $this->assertSame(
            '1 file was replaced or removed before its media info was read; '
            . 'this scan indexed what replaced it.',
            ScanOutcomeSentence::forStats($stats),
        );
    }

    /**
     * A file still being written when the scan found it was left as it was, which is no failure,
     * so the sentence says so with the scan that reads it.
     */
    public function testFilesStillBeingWrittenAreLeftToTheNextScanOfTheirFolders(): void
    {
        $one = new ScanStats();
        $one->incrementStillWritten('/a/a.ts');
        $two = new ScanStats();
        $two->incrementStillWritten('/a/a.ts');
        $two->incrementStillWritten('/b/b.ts');

        $this->assertSame(
            '1 file was still being written, so this scan left it as it was; the next scan of its folder reads it.',
            ScanOutcomeSentence::forStats($one),
        );
        $this->assertSame(
            '2 files were still being written, so this scan left them as they were; the next scan of their folders reads them.',
            ScanOutcomeSentence::forStats($two),
        );
    }

    /** A file counted gone after the walk is not covered by it, so the next scan is named. */
    public function testAFileGoneAfterTheWalkLeavesItToTheNextScan(): void
    {
        $stats = new ScanStats();
        $stats->addMediaInfoGone(2);
        $stats->recordMediaInfoGoneRewalked();
        $stats->addMediaInfoGone(1);

        $this->assertStringContainsString('the next scan indexes', (string) ScanOutcomeSentence::forStats($stats));
    }

    /**
     * The first production scan placed 2,587 fewer albums than the library it replaced and
     * said nothing. The count and its fix are named per media manager.
     */
    public function testUnplacedAlbumsAreCountedWithTheirFix(): void
    {
        $stats = new ScanStats();
        $stats->noteUnplacedAlbums('Lidarr', [10, 11, 12], []);

        $this->assertSame(
            '3 albums are not matched to Lidarr yet. The next scan looks up their artists.',
            ScanOutcomeSentence::forStats($stats),
        );
    }

    /**
     * A clause that opens with a word rather than a count starts a sentence of its own after
     * another clause, so it opens with a capital.
     */
    public function testAClauseAfterAnotherOpensWithACapital(): void
    {
        $stats = new ScanStats();
        $stats->noteUnplacedAlbums('Lidarr', [10, 11, 12], []);
        $stats->recordTitlesEmptiedByMoves(3);

        $this->assertStringContainsString(
            'The next scan looks up their artists. Moving those files left 3 titles holding no files at all.',
            (string) ScanOutcomeSentence::forStats($stats),
        );
    }

    /**
     * A run whose moves and whose relinks both left titles with no file says so in one clause, so
     * Remove Empty Titles, which takes both kinds, is named once.
     */
    public function testTitlesEmptiedByMovesAndByRelinksShareOneClause(): void
    {
        $stats = new ScanStats();
        $stats->recordTitlesEmptiedByMoves(3);
        $stats->recordTitlesLeftWithoutFiles(2);

        $this->assertSame(
            'Moving those files left 3 titles holding no files at all, and the files this scan placed in'
            . ' another title left 2 titles with no file at all. Nothing was removed, because a title and its episode'
            . NameMark::fromStars(' numbering outlive the files that arrive and leave. *Remove Empty Titles* in ') . NameMark::of(SettingsPath::Database->value)
            . ' lists them before it removes anything.',
            ScanOutcomeSentence::forStats($stats),
        );
    }

    public function testASingleUnplacedAlbumIsWordedInTheSingular(): void
    {
        $stats = new ScanStats();
        $stats->noteUnplacedAlbums('Lidarr', [10], []);

        $this->assertSame(
            '1 album is not matched to Lidarr yet. The next scan looks up its artist.',
            ScanOutcomeSentence::forStats($stats),
        );
    }

    /** A later pass of the same run that synced an album takes it out of the count. */
    public function testAnAlbumALaterPassSyncedIsNotCounted(): void
    {
        $stats = new ScanStats();
        $stats->noteUnplacedAlbums('Lidarr', [10, 11], []);
        $stats->noteUnplacedAlbums('Lidarr', [], [10, 11]);

        $this->assertNull(ScanOutcomeSentence::forStats($stats));
    }

    /** The folders a running run works in are told with the run that holds them, so a person knows what they wait for. */
    public function testFoldersLeftToARunningRunAreNamedWithTheRun(): void
    {
        $one = new ScanStats();
        $one->noteLeftFolder(new LeftFolder(41, 'Move Files', '/media/TV/Show A'));
        $one->noteLeftFolder(new LeftFolder(41, 'Move Files', '/media/TV/Show A'));
        $this->assertSame(
            '1 folder was left as it was, because task #41 (Move Files) was moving files there; Tabularr scans it once that task has ended.',
            ScanOutcomeSentence::forStats($one),
        );

        $two = new ScanStats();
        $two->noteLeftFolder(new LeftFolder(41, 'Move Files', '/media/TV/Show A'));
        $two->noteLeftFolder(new LeftFolder(42, 'Rename Files', '/media/TV/Show B'));
        $this->assertSame(
            '2 folders were left as they were, because task #41 (Move Files) and task #42 (Rename Files) were moving files there; Tabularr scans them once those tasks have ended.',
            ScanOutcomeSentence::forStats($two),
        );
    }
}
