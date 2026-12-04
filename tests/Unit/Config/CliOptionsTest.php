<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\CliOptions;
use PHPUnit\Framework\TestCase;

/**
 * Pins the engine-baseline defaults and the two clamped setters of
 * {@see CliOptions}.
 *
 * Why a full defaults snapshot rather than a spot check: this class's property
 * initializers ARE tier 1 of the option precedence chain, and the neutrality of
 * that baseline is load-bearing. The filter lists must start EMPTY so the engine
 * selects everything, and a stray non-empty default here silently narrows every
 * task (exactly the `include_extensions: "mkv"` regression the retired config.json
 * `defaults` section caused). So every default is asserted, and the round-trip
 * sweep proves each setter writes the field its getter reads.
 */
final class CliOptionsTest extends TestCase
{
    public function testDefaultsAreTheNeutralEngineBaseline(): void
    {
        $o = new CliOptions();

        // Sources and every filter list start EMPTY. The baseline selects all.
        self::assertSame([], $o->getDirectories());
        self::assertSame([], $o->getFiles());
        self::assertSame([], $o->getIncludePaths());
        self::assertSame([], $o->getExcludePaths());
        self::assertSame([], $o->getIncludeFilenames());
        self::assertSame([], $o->getExcludeFilenames());
        self::assertSame([], $o->getIncludeExtensions());
        self::assertSame([], $o->getExcludeExtensions());
        self::assertSame([], $o->getDefines());
        self::assertSame([], $o->getFilters());

        // Flags that default OFF.
        self::assertFalse($o->isLogReasoning());
        self::assertFalse($o->isDryRun());
        self::assertFalse($o->isIgnoreErrors());
        self::assertFalse($o->isSilent());
        self::assertFalse($o->isDebug());
        self::assertFalse($o->isErrorsOnly());
        self::assertFalse($o->isRunAll());

        // Flags that default ON.
        self::assertTrue($o->isSkipHidden());
        self::assertTrue($o->isSkipProcessed());
        self::assertTrue($o->isRemoveTempTracks());
        self::assertTrue($o->isShowProgress());
        self::assertTrue($o->isCheckFileUse());
        self::assertFalse($o->isUpdateVersionTag());
        self::assertTrue($o->isWriteLogFile());
        self::assertTrue($o->isFormatting());

        // Nullable modes unset; numeric baselines.
        self::assertSame('automatic', $o->getFileSource());
        self::assertTrue($o->isStartedByPersonOrSchedule());
        self::assertNull($o->getBatchMode());
        self::assertSame(0, $o->getDelaySeconds());
        self::assertSame(3600, $o->getFileTimeLimitSeconds());
        self::assertSame(4, $o->getMediaInfoWorkers());
    }

    public function testEveryListAndScalarSetterRoundTrips(): void
    {
        $o = new CliOptions();

        $o->setDirectories(['/a']);
        self::assertSame(['/a'], $o->getDirectories());
        $o->setFiles(['/a/f.mkv']);
        self::assertSame(['/a/f.mkv'], $o->getFiles());
        $o->setIncludePaths(['/inc']);
        self::assertSame(['/inc'], $o->getIncludePaths());
        $o->setExcludePaths(['/exc']);
        self::assertSame(['/exc'], $o->getExcludePaths());
        $o->setIncludeFilenames(['keep']);
        self::assertSame(['keep'], $o->getIncludeFilenames());
        $o->setExcludeFilenames(['drop']);
        self::assertSame(['drop'], $o->getExcludeFilenames());
        $o->setIncludeExtensions(['mkv']);
        self::assertSame(['mkv'], $o->getIncludeExtensions());
        $o->setExcludeExtensions(['txt']);
        self::assertSame(['txt'], $o->getExcludeExtensions());
        $o->setDefines(['K=V']);
        self::assertSame(['K=V'], $o->getDefines());
        $o->setFilters(['ext:mkv']);
        self::assertSame(['ext:mkv'], $o->getFilters());

        $o->setFileSource('disk');
        self::assertSame('disk', $o->getFileSource());
        $o->setStartedByPersonOrSchedule(false);
        self::assertFalse($o->isStartedByPersonOrSchedule());
        self::assertFalse($o->isStartedBySchedule());
        $o->setStartedBySchedule(true);
        self::assertTrue($o->isStartedBySchedule());
        $o->setBatchMode('serial');
        self::assertSame('serial', $o->getBatchMode());
        $o->setDelaySeconds(9);
        self::assertSame(9, $o->getDelaySeconds());
    }

