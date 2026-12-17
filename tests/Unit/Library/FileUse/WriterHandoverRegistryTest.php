<?php

declare(strict_types=1);

namespace Tests\Unit\Library\FileUse;

use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;
use App\Library\FileUse\WriterHandoverRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The run-scoped declaration behind the mtime probe's second custody exception:
 * "an external writer announced it finished with these paths".
 *
 * Every assertion here is about a direction of failure. The registry is allowed
 * to be wrong only towards deferring a file (today's behavior); being wrong the
 * other way exempts a file that is genuinely mid-write, which is the corruption
 * this whole option exists to prevent.
 */
final class WriterHandoverRegistryTest extends TestCase
{
    private const string PATH = '/srv/library/media/Series/ANIME/Show (2026)/Season 01/Show - S01E07.mkv';

    private WriterHandoverRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new WriterHandoverRegistry();
    }

    /** The declaration timestamp as the `jobs` row stores it: canonical naive UTC. */
    private function queuedAt(int $unixTime): string
    {
        return DbClock::fromTimestamp($unixTime);
    }

    /**
     * The production shape: the writer finished the file, then took a couple of
     * minutes to announce it. That gap is what put the file inside the hot window
     * in the first place.
     */
    public function testADeclaringLaunchHandsOverTheFileItNamed(): void
    {
        $queuedAt = time();
        $this->registry->initializeFromJob(true, [self::PATH], $this->queuedAt($queuedAt));

        self::assertTrue($this->registry->isHandedOver(self::PATH, $queuedAt - 117));
    }

    /**
     * A job whose row carries no declaration vouches for nothing. Every internal
     * launch (manual, schedule, CLI, the watcher) and every API call that named no
     * explicit paths.
     *
     * This is the whole allowlist replaced by one recorded fact. Deciding it from
     * `trigger_source` instead is what shipped Bazarr broken: its launches carried
     * `trigger_source: "bazarr"`, which was not in the Servarr list, so every
     * Bazarr-triggered clean deferred its own target file.
     */
    public function testALaunchThatDeclaredNothingHandsOverNothing(): void
    {
        $queuedAt = time();
        $this->registry->initializeFromJob(false, [self::PATH], $this->queuedAt($queuedAt));

        self::assertFalse($this->registry->isHandedOver(self::PATH, $queuedAt - 117));
        self::assertFalse($this->registry->isDeclared(self::PATH));
    }

    /**
     * The declaration is a property of the LAUNCH, not of the label it was filed
     * under. `trigger_source` is a display and filter label that any authenticated
     * caller can set to anything, so it must not decide whether a file is exempt
     * from the mtime probe, in either direction.
     */
    public function testTheTriggerLabelDoesNotDecideTheHandover(): void
    {
        $queuedAt = time();

        // Claiming a Servarr label buys nothing when the launch declared nothing…
        foreach (['sonarr', 'radarr', 'servarr', 'bazarr', 'manual'] as $label) {
            $this->registry->initializeFromJob(false, [self::PATH], $this->queuedAt($queuedAt));

            self::assertFalse(
                $this->registry->isHandedOver(self::PATH, $queuedAt - 117),
                'a "' . $label . '" label cannot conjure a declaration the launch never made',
            );
        }

        // …and an unfamiliar label costs nothing when it did.
        foreach (['bazarr', 'tdarr', 'my-own-script', 'external'] as $label) {
            $this->registry->initializeFromJob(true, [self::PATH], $this->queuedAt($queuedAt));

            self::assertTrue(
                $this->registry->isHandedOver(self::PATH, $queuedAt - 117),
                'a "' . $label . '" launch that declared completion must hand over like any other',
            );
        }
    }

    /**
     * The declaration covers the files the launch NAMED. A sidecar pulled in by
     * TaskTargetExpander, or a file discovered under a target directory, was never
     * vouched for by anyone.
     */
    public function testAPathTheLaunchDidNotNameIsNeverHandedOver(): void
    {
        $queuedAt = time();
        $this->registry->initializeFromJob(true, [self::PATH], $this->queuedAt($queuedAt));

        self::assertFalse($this->registry->isHandedOver(
            '/srv/library/media/Series/ANIME/Show (2026)/Season 01/Show - S01E08.mkv',
            $queuedAt - 117,
        ));
    }

    /**
     * Paths arrive from JSON written by one process and are compared against a
     * path the batch discovered, so the match goes through the app's on-disk key
     * rather than a byte compare. Separators and trailing slashes must not
     * decide whether a file is skipped.
     */
    public function testPathMatchingUsesTheOnDiskKeyRatherThanAByteCompare(): void
    {
        $queuedAt = time();
        $this->registry->initializeFromJob(
            true,
            ['/srv/library/media/Videos/Movies/Cryptid (2022)\\Cryptid (2022).mkv'],
            $this->queuedAt($queuedAt),
        );

        self::assertTrue($this->registry->isHandedOver(
            '/srv/library/media/Videos/Movies/Cryptid (2022)/Cryptid (2022).mkv',
            $queuedAt - 30,
        ));
    }

    /**
     * The equality belt. Provenance alone is never trusted: the arr vouched for
     * the bytes it left behind, and a write AFTER the launch was recorded is
     * exactly the unaccounted-for writer this probe exists to catch. A job can
     * sit in the queue for minutes while Tdarr starts on the same file.
     */
    public function testAWriteAfterTheLaunchWasRecordedRevokesTheHandover(): void
    {
        $queuedAt = time();
        $this->registry->initializeFromJob(true, [self::PATH], $this->queuedAt($queuedAt));

        self::assertFalse($this->registry->isHandedOver(
            self::PATH,
            $queuedAt + SettingsRegistry::FILE_USE_HANDOVER_CLOCK_GRACE_SECONDS + 1,
        ));
    }

    /**
     * …but a media filesystem whose clock runs a second or two ahead of this host
     * must not reject every handover, which would make the exception silently
     * never fire on a NAS.
     */
    public function testAnMtimeInsideTheClockSkewGraceStillCounts(): void
    {
        $queuedAt = time();
        $this->registry->initializeFromJob(true, [self::PATH], $this->queuedAt($queuedAt));

        self::assertTrue($this->registry->isHandedOver(
            self::PATH,
            $queuedAt + SettingsRegistry::FILE_USE_HANDOVER_CLOCK_GRACE_SECONDS,
        ));
    }

    /** No parseable declaration time ⇒ no belt to check against ⇒ no handover. */
    public function testAnUnparseableQueuedAtDeclaresNothing(): void
    {
        $this->registry->initializeFromJob(true, [self::PATH], 'not a timestamp');

        self::assertFalse($this->registry->isHandedOver(self::PATH, time()));
    }

    public function testAnEmptyQueuedAtDeclaresNothing(): void
    {
        $this->registry->initializeFromJob(true, [self::PATH], '');

        self::assertFalse($this->registry->isHandedOver(self::PATH, time()));
    }

    /**
     * The leak this shape is designed against: one worker drains job after job for
     * hours, so a declaration that outlived its job would exempt those paths from
     * the mtime probe for every job after it.
     */
    public function testASubsequentJobDoesNotInheritTheHandover(): void
    {
        $queuedAt = time();
        $this->registry->initializeFromJob(true, [self::PATH], $this->queuedAt($queuedAt));

        $this->registry->initializeFromJob(false, ['/media/other.mkv'], $this->queuedAt($queuedAt));

        self::assertFalse($this->registry->isHandedOver(self::PATH, $queuedAt - 117));
    }

    public function testClearDropsTheDeclaration(): void
    {
        $queuedAt = time();
        $this->registry->initializeFromJob(true, [self::PATH], $this->queuedAt($queuedAt));

        $this->registry->clear();

        self::assertFalse($this->registry->isHandedOver(self::PATH, $queuedAt - 117));
    }

    /** A never-seeded registry. The web process, the CLI, a unit test. */
    public function testAnUnseededRegistryHandsOverNothing(): void
    {
        self::assertFalse($this->registry->isHandedOver(self::PATH, time()));
    }


    // isDeclared(). Telling a REVOKED handover apart from no handover at all


    /**
     * The distinction the skip reason is built on. A file whose bytes moved after
     * the launch is still a file the launch NAMED. The belt revoked it, which is
     * the mechanism working, not failing to fire.
     */
    public function testADeclaredPathStaysDeclaredEvenAfterTheBeltRevokesIt(): void
    {
        $queuedAt = time();
        $this->registry->initializeFromJob(true, [self::PATH], $this->queuedAt($queuedAt));
        $writtenAgain = $queuedAt + SettingsRegistry::FILE_USE_HANDOVER_CLOCK_GRACE_SECONDS + 1;

        self::assertFalse($this->registry->isHandedOver(self::PATH, $writtenAgain));
        self::assertTrue(
            $this->registry->isDeclared(self::PATH),
            'the launch named this path; the belt is what withdrew the vouch',
        );
    }

    public function testAPathNoLaunchNamedIsNotDeclared(): void
    {
        $this->registry->initializeFromJob(true, [self::PATH], $this->queuedAt(time()));

        self::assertFalse($this->registry->isDeclared('/srv/library/media/Videos/Movies/Other (2024)/Other.mkv'));
    }

    /** Nothing seeded, nothing declared. The CLI, the web process, a unit test. */
    public function testAnUnseededRegistryDeclaresNothing(): void
    {
        self::assertFalse($this->registry->isDeclared(self::PATH));
    }

    /** A webhook whose payload carried no usable path declares nothing. */
    public function testAnEmptyTargetPathListDeclaresNothing(): void
    {
        $this->registry->initializeFromJob(true, ['', '   '], $this->queuedAt(time()));

        self::assertFalse($this->registry->isHandedOver('', time()));
        self::assertFalse($this->registry->isHandedOver(self::PATH, time()));
    }

    /**
     * A run from Edit Subtitles whose task compares each file with the size and modified time the
     * dialog read names its files here, so the two-minute wait gives way to that comparison. The
     * next job starts with nothing named, because one worker drains job after job.
     */
    public function testAPlanThatComparesItsFilesAdmitsThemUntilTheNextJob(): void
    {
        $this->registry->initializeFromJob(false, [], '');
        $this->registry->admitPlannedFiles([self::PATH]);

        self::assertTrue($this->registry->isPlannedFile(self::PATH));
        self::assertFalse($this->registry->isPlannedFile('/media/tv/Other/Other.mkv'));
        self::assertFalse($this->registry->isDeclared(self::PATH), 'A planned file is not a handover.');

        $this->registry->initializeFromJob(false, [], '');
        self::assertFalse($this->registry->isPlannedFile(self::PATH));

        $this->registry->admitPlannedFiles([self::PATH]);
        $this->registry->clear();
        self::assertFalse($this->registry->isPlannedFile(self::PATH));
    }
}