    public function testEveryBooleanSetterRoundTripsAgainstItsDefault(): void
    {
        $o = new CliOptions();

        // Flip each flag away from its default and confirm the matching getter moves.
        $o->setLogReasoning(true);
        self::assertTrue($o->isLogReasoning());
        $o->setDryRun(true);
        self::assertTrue($o->isDryRun());
        $o->setIgnoreErrors(true);
        self::assertTrue($o->isIgnoreErrors());
        $o->setSilent(true);
        self::assertTrue($o->isSilent());
        $o->setDebug(true);
        self::assertTrue($o->isDebug());
        $o->setErrorsOnly(true);
        self::assertTrue($o->isErrorsOnly());
        $o->setRunAll(true);
        self::assertTrue($o->isRunAll());

        $o->setSkipHidden(false);
        self::assertFalse($o->isSkipHidden());
        $o->setSkipProcessed(false);
        self::assertFalse($o->isSkipProcessed());
        $o->setRemoveTempTracks(false);
        self::assertFalse($o->isRemoveTempTracks());
        $o->setShowProgress(false);
        self::assertFalse($o->isShowProgress());
        $o->setCheckFileUse(false);
        self::assertFalse($o->isCheckFileUse());
        $o->setUpdateVersionTag(false);
        self::assertFalse($o->isUpdateVersionTag());
        $o->setWriteLogFile(false);
        self::assertFalse($o->isWriteLogFile());
        $o->setFormatting(false);
        self::assertFalse($o->isFormatting());
    }

    // clamped setters

    public function testFileTimeLimitSecondsClampsNegativeToZero(): void
    {
        $o = new CliOptions();

        $o->setFileTimeLimitSeconds(-5);
        self::assertSame(0, $o->getFileTimeLimitSeconds(), 'a negative timeout means "unlimited" (0), never a negative window');
    }

    public function testFileTimeLimitSecondsKeepsPositiveValue(): void
    {
        $o = new CliOptions();

        $o->setFileTimeLimitSeconds(120);
        self::assertSame(120, $o->getFileTimeLimitSeconds());
    }

    public function testMediaInfoWorkersClampsBelowOneToOne(): void
    {
        $o = new CliOptions();

        $o->setMediaInfoWorkers(0);
        self::assertSame(1, $o->getMediaInfoWorkers(), 'at least one worker must run');

        $o->setMediaInfoWorkers(-3);
        self::assertSame(1, $o->getMediaInfoWorkers());
    }

    public function testMediaInfoWorkersKeepsValueAtOrAboveOne(): void
    {
        $o = new CliOptions();

        $o->setMediaInfoWorkers(8);
        self::assertSame(8, $o->getMediaInfoWorkers());
    }

    /**
 * `all` is the only word that means "all"; everything else. Including the garbage a
 * `--require-title-tag-mode` typo produces. Lands on `any`.
 *
 * Round 8-b. Kills `345:Ternary`, which swaps the two arms: `all` would then mean
 * `any` and every typo would mean `all`, quietly widening a filter from "titles
 * carrying every listed tag" to "titles carrying any of them". Both arms have to be
 * asserted. Checking only the fallback leaves the swap indistinguishable.
 */
    public function testRequiredTitleTagModeIsAllOnlyForTheExactWord(): void
    {
        $o = new CliOptions();

        $o->setRequiredTitleTagMode('all');
        self::assertSame('all', $o->getRequiredTitleTagMode());

        $o->setRequiredTitleTagMode('any');
        self::assertSame('any', $o->getRequiredTitleTagMode());

        $o->setRequiredTitleTagMode('ALL');
        self::assertSame('any', $o->getRequiredTitleTagMode(), 'the match is exact, not case-folded');

        $o->setRequiredTitleTagMode('');
        self::assertSame('any', $o->getRequiredTitleTagMode());
    }
    public function testTimeLimitBaselinesMatchTheSettingsDefaults(): void
    {
        $options = new CliOptions();
        self::assertSame((string) $options->getFileTimeLimitSeconds(), \App\Config\SettingsRegistry::defaultFor('tasks.default_file_time_limit_seconds'));
        self::assertSame((string) $options->getRunTimeLimitSeconds(), \App\Config\SettingsRegistry::defaultFor('tasks.default_run_time_limit_seconds'));
    }

}
